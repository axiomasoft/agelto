<?php

declare(strict_types=1);

namespace App\Enums\Llm;

/** Исход освобождения одного зависшего `unknown`-резерва, перепроверенный под блокировками. */
enum StaleReservationRelease: string
{
    case Released = 'released';
    /** Между отбором и блокировкой запрос получил чек и вышел из `unknown`/`abandoned_unknown`. */
    case RequestResolved = 'request_resolved';
    /** Резерв уже закрыт другим путём (settle, консервативное списание, параллельный запуск). */
    case ReservationClosed = 'reservation_closed';
}
