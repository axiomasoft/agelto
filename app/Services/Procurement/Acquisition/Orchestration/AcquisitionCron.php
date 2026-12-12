<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Orchestration;

use Cron\CronExpression;

/** У синтаксически верного cron может не быть ближайшей даты, например 31 февраля. */
final readonly class AcquisitionCron
{
    private CronExpression $expression;

    public function __construct(string $cron, private string $timezone)
    {
        if (! in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException('Неизвестный часовой пояс расписания.');
        }

        try {
            $this->expression = new CronExpression($cron);
        } catch (\InvalidArgumentException $failure) {
            throw new \InvalidArgumentException('Invalid acquisition schedule.', previous: $failure);
        }

        // «?» пропускает поле. Без нормализации библиотека при пустом списке дат читает индекс 0.
        foreach ([CronExpression::DAY, CronExpression::WEEKDAY] as $position) {
            if ($this->expression->getExpression($position) === '?') {
                $this->expression->setPart($position, '*');
            }
        }
    }

    public static function isRunnable(string $cron): bool
    {
        try {
            (new self($cron, 'UTC'))->next('now');

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function next(string $from, bool $allowCurrent = false): \DateTimeImmutable
    {
        try {
            return \DateTimeImmutable::createFromMutable($this->expression->getNextRunDate($from, 0, $allowCurrent, $this->timezone));
        } catch (\RuntimeException $failure) {
            throw new \InvalidArgumentException('Не удалось определить следующую дату запуска.', previous: $failure);
        }
    }
}
