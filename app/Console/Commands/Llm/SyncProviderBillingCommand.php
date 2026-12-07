<?php

declare(strict_types=1);

namespace App\Console\Commands\Llm;

use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'llm:billing:sync', description: 'Синхронизировать расходы LLM-аккаунтов с API провайдеров')]
#[Signature('llm:billing:sync {--days=7 : Окно сверки в днях (1..180)}')]
final class SyncProviderBillingCommand extends Command
{
    public function handle(): int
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
            $this->info('OpenAI Admin API key (OPENAI_ADMIN_KEY) не настроен; сверка расходов пропущена.');

            return self::SUCCESS;
        }

        $this->info("Сверка биллинга за последние {$days} дн. подготовлена (основной клиент Admin Costs API подключается в P2.4).");

        return self::SUCCESS;
    }
}
