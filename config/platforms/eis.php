<?php

declare(strict_types=1);

use App\Enums\Procurement\Platform\SourceTransport;
use App\Services\Procurement\Document\CatalogDocumentAccess;

// Config-only Definition policy, used by validation and explicit catalog sync.
return [
    'readiness' => [
        'certificates' => ['zakupki.gov.ru' => array_values(array_map(
            static fn (string|array $entry): string => is_array($entry) ? (string) $entry['sha256'] : $entry,
            json_decode((string) file_get_contents(__DIR__.'/eis-ca.json'), true, flags: JSON_THROW_ON_ERROR),
        ))],
        'direct_profile' => env('EIS_DIRECT_HEALTH_PROFILE', 'eis.direct-health'),
        'endpoint' => 'diagnostic',
        'selector' => 'form[action*="extendedsearch"], input[name="searchString"]',
        'access_check_selector' => '#anubis_challenge, script[src*="/.within.website/x/"]',
        'crl_urls' => [
            'http://nuc-cdp.digital.gov.ru/cdp/subca_ssl_rsa2024_dv.crl',
            'http://nuc-cdp.voskhod.ru/cdp23/subca_ssl_rsa2024_dv.crl',
        ],
    ],
    'okpd2' => [
        'children_endpoint' => 'https://zakupki.gov.ru/epz/api/nsi/okpd2/children.html',

        // Корень поддерева пересборки — раздел `F` «Сооружения и строительные работы»
        // задаётся параметром: ветка 223-ФЗ
        // и любое расширение пойдут от другого корня, снимаемого тем же запросом.
        'root_external_id' => '8873866',

        // Уровень корня в нумерации карты (раздел = 1): дети получают `root_level + 1`, поэтому
        // классы `41`/`42`/`43` ложатся уровнем 2.
        // Значение читается только когда корня НЕТ в таблице (сам раздел `F` в карту не пишется).
        'root_level' => 1,

        // Потолок запросов на прогон, жёсткий: обход до уровня групп стоит 14 запросов
        // с запасом на появление новых подклассов. Полный обход
        // до листьев сюда сознательно не помещается: остаток честно
        // помечается «не обойдено» в отчёте команды.
        'max_requests' => 20,
    ],
    'documents_allowed_hosts' => [
        'zakupki.gov.ru',
        'filestore.zakupki.gov.ru',
        'epz.zakupki.gov.ru',
        'storage.zakupki.gov.ru',
    ],

    'block_size' => 500,
    'document_access_resolver' => CatalogDocumentAccess::class,
    'source_timezone' => env('EIS_SOURCE_TIMEZONE', 'Europe/Moscow'),
    'budgets' => [
        // Агрегатный лимит origin https://zakupki.gov.ru:443 (под пул из 5 прокси по 10 req/min).
        'origin_budget' => ['rate_per_minute' => 50, 'burst' => 5, 'max_inflight' => 5],
        // Лимит одного маршрута (прокси) к ЕИС: 10 обращений в минуту.
        'route_origin_budget' => ['rate_per_minute' => 10, 'burst' => 2, 'max_inflight' => 1],
        // Лимит одного внешнего RU IP (egress_id): 10 обращений в минуту, <= 1 одновременный запрос на IP.
        'egress_origin_budget' => ['rate_per_minute' => 10, 'burst' => 2, 'max_inflight' => 1],
    ],
    'stage_route_profiles' => [
        'listing' => env('EIS_LISTING_ROUTE_PROFILE', 'eis-listing'),
        'detail' => env('EIS_DETAIL_ROUTE_PROFILE', 'eis-detail'),
        'status_refresh' => env('EIS_STATUS_ROUTE_PROFILE', 'eis-detail'),
        'download' => env('EIS_DOWNLOAD_ROUTE_PROFILE', 'eis-download'),
    ],
    // Режим транспорта первичного CSV листинга: `http` или `desktop_browser` (через agelto-desktop-worker + Session-Broker).
    'listing_transport' => env('EIS_LISTING_TRANSPORT', SourceTransport::Http->value),
    // Режим транспорта карточек (HTML-вкладки, viewXml.html, обновление статусов): `http` или `desktop_browser`.
    'detail_transport' => env('EIS_DETAIL_TRANSPORT', SourceTransport::Http->value),
    // Переключатель формата листинга: `csv` (по умолчанию, до 500 строк/блок) или `rss` (`/epz/order/extendedsearch/rss`).
    'listing_source_mode' => env('EIS_LISTING_SOURCE_MODE', 'csv'),
    // Переключатель источника карточки 44-ФЗ: `html` (4 вкладки), `xml_with_html_fallback` (`printForm/viewXml.html` + fallback на HTML) или `xml`.
    'detail_source_mode' => env('EIS_DETAIL_SOURCE_MODE', 'html'),
    // Задержка (сек) повторного запроса при пустом 0-байтном ответе Varnish ЕИС на «холодном» кэше.
    'varnish_empty_retry_seconds' => (int) env('EIS_VARNISH_EMPTY_RETRY_SECONDS', 4),
    'listing_desktop' => [
        'route_profile' => env('EIS_LISTING_DESKTOP_ROUTE_PROFILE'),
        'poll_defer_seconds' => (int) env('EIS_LISTING_DESKTOP_POLL_DEFER_SECONDS', 30),
        'max_attempts' => (int) env('EIS_LISTING_DESKTOP_MAX_ATTEMPTS', 3),
        'allow_direct' => filter_var(env('EIS_LISTING_DESKTOP_ALLOW_DIRECT', false), FILTER_VALIDATE_BOOL),
    ],
    'detail_desktop' => [
        'route_profile' => env('EIS_DETAIL_DESKTOP_ROUTE_PROFILE'),
        'poll_defer_seconds' => (int) env('EIS_DETAIL_DESKTOP_POLL_DEFER_SECONDS', 30),
        'max_attempts' => (int) env('EIS_DETAIL_DESKTOP_MAX_ATTEMPTS', 3),
        'allow_direct' => filter_var(env('EIS_DETAIL_DESKTOP_ALLOW_DIRECT', false), FILTER_VALIDATE_BOOL),
    ],
    'listing_bounds' => [
        'max_blocks' => 12,
        'min_interval_cents' => 100000,
        'max_depth' => 20,
        'max_partitions' => 10000,
        'parser_seconds' => 5,
    ],
    'endpoints' => [
        'listing' => [
            'target' => 'csv',
            'url' => 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html',
            'profile' => [
                'code' => 'eis.csv_export',
                'connect_seconds' => 5,
                'low_speed_seconds' => 30,
                'total_seconds' => 90,
                'max_entity_bytes' => 16777216,
                'max_text_bytes' => 50331648,
                'redirects' => 3,
                'attempts' => 3,
                'distinct_routes' => 2,
                'delays_ms' => [200, 600],
                'response_kind' => 'text',
                'charset_default' => 'Windows-1251',
                'version' => 1,
            ],
        ],
        'card' => [
            'target' => 'card',
            'url' => 'https://zakupki.gov.ru/epz/order/notice/',
            'profile' => [
                'code' => 'eis.card_tab',
                'connect_seconds' => 5,
                'low_speed_seconds' => 15,
                'total_seconds' => 30,
                'max_entity_bytes' => 8388608,
                'max_text_bytes' => 25165824,
                'redirects' => 3,
                'attempts' => 3,
                'distinct_routes' => 2,
                'delays_ms' => [200, 600],
                'response_kind' => 'text',
                'charset_default' => 'UTF-8',
                'version' => 1,
            ],
        ],
        'document' => [
            'target' => 'document.'.substr(hash('sha256', 'origin:v1:https://zakupki.gov.ru:443'), 0, 16),
            'url' => 'https://zakupki.gov.ru/',
            'profile' => [
                'code' => 'eis.document',
                'connect_seconds' => 10,
                'low_speed_seconds' => 30,
                'total_seconds' => 300,
                'max_entity_bytes' => 268435456,
                'max_text_bytes' => null,
                'redirects' => 3,
                'attempts' => 4,
                'distinct_routes' => 2,
                'delays_ms' => [1000, 2000, 4000],
                'response_kind' => 'binary',
                'charset_default' => null,
                'version' => 1,
            ],
        ],
        'diagnostic' => [
            'target' => 'eis.diagnostic',
            'url' => 'https://zakupki.gov.ru/epz/order/extendedsearch/results.html',
            'profile' => [
                'code' => 'eis.diagnostics',
                'connect_seconds' => 5,
                'low_speed_seconds' => 10,
                'total_seconds' => 20,
                'max_entity_bytes' => 2097152,
                'max_text_bytes' => 6291456,
                'redirects' => 3,
                'attempts' => 2,
                'distinct_routes' => 2,
                'delays_ms' => [200],
                'response_kind' => 'text',
                'charset_default' => 'UTF-8',
                'version' => 1,
            ],
        ],
    ],
];
