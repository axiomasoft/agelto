<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Enums\Procurement\Proxy\ProxyPanel;
use App\Enums\Procurement\Proxy\ProxySlot;
use App\Enums\Procurement\Proxy\ProxySubjectType;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Catalog\BindingAdapter;
use Proxyma\Application\Extensions\DefinitionRegistry;
use Proxyma\Contracts\Extensions\ExtensionProvider;
use Proxyma\Domain\Execution\AdmissionLockTier;
use Proxyma\Domain\Panels\ExtensionDefinition;
use Proxyma\Domain\Panels\ExtensionKind;
use Proxyma\Domain\Panels\PanelSlot;
use Proxyma\Domain\Panels\SubjectResolverDefinition;
use Proxyma\Domain\Policy\PanelDefinition;

final readonly class PanelProvider implements ExtensionProvider
{
    public function __construct(private BindingAdapter $bindings, private AdapterSendGuard $guard) {}

    public function register(DefinitionRegistry $registry): void
    {
        $registry->registerSubjectResolver(new SubjectResolverDefinition('agelto.subjects', $this->bindings,
            array_column(ProxySubjectType::cases(), 'value')));
        $panels = [
            ProxyPanel::Acquisition->value => [ProxySlot::Listing, ProxySlot::Detail, ProxySlot::StatusRefresh, ProxySlot::Diagnostic, ProxySlot::DirectHealth],
            ProxyPanel::Document->value => [ProxySlot::Download],
            ProxyPanel::Reference->value => [ProxySlot::Reference],
            ProxyPanel::Provider->value => [ProxySlot::Llm],
            ProxyPanel::Notification->value => [ProxySlot::Notification],
        ];
        foreach ($panels as $panel => $slots) {
            $registry->registerPanel(new PanelDefinition($panel, 'agelto.subjects',
                array_map(static fn (ProxySlot $slot): PanelSlot => new PanelSlot($slot->value,
                    ['timeout.connect_ms', 'timeout.read_ms', 'timeout.total_ms', 'retry.max_attempts',
                        'retry.delays_ms', 'http.max_redirects', 'route.allow_direct', 'routes.denied', 'destinations.allowed', 'route.strategy']), $slots)));
        }
        $registry->registerExtension(new ExtensionDefinition('agelto.adapter', ExtensionKind::LockedAdmissionGuard,
            $this->guard, tier: AdmissionLockTier::AdapterGuard));
    }
}
