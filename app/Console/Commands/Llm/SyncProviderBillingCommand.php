<?php

declare(strict_types=1);

namespace App\Console\Commands\Llm;

use App\Services\Llm\Billing\ProviderBillingSyncService;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'llm:billing:sync', description: 'Синхронизировать расходы LLM-аккаунтов с API провайдеров и выполнить spend guard')]
#[Signature('llm:billing:sync {--days=7 : Окно сверки в днях (1..180)}')]
final class SyncProviderBillingCommand extends Command
{
    public function handle(ProviderBillingSyncService $billingSync): int
    {
        $days = filter_var(
            $this->option('days'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 180]],
        );

        if ($days === false) {
            $this->error('Некорректный параметр --days: ожидается целое число от 1 до 180.');

            return self::INVALID;
        }

        $adminKey = config('llm.credentials.openai_admin');
        if (! is_string($adminKey) || trim($adminKey) === '') {
            $this->info('OpenAI Admin API key (OPENAI_ADMIN_KEY) не настроен; выполнена локальная проверка spend guard.');
        }

        $result = $billingSync->sync(windowDays: $days);

        if ($result->openAiSynced) {
            $this->info(sprintf(
                'OpenAI Costs API (%d дн.): $%s, сверено аккаунтов: %d, дрейф: %d.',
                $result->windowDays,
                bcdiv((string) $result->openAiReportedTotalMicros, '1000000', 4),
                count($result->reconciledAccountIds),
                count($result->driftAccountIds),
            ));
        }

        if ($result->openAiSyncError !== null) {
            $this->warn('Ошибка синхронизации OpenAI Costs API (локальный spend guard выполнен): '.$result->openAiSyncError);
        }

        if ($result->pausedAccountIds !== []) {
            $this->warn(sprintf('Spend guard поставил на паузу аккаунтов: %d.', count($result->pausedAccountIds)));
        }

        if ($result->lowBalanceAccountIds !== []) {
            $this->warn(sprintf('Аккаунтов с низким балансом: %d.', count($result->lowBalanceAccountIds)));
        }

        return self::SUCCESS;
    }
}
