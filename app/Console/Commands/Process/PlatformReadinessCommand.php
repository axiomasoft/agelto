<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Platform\PlatformCatalogRepository;
use App\Services\Procurement\Health\PlatformCertificateCheck;
use App\Services\Procurement\Network\StandaloneOutboundClient;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Services\Procurement\SourceTlsTrust;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DomCrawler\Crawler;

#[AsCommand(name: 'process:platform-readiness')]
#[Signature('process:platform-readiness {platform} {--local : Проверить только установленные сертификаты}')]
final class PlatformReadinessCommand extends Command
{
    public function handle(PlatformRegistry $registry, PlatformCertificateCheck $certificates,
        StandaloneOutboundClient $outbound, ProfileResolver $profiles, SourceTlsTrust $trust): int
    {
        try {
            $code = new PlatformCode((string) $this->argument('platform'));
            $definition = $registry->get($code);
        } catch (\InvalidArgumentException $exception) {
            $this->error('Неизвестная или некорректная площадка: '.$exception->getMessage());

            return self::INVALID;
        }

        try {
            $installed = $certificates->check($code->value);
            foreach ($certificates->inspect($code->value) as $status) {
                $this->line(sprintf(
                    'CA %s (%s): serial=%s, sha256=%s, valid_to=%s UTC',
                    $status->subjectCn,
                    $status->host,
                    $status->serialNumber !== '' ? $status->serialNumber : 'unknown',
                    $status->fingerprintSha256,
                    $status->validTo->format('Y-m-d H:i:s'),
                ));
                if ($status->expiringSoon) {
                    $severity = $status->critical ? 'CRITICAL' : 'WARNING';
                    $this->warn(sprintf(
                        '[%s] CA сертификат %s (%s) истекает %s UTC (осталось %d дн., serial=%s, sha256=%s).',
                        $severity,
                        $status->subjectCn,
                        $status->host,
                        $status->validTo->format('Y-m-d H:i:s'),
                        $status->daysRemaining,
                        $status->serialNumber !== '' ? $status->serialNumber : 'unknown',
                        $status->fingerprintSha256,
                    ));
                }
            }
            $this->info('Проверено сертификатов площадки: '.count($installed));
            if ($this->option('local')) {
                return self::SUCCESS;
            }
            $base = "platforms.{$code->value}.readiness";
            $endpoint = $definition->endpoints->get(config()->string($base.'.endpoint'));
            $selector = config()->string($base.'.selector');
            $key = config()->string($base.'.direct_profile');
            $snapshot = $profiles->snapshot(key: $key);
            if ($snapshot === null) {
                $this->error("Отсутствует профиль прямой проверки {$key}. Выполните сидер прямой проверки (php artisan db:seed --class=PlatformDirectHealthSeeder) и синхронизацию каталога (php artisan platform:sync-catalog --platform={$code->value}).");

                return self::FAILURE;
            }
            $id = new ProcessUuid($snapshot->string('id'));
            $members = $profiles->profile($id);
            $platform = app(PlatformCatalogRepository::class)->requireCode($code->value);
            $result = $outbound->execute(callerCode: OutboundCallerCode::PlatformReadiness->value, platformId: $platform->id,
                providerKey: null, targetKey: $endpoint->targetKey, profileCode: $endpoint->profile->code,
                url: new SafeUrl($endpoint->url), trafficClass: TrafficClass::Diagnostic,
                routePolicy: new ProfileBindings(array_values($members->bindings), $id, directOnly: true),
                controls: [ScopeKind::System->value, ControlScopeKey::MONITORING], deadlineSeconds: 90, sendLimit: 1, probeOnly: true);
            if (! $result instanceof TransportSucceeded) {
                $reason = ($result instanceof TransportBlocked || $result instanceof TransportDeferred)
                    ? $result->reason->value
                    : 'unknown_outcome';
                $hint = match (true) {
                    $result instanceof TransportBlocked && $result->reason === NetworkBlockedReason::ConfigurationHold => " Проверьте prc_source_targets ({$endpoint->targetKey}) и выполните php artisan platform:sync-catalog --platform={$code->value}.",
                    $result instanceof TransportBlocked && $result->reason === NetworkBlockedReason::Paused => ' Проверьте паузы control scopes system и monitoring (php artisan process:control resume ...).',
                    $result instanceof TransportDeferred => ' Повтор возможен после '.$result->retryAt->value->format(DATE_ATOM).'.',
                    default => '',
                };
                $this->error("Прямая проверка ({$code->value}, target={$endpoint->targetKey}, profile={$key}): {$reason}.{$hint}");

                return self::FAILURE;
            }
            $response = $result->response;
            $document = $response->body instanceof DecodedTextBody ? new Crawler($response->body->utf8) : null;
            $accessSelector = config($base.'.access_check_selector');
            $accessCheck = is_string($accessSelector) && $document?->filter($accessSelector)->count() > 0;
            if ($accessCheck || $response->status !== 200 || ! $document?->filter($selector)->count()) {
                $this->error(($accessCheck ? 'Страница проверки доступа.' : 'Ожидаемая страница отсутствует.')
                    .' HTTP '.$response->status.', байтов '.$response->wireBytes.', попытка '.$result->physicalRequestId?->value);

                return self::FAILURE;
            }
            $this->info('Прямая проверка прошла. Физическая попытка '.$result->physicalRequestId?->value);
            $endpointHost = strtolower((string) parse_url($endpoint->url, PHP_URL_HOST));
            if ($endpointHost !== '' && $trust->optionsFor($endpointHost) !== []) {
                $live = $certificates->verifyLiveIssuerAndCrl(
                    host: $endpointHost,
                    platformId: $platform->id,
                    platformCode: $code->value,
                );
                $this->info(sprintf(
                    'Текущий Issuer: %s (serial=%s, sha256=%s); CRL: %s',
                    $live['issuer_cn'],
                    $live['issuer_serial'] ?? 'unknown',
                    $live['issuer_fingerprint_sha256'] ?? 'unknown',
                    $live['crl_reachable'] ? ($live['crl_url'] ?? 'ok') : 'недоступен',
                ));
                if (! $live['crl_reachable']) {
                    $this->warn('Не удалось проверить доступность CRL (subca_ssl_rsa2024_dv.crl).');
                }
            }

            return self::SUCCESS;
        } catch (ModelNotFoundException) {
            $this->error("Платформа '{$code->value}' не найдена в prc_platforms. Выполните миграции и BaseSeeder.");

            return self::FAILURE;
        } catch (OutboundUnavailable|\InvalidArgumentException|\LogicException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
