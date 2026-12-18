<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\AgentHub;

use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Discovery\Execution\Capture;
use App\Services\Procurement\Discovery\Execution\MissingReceipt;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Execution\Work;
use App\Services\Procurement\Discovery\Text;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\Config;
use Ramsey\Uuid\Uuid;
use Throwable;

final readonly class StoredReceiptCapture implements Capture
{
    public function __construct(
        private EvaluationRepository $evaluation,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private AgentHubWireCodec $codec,
    ) {}

    public function fetch(Work $work): Receipt|MissingReceipt
    {
        try {
            $task = DiscoveryTask::task();
            $rules = Text::hash([Config::string('discovery.agenthub_target'), $task->prompt->hash, $task->schema->hash]);
            $replay = Uuid::uuid5(Uuid::NAMESPACE_URL, 'document_discovery/'.$work->key)->toString();
            $correlation = 'document_discovery:'.$work->key;
            $payload = Text::payload($work->text, $work->policy);
            $hash = hash('sha256', $correlation.':'.$rules.':'.hash('sha256', $payload));
            $identity = new RequestIdentity($rules, $hash, OperationPurpose::Generate, 0, $replay);
            $logical = $this->evaluation->logicalRequest($identity->logicalKey);
            if ($logical === null || $logical->string('consumer_correlation_id') !== $correlation) {
                return MissingReceipt::Unavailable;
            }
            $physical = $this->evaluation->latestCall($logical->string('logical_request_id'));
            if ($physical === null) {
                return MissingReceipt::Unavailable;
            }
            $receipt = $this->receipts->inspect($this->requests->get($physical->string('physical_call_id')));
            if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
                return MissingReceipt::Unavailable;
            }
            $usage = $receipt->assessment->usage;

            return new Receipt($work->key, $this->codec->decodeGeneration($receipt)->modelJson,
                $usage === null ? 0 : $usage->uncachedInput + $usage->cachedInput,
                $usage === null ? 0 : $usage->output + $usage->thinking, 'controllm/'.$replay);
        } catch (Throwable) {
            // A missing local copy never proves the provider lost a request.
            return MissingReceipt::Unavailable;
        }
    }
}
