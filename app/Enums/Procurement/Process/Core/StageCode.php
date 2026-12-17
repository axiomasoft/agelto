<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

enum StageCode: string
{
    case Listing = 'listing';
    case Detail = 'detail';
    case StatusRefresh = 'status_refresh';
    case Download = 'download';
    case Prepare = 'prepare';
    case Screening = 'screening';
    case Extraction = 'extraction';
    case Publication = 'publication';

    public function label(): string
    {
        return match ($this) {
            self::Listing => 'Поиск закупок',
            self::Detail => 'Получение карточки',
            self::StatusRefresh => 'Обновление статуса закупки',
            self::Download => 'Скачивание документов',
            self::Prepare => 'Подготовка файлов',
            self::Screening => 'Определение типа документа',
            self::Extraction => 'Извлечение данных',
            self::Publication => 'Публикация результата',
        };
    }
}
