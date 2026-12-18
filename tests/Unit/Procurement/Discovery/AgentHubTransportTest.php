<?php

declare(strict_types=1);

use App\Filament\Resources\Procurement\Discovery\DocumentDiscoveryResource;
use App\Services\Procurement\Discovery\AgentHub\AgentHubTransport;
use App\Services\Procurement\Discovery\AgentHub\DiscoveryTask;
use App\Services\Procurement\Discovery\AgentHub\Gateway;
use App\Services\Procurement\Discovery\Execution\Admission;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Operator\Decision;
use App\Services\Procurement\Discovery\Operator\DiscoveryPermission;
use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use App\Services\Procurement\Discovery\Validation\DiscoveryValidator;
use AzGuard\Facades\AzGuard;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('Discovery флаг закрывает навигацию и прямые действия', function (): void {
    config(['discovery.enabled' => false]);
    expect(DocumentDiscoveryResource::shouldRegisterNavigation())->toBeFalse()
        ->and(DocumentDiscoveryResource::canAccess())->toBeFalse()
        ->and(fn () => (new Admission)->check())->toThrow(DomainException::class, 'discovery_disabled')
        ->and(fn () => (new Decision('', '', '', 1, 'confirm', 'Тест'))->apply())->toThrow(HttpException::class);
    config(['discovery.enabled' => true]);
    expect(DocumentDiscoveryResource::shouldRegisterNavigation())->toBeTrue()
        ->and(DocumentDiscoveryResource::canAccess())->toBeFalse();
    expect(AzGuard::panel('admin')->catalog()->has(DiscoveryPermission::Decide->value))->toBeTrue();
});

test('адаптер маскирует текст и словарь и передаёт ровно одну выбранную цель', function (): void {
    $id = (string) Str::uuid();
    config(['discovery.enabled' => true, 'discovery.agenthub_target' => $id]);
    $fake = new class implements Gateway
    {
        public string $payload = '';

        public string $id = '';

        public function generate(string $target, string $key, string $payload): Receipt
        {
            $this->id = $target;
            $this->payload = $payload;

            return new Receipt($key, '{}', 12, 5, 'fixture');
        }
    };
    $transport = new AgentHubTransport($fake);
    $policy = ['dictionary' => [['label' => 'Иванов Иван Иванович']], 'blacklist' => [['aliases' => ['test@example.org']]]];
    $receipt = $transport->receipt('test', 'Телефон +7 (999) 123-45-67', $policy);
    expect($receipt->promptTokens)->toBe(12)->and($receipt->requestKey)->toBe('test')
        ->and($fake->id)->toBe($id)->and($fake->payload)->not->toContain('Иванов', 'example.org', '999')->toContain('[ПДн]')
        ->and(fn () => $transport->receipt('test', str_repeat('a', 16001), $policy))->toThrow(DomainException::class, 'input_too_large');
});

test('тестовая среда запрещает реальную отправку даже с выбранной целью', function (): void {
    Http::preventStrayRequests();
    $policy = ['dictionary' => [], 'blacklist' => []];
    config(['discovery.enabled' => true, 'discovery.agenthub_target' => null]);
    $transport = new AgentHubTransport;
    expect(fn () => $transport->receipt('test', 'text', $policy))->toThrow(DomainException::class, 'agenthub_target_required');
    config(['discovery.agenthub_target' => (string) Str::uuid()]);
    expect(fn () => $transport->receipt('test', 'text', $policy))->toThrow(DomainException::class, 'live_transport_forbidden');
    config(['discovery.enabled' => false]);
    expect(fn () => $transport->receipt('test', 'text', $policy))->toThrow(DomainException::class, 'discovery_disabled');
    Http::assertNothingSent();
});

test('ControLlm компилирует контракт, строгий null не отменяет проверку цитат', function (): void {
    $task = DiscoveryTask::task();
    $wire = (new ProviderSchemaCompiler)->compile($task->schema);
    $strict = (new OpenAiStrictSchemaCompiler)->strictify($wire->definition);
    expect($strict['additionalProperties'])->toBeFalse();
    expect($wire->definition['required'])->toContain('evidence');
    $body = '{"schema":"document-discovery/1","outcome":"insufficient","summary":"","terms":[],"nodes":[],"edges":[],"evidence":null,"excluded_code":null}';
    $validate = fn (string $json) => (new DiscoveryValidator)->validate($json, ['f1' => 'Текст'], ['dictionary' => [], 'blacklist' => []], new Taxonomy);
    expect($validate($body)->clean)->not->toHaveKey('evidence')
        ->and(fn () => $validate(str_replace('insufficient', 'excluded', $body)))->toThrow(DomainException::class);
});

test('подтверждение типа отдельно от предложения, бессрочный запрет терминален', function (): void {
    $candidate = ['status' => 'candidate'];
    $decision = fn (string $action, ?string $analyzer = null) => new Decision('', '', '', 1, $action, 'Тест', $analyzer);
    $confirmed = $decision('confirm')->transition($candidate);
    $approved = $decision('propose', 'tech_spec')->transition($confirmed);
    $ignored = $decision('ignored_forever')->transition($approved);
    expect($confirmed)->toBe(['status' => 'candidate', 'confirmed' => true])
        ->and($approved['status'])->toBe('approved_for_pipeline')->and($approved['matcher'] ?? null)->toBe('tech_spec')
        ->and($ignored['status'])->toBe('ignored_forever')
        ->and(fn () => $decision('propose', 'tech_spec')->transition($candidate))->toThrow(DomainException::class, 'invalid_transition')
        ->and(fn () => $decision('propose', 'missing')->transition($confirmed))->toThrow(DomainException::class, 'analyzer_required')
        ->and(fn () => $decision('confirm')->transition($ignored))->toThrow(DomainException::class, 'terminal_term');
});

test('DISCOVERY_ENABLED по умолчанию выключен и не принимает произвольный текст', function (): void {
    $oldServer = $_SERVER['DISCOVERY_ENABLED'] ?? null;
    $oldEnv = $_ENV['DISCOVERY_ENABLED'] ?? null;
    $old = getenv('DISCOVERY_ENABLED');
    try {
        unset($_ENV['DISCOVERY_ENABLED'],$_SERVER['DISCOVERY_ENABLED']);
        putenv('DISCOVERY_ENABLED');
        $read = static fn () => data_get(require config_path('discovery.php'), 'enabled');
        expect($read())->toBeFalse();
        $_SERVER['DISCOVERY_ENABLED'] = 'true';
        expect($read())->toBeTrue();
        $_SERVER['DISCOVERY_ENABLED'] = 'false';
        expect($read())->toBeFalse();
        $_SERVER['DISCOVERY_ENABLED'] = 'unexpected';
        expect($read())->toBeFalse();
    } finally {
        unset($_ENV['DISCOVERY_ENABLED'],$_SERVER['DISCOVERY_ENABLED']);
        if ($oldServer !== null) {
            $_SERVER['DISCOVERY_ENABLED'] = $oldServer;
        }
        if ($oldEnv !== null) {
            $_ENV['DISCOVERY_ENABLED'] = $oldEnv;
        }
        putenv($old === false ? 'DISCOVERY_ENABLED' : 'DISCOVERY_ENABLED='.$old);
    }
});
