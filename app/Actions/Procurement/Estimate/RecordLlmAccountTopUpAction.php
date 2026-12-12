<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Guards\Admin\Permissions\ProviderPermission;
use App\Models\User;
use ControLlm\Application\Actions\RecordAccountTopUpAction;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RecordLlmAccountTopUpAction
{
    public function __construct(private RecordAccountTopUpAction $recordTopUp) {}

    public function execute(
        User $actor,
        string $accountId,
        string $amountUsd,
        string $reason,
        ?string $submissionId = null,
    ): LlmAccount {
        if (
            ! $actor->hasPermission(ProcessControlPermission::EstimatePipelineControlPageView, panelId: 'admin')
            || ! $actor->hasPermission(ProviderPermission::Update, panelId: 'admin')
        ) {
            throw new AuthorizationException('Недостаточно прав для фиксации пополнения аккаунта LLM.');
        }

        if (! Str::isUuid($accountId)) {
            throw new InvalidArgumentException('Некорректный идентификатор аккаунта LLM.');
        }

        $normalized = str_replace(',', '.', trim($amountUsd));
        if (preg_match('/^\d+(?:\.\d{1,6})?$/', $normalized) !== 1 || ! is_numeric($normalized)) {
            throw new InvalidArgumentException('Сумма пополнения должна быть положительным числом (до 6 знаков после запятой).');
        }

        $microsString = bcmul($normalized, '1000000', 0);
        if (bccomp($microsString, '0', 0) <= 0 || bccomp($microsString, (string) PHP_INT_MAX, 0) > 0) {
            throw new InvalidArgumentException('Сумма пополнения выходит за допустимые пределы.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Укажите причину или номер документа пополнения.');
        }

        $resolvedSubmissionId = is_string($submissionId) ? trim($submissionId) : '';
        if ($resolvedSubmissionId === '') {
            throw new InvalidArgumentException('Требуется стабильный идентификатор операции пополнения (submission_id).');
        }

        $actorLabel = $actor->email !== '' ? $actor->email : 'user#'.$actor->id;

        return $this->recordTopUp->execute(
            accountId: $accountId,
            amountMicros: (int) $microsString,
            actor: $actorLabel,
            reason: $trimmedReason,
            submissionId: $resolvedSubmissionId,
        );
    }
}
