<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Parsing\Validation\ParsingRuleValidator;

function urlSafetyListingRules(string $url): array
{
    return [
        'format' => 'csv',
        'transport' => ['method' => 'GET', 'page_param' => 'page', 'page_size_param' => 'size', 'default_page_size' => 50],
        'date_parsing' => ['formats' => ['d.m.Y'], 'timezone' => 'Europe/Moscow'],
        'csv_dialect' => ['delimiter' => ';', 'enclosure' => '"', 'escape' => '\\', 'encoding' => 'UTF-8', 'strip_bom' => true, 'skip_empty_rows' => true, 'header_row_index' => 0],
        'columns' => ['columns' => [['target_field' => 'external_id', 'header_aliases' => ['Номер'], 'required' => true]]],
        'detail_url_template' => $url,
    ];
}

test('шаблон адреса карточки отклоняет неоднозначный номер и небезопасный адрес', function (string $url, string $code): void {
    $result = app(ParsingRuleValidator::class)->validate(StageCode::Listing, urlSafetyListingRules($url));
    expect($result->valid)->toBeFalse()->and(array_column($result->issues, 'code'))->toContain($code);
})->with([
    ['https://example.test/card', 'url.missing_or_duplicate_placeholder'],
    ['https://example.test/{regNumber}?id={regNumber}', 'url.missing_or_duplicate_placeholder'],
    ['https://{regNumber}.example.test/card', 'url.placeholder_in_authority'],
    ['http://example.test/card/{regNumber}', 'url.https_required'],
    ['https://user:pass@example.test/{regNumber}', 'url.invalid'],
]);

test('некодируемый JSON возвращает диагностическую ошибку вместо исключения', function (): void {
    $rules = urlSafetyListingRules('https://example.test/{regNumber}');
    $rules['transport']['page_param'] = "\xff";
    $result = app(ParsingRuleValidator::class)->validate(StageCode::Listing, $rules);
    expect($result->valid)->toBeFalse()->and(array_column($result->issues, 'code'))->toContain('json.encode_failed');
});
