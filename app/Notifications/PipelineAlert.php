<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Enums\Telemetry\LogChannel;
use App\Repositories\Procurement\Process\Diagnostics\PipelineAlertRepository;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Cache;

/**
 * Алерты пайплайна отправляются одним агрегированным Telegram-сообщением через Bot API.
 * Канал и бот задаются в `config('services.telegram.*')`; без конфигурации находка остаётся в логе.
 *
 * `notify()` принимает ключ находки и сообщение. `Cache::add()` пропускает только находки,
 * которые ещё не отмечены в окне `alert_antispam_minutes`.
 * Если все находки уже отмечены, повторное сообщение не отправляется.
 */
final readonly class PipelineAlert
{
    public function __construct(private PipelineAlertRepository $records = new PipelineAlertRepository) {}

    private const int MAX_MESSAGE_LENGTH = 4096;

    /**
     * @param  array<string, string>  $findings  ключ находки → человекочитаемое сообщение
     */
    public function notify(array $findings): void
    {
        if ($findings === []) {
            return;
        }

        $alertingSettings = (new SafeLlmSettings)->alerting();
        if (! $alertingSettings['telegram_alerts_enabled']) {
            return;
        }

        $configuredMinutes = config('process.diagnostic_thresholds.alert_antispam_minutes');
        $antispamMinutes = is_int($configuredMinutes) || is_float($configuredMinutes) || is_string($configuredMinutes)
            ? (int) $configuredMinutes
            : $alertingSettings['alert_antispam_minutes'];
        $ttl = now()->addMinutes($antispamMinutes);
        $due = [];
        $dueKeys = [];

        foreach ($findings as $key => $message) {
            $cacheKey = "pipeline_alert:{$key}";
            if (Cache::add(key: $cacheKey, value: true, ttl: $ttl)) {
                $due[] = $message;
                $dueKeys[] = $cacheKey;
            }
        }

        if ($due === []) {
            return;
        }

        if (! $this->send($this->buildMessage($due))) {
            foreach ($dueKeys as $cacheKey) {
                Cache::forget($cacheKey);
            }
        }
    }

    /**
     * Sends a deduplicated incident alert immediately (for critical LLM / FinOps / Horizon events)
     * and marks the alert key as active so a later recovery can send `[RESOLVED]`.
     */
    public function notifyIncident(
        string $key,
        string $title,
        string $details,
        bool $critical = true,
        ?int $antispamMinutes = null,
    ): bool {
        $alertingSettings = (new SafeLlmSettings)->alerting();
        if (! $alertingSettings['telegram_alerts_enabled']) {
            return false;
        }

        $exhausted = $key === TelegramLlmAlertNotifier::ALL_ROUTES_EXHAUSTED_KEY;
        $ttlMinutes = $exhausted ? 15 : max(1, $antispamMinutes ?? $alertingSettings['alert_antispam_minutes']);
        $cacheKey = "pipeline_alert:{$key}";
        if (! Cache::add(key: $cacheKey, value: true, ttl: now()->addMinutes($ttlMinutes))) {
            return false;
        }

        if ($exhausted) {
            Cache::forget("pipeline_alert_recovery:{$key}");
        }
        Cache::put(key: "pipeline_alert_active:{$key}", value: true, ttl: now()->addHours(24));
        $this->records->markIncidentActiveDurably($key, $title);

        $emoji = $critical ? '🚨' : '⚠️';
        $message = $this->formatStructuredMessage($emoji, $title, $details);

        if (! $this->send($message)) {
            // The fallback log is itself an exhaustion alert. Retrying it per document floods disk.
            if (! $exhausted) {
                Cache::forget($cacheKey);
            }

            return false;
        }

        return true;
    }

    /**
     * Sends a `[RESOLVED]` recovery notification if the alert key was active (or when forced).
     * Preserves the active recovery marker on delivery failure so retries can succeed, and
     * deduplicates concurrent recovery sends for the same key.
     */
    public function notifyResolved(string $key, string $title, string $details = '', bool $force = false): bool
    {
        $alertingSettings = (new SafeLlmSettings)->alerting();
        if (! $alertingSettings['telegram_alerts_enabled']) {
            return false;
        }

        $lockKey = "pipeline_alert_resolving:{$key}";
        if (! Cache::add(key: $lockKey, value: true, ttl: now()->addSeconds(30))) {
            return false;
        }

        try {
            $activeKey = "pipeline_alert_active:{$key}";
            $wasActive = Cache::has($activeKey)
                || $this->records->hasDurableActiveIncident($key)
                || $this->records->hasPendingResolved($key);

            if (! $wasActive && ! $force) {
                return false;
            }

            $exhausted = $key === TelegramLlmAlertNotifier::ALL_ROUTES_EXHAUSTED_KEY;
            // Each confirmed launch can retry a pending recovery. Bound the fallback log too.
            if ($exhausted && ! Cache::add("pipeline_alert_recovery:{$key}", true, now()->addMinutes(15))) {
                return false;
            }

            $message = $this->formatStructuredMessage('✅', "[RESOLVED] {$title}", $details);
            $sent = $this->send($message);

            if ($sent) {
                Cache::forget($activeKey);
                if (! $exhausted) {
                    Cache::forget("pipeline_alert:{$key}");
                }
                $this->records->clearDurableAlertState($key);

                return true;
            }

            Cache::put(key: $activeKey, value: true, ttl: now()->addHours(24));
            $this->records->persistPendingResolved($key, $title, $details, $force);

            return false;
        } finally {
            Cache::forget($lockKey);
        }
    }

    /**
     * Retries durably queued `[RESOLVED]` notifications that previously failed delivery
     * (for example, due to missing Telegram credentials or transient API outages).
     */
    public function retryPendingResolved(): int
    {
        if (! $this->records->settingsTableAvailable()) {
            return 0;
        }

        $alertingSettings = (new SafeLlmSettings)->alerting();
        if (! $alertingSettings['telegram_alerts_enabled']) {
            return 0;
        }

        $rows = $this->records->pending();

        $delivered = 0;

        foreach ($rows as $row) {
            $decoded = is_string($row->payload) ? json_decode($row->payload, true) : null;
            if (! is_array($decoded) || ! is_string($decoded['key'] ?? null) || $decoded['key'] === '') {
                $this->records->discardInvalid($row->name);

                continue;
            }

            $key = $decoded['key'];
            $title = is_string($decoded['title'] ?? null) ? $decoded['title'] : $key;
            $details = is_string($decoded['details'] ?? null) ? $decoded['details'] : '';
            $force = (bool) ($decoded['force'] ?? true);

            if ($this->notifyResolved($key, $title, $details, $force)) {
                $delivered++;
            }
        }

        return $delivered;
    }

    /**
     * Sends a standalone informational notification (without marking an incident active or `[RESOLVED]`).
     */
    public function notifyInfo(string $title, string $details = ''): bool
    {
        $alertingSettings = (new SafeLlmSettings)->alerting();
        if (! $alertingSettings['telegram_alerts_enabled']) {
            return false;
        }

        return $this->send($this->formatStructuredMessage('ℹ️', $title, $details));
    }

    private function formatStructuredMessage(string $emoji, string $title, string $details): string
    {
        $env = $this->envBadge();
        $escapedTitle = htmlspecialchars(SecretRedactor::text($title), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $header = "{$emoji} <b>[AGELTO{$env}] {$escapedTitle}</b>";
        $footer = "\n\nПроверьте Horizon или запустите <code>php artisan process:status</code>";

        if ($details === '') {
            return $header.$footer;
        }

        $escapedDetails = htmlspecialchars(SecretRedactor::text($details), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $prefix = $header."\n\n";
        $maxBodyLength = self::MAX_MESSAGE_LENGTH - mb_strlen($prefix, 'UTF-8') - mb_strlen($footer, 'UTF-8');

        if (mb_strlen($escapedDetails, 'UTF-8') > $maxBodyLength) {
            $escapedDetails = mb_substr($escapedDetails, 0, max(0, $maxBodyLength - 1), 'UTF-8');
            $escapedDetails = preg_replace('/&[a-zA-Z0-9#]*$/u', '', $escapedDetails) ?? $escapedDetails;
            $escapedDetails .= '…';
        }

        return $prefix.$escapedDetails.$footer;
    }

    /**
     * @param  list<string>  $messages
     */
    private function buildMessage(array $messages): string
    {
        $env = $this->envBadge();

        $header = "⚠️ <b>[AGELTO{$env}] Проблемы пайплайна</b>\n\n";
        $footer = "\n\nПроверьте Horizon или запустите <code>php artisan process:status</code> / <code>php artisan pipeline:status</code>";
        $body = implode("\n", array_map(
            static fn (string $message): string => '• '.htmlspecialchars(SecretRedactor::text($message), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $messages,
        ));

        $maxBodyLength = self::MAX_MESSAGE_LENGTH - mb_strlen($header, 'UTF-8') - mb_strlen($footer, 'UTF-8');
        if (mb_strlen($body, 'UTF-8') > $maxBodyLength) {
            $body = mb_substr($body, 0, max(0, $maxBodyLength - 1), 'UTF-8');
            $body = preg_replace('/&[a-zA-Z0-9#]*$/u', '', $body) ?? $body;
            $body .= '…';
        }

        return $header.$body.$footer;
    }

    private function envBadge(): string
    {
        $configuredEnv = config('app.env');
        $envName = is_string($configuredEnv) ? $configuredEnv : 'unknown';

        return $envName !== 'production' ? ' ['.mb_strtoupper($envName).']' : '';
    }

    private function send(string $message): bool
    {
        $token = config('services.telegram.bot_token');
        $chatId = config('services.telegram.chat_id');

        if (! is_string($token) || $token === '' || ! is_string($chatId) || $chatId === '') {
            LogChannel::Alerts->warning('PipelineAlert: Telegram канал не настроен, алерт отправлен в лог', ['message' => $message]);

            return false;
        }

        try {
            $apiUrl = config('services.telegram.api_url', 'https://api.telegram.org');
            if (! is_string($apiUrl)) {
                throw new \InvalidArgumentException('Invalid Telegram API origin.');
            }

            return app(TelegramOutbound::class)->send(
                new SafeUrl(rtrim($apiUrl, '/')."/bot{$token}/sendMessage"),
                new HttpRequestPayload(['content-type' => 'application/json'], json_encode([
                    'chat_id' => $chatId, 'text' => $message, 'parse_mode' => 'HTML',
                ], JSON_THROW_ON_ERROR)));
        } catch (\Throwable $e) {
            LogChannel::Alerts->error('PipelineAlert: не удалось отправить уведомление', [
                'message' => $message,
                'exception_class' => $e::class,
            ]);

            return false;
        }
    }
}
