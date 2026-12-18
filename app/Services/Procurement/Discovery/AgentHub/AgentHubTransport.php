<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\AgentHub;

use App\Services\Procurement\Discovery\Execution\Admission;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Execution\Transport;
use App\Services\Procurement\Discovery\Text;
use DomainException;
use Illuminate\Support\Str;

final readonly class AgentHubTransport implements Transport
{
    public function __construct(private Gateway $gateway = new ControLlmGateway) {}

    public function target(): string
    {
        $id = config('discovery.agenthub_target');
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new DomainException('agenthub_target_required');
        }

        return 'agenthub/'.$id;
    }

    public function receipt(string $key, string $text, array $policy): Receipt
    {
        if (! Admission::enabled()) {
            throw new DomainException('discovery_disabled');
        }
        $payload = Text::payload($text, $policy);
        if (strlen($payload) + strlen(DiscoveryTask::PROMPT) > 65536 || mb_strlen($text) > 16000) {
            throw new DomainException('input_too_large');
        }

        return $this->gateway->generate(substr($this->target(), 9), $key, $payload);
    }
}
