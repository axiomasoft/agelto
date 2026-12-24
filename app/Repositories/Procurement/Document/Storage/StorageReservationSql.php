<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Enums\Procurement\Document\StorageReservationStatus;

/** SQL-литералы для постоянных условий IN, включая предикаты частичных индексов. */
final class StorageReservationSql
{
    public const string ACCOUNTED =
        "'".StorageReservationStatus::Reserved->value
        ."','".StorageReservationStatus::Writing->value
        ."','".StorageReservationStatus::Staged->value
        ."','".StorageReservationStatus::Cleaning->value
        ."'";
}
