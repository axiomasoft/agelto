<?php

declare(strict_types=1);

use App\Actions\Llm\RecordLlmAccountTopUpAction;
use App\Dto\Procurement\Ai\Batch\DirectBatchBillingSummary;
use App\Dto\Procurement\Ai\Output\MoneyDecimal;
use App\Repositories\Llm\CostDailyRepository;
use App\Repositories\Procurement\Ai\Batch\DirectBatchBillingRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchBillingService;

arch('пополнения, резервы и расходы LLM не используют float')
    ->expect([
        RecordLlmAccountTopUpAction::class,
        CostDailyRepository::class,
        DirectBatchBillingService::class,
        DirectBatchBillingRepository::class,
        DirectBatchBillingSummary::class,
    ])
    ->not->toUseFloat();

arch('денежные суммы сметы масштабируются без float')
    ->expect(MoneyDecimal::class)
    ->not->toUseFloat();
