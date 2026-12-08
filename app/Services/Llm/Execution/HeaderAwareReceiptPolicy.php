<?php

declare(strict_types=1);

namespace App\Services\Llm\Execution;

use App\Dto\Llm\Requests\ProviderErrorClassification;
use App\Dto\Llm\Requests\ReceiptAssessment;
use App\Enums\Llm\OperationPurpose;

interface HeaderAwareReceiptPolicy extends ReceiptPolicy
{
    /** @param array<string, string|list<string>> $headers */
    public function assessWithHeaders(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment;

    /** @param array<string, string|list<string>> $headers */
    public function classifyHttpError(int $httpStatus, string $body, array $headers = [], ?int $nowTimestamp = null): ProviderErrorClassification;
}
