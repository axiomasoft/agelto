<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use App\Settings\AlertingAndDiagnosticsSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Events\LongWaitDetected;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;

test('Horizon LongWaitDetected отправляет дедуплицированный Telegram-алерт и уважает AlertingAndDiagnosticsSettings', function (): void {
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
    ]);
    Cache::forget('pipeline_alert:horizon_long_wait:process_ai:process-ai');
    Cache::forget('pipeline_alert_active:horizon_long_wait:process_ai:process-ai');
    Cache::forget('pipeline_alert:horizon_long_wait:process_short:process-acquisition');
    Cache::forget('pipeline_alert_active:horizon_long_wait:process_short:process-acquisition');

    $wire = new WireFixture;
    try {
        new PermitFixtures($wire);
        $profile = TransportFixtures::profile([
            'code' => 'notification.telegram',
            'attempts' => 1,
            'distinct_routes' => 1,
            'delays_ms' => [],
            'redirects' => 0,
        ]);
        $origin = $wire->url('/')->origin;
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
            new ProviderKey('telegram'),
            [new SourceTargetDefinition('provider:telegram:notification', 'notification', $origin, [$profile])],
        ));
        ProxymaCallerFixtures::install($wire);
        config(['services.telegram.api_url' => $origin->value()]);
        app()->instance(TelegramOutbound::class, new TelegramOutbound($wire->policy()));
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);

        // 1. Dispatch LongWaitDetected -> Telegram alert sent with queue, connection, wait seconds, threshold
        event(new LongWaitDetected('process_ai', 'process-ai', 185));

        expect($wire->receipts())->toHaveCount(1);
        $text = json_decode((string) base64_decode((string) $wire->receipts()[0]['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'];
        expect($text)->toContain('Horizon')
            ->and($text)->toContain('process-ai')
            ->and($text)->toContain('process_ai')
            ->and($text)->toContain('185с')
            ->and($text)->toContain('порог 120с');

        // 2. Duplicate event within antispam window -> deduplicated
        event(new LongWaitDetected('process_ai', 'process-ai', 220));
        expect($wire->receipts())->toHaveCount(1);

        // 3. When telegram_alerts_enabled=false in AlertingAndDiagnosticsSettings -> no Telegram sent
        if (DB::table('prc_settings')->where('group', AlertingAndDiagnosticsSettings::group())->exists()) {
            $settings = app(AlertingAndDiagnosticsSettings::class);
            $settings->telegram_alerts_enabled = false;
            $settings->save();
            app()->forgetInstance(AlertingAndDiagnosticsSettings::class);

            event(new LongWaitDetected('process_short', 'process-acquisition', 95));
            expect($wire->receipts())->toHaveCount(1);
        }
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});
