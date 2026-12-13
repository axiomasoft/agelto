<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

/**
 * Единое извлечение канонического external_id вложения ЕИС из URL скачивания,
 * чтобы HTML- и XML-парсеры порождали идентичные ключи документов и не плодили дубликаты.
 */
final class EisDocumentIdExtractor
{
    public static function fromUrl(?string $href): ?string
    {
        if ($href === null || $href === '') {
            return null;
        }

        $path = parse_url($href, PHP_URL_PATH);
        $query = parse_url($href, PHP_URL_QUERY);
        if (! is_string($query)) {
            return null;
        }

        parse_str($query, $params);

        if (is_string($path)) {
            if (preg_match('~^/223/([a-z0-9]+)/public/download/download\.html$~i', $path, $m) === 1
                && isset($params['id']) && is_string($params['id']) && ctype_digit($params['id'])) {
                return '223:'.strtolower($m[1]).':'.$params['id'];
            }

            if (preg_match('~^/epz/main/public/download/downloadDocument\.html$~i', $path) === 1
                && isset($params['id']) && is_string($params['id']) && trim($params['id']) !== '') {
                return 'epz:'.trim($params['id']);
            }

            if (preg_match('~^/pgz/documentdownload$~i', $path) === 1
                && isset($params['documentId']) && is_string($params['documentId']) && trim($params['documentId']) !== '') {
                return 'pgz:'.trim($params['documentId']);
            }

            if (preg_match('~^/44fz/filestore/public/1\.0/download/([a-z0-9]+)/file\.html$~i', $path) === 1
                && isset($params['uid']) && is_string($params['uid']) && trim($params['uid']) !== '') {
                return trim($params['uid']);
            }
        }

        if (isset($params['uid']) && is_string($params['uid']) && trim($params['uid']) !== '') {
            return trim($params['uid']);
        }

        return null;
    }
}
