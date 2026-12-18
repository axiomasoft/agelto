<?php

declare(strict_types=1);

use App\Services\Procurement\Discovery\Taxonomy\Novelty;
use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use App\Services\Procurement\Discovery\Taxonomy\Term;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\DiscoveryValidator;
use App\Services\Procurement\Discovery\Validation\Outcome;

/** @return array{schema:string,outcome:string,excluded_code:null,summary:string,terms:list<array{kind:string,code:?string,label:string,reason:string,confidence:float,evidence:array{fragment:string,quote:string}}>,nodes:array{},edges:array{}} */
function discoveryResponse(string $label = 'Ведомость материалов'): array
{
    $term = ['kind' => 'type', 'code' => null, 'label' => $label, 'reason' => $label, 'confidence' => 0.9,
        'evidence' => ['fragment' => 'f1', 'quote' => 'Поставить цемент']];

    return ['schema' => 'document-discovery/1', 'outcome' => 'found', 'excluded_code' => null, 'summary' => 'Поставить цемент',
        'terms' => [$term], 'nodes' => [], 'edges' => []];
}

/** @return array{schema:string,outcome:string,excluded_code:string,summary:string,terms:array{},nodes:array{},edges:array{},evidence:array{fragment:string,quote:string}} */
function discoveryExclusion(): array
{
    return ['schema' => 'document-discovery/1', 'outcome' => 'excluded', 'excluded_code' => 'protocol', 'summary' => '',
        'terms' => [], 'nodes' => [], 'edges' => [], 'evidence' => ['fragment' => 'f1', 'quote' => 'Протокол приёмки']];
}

function discoveryPolicy(): Taxonomy
{
    return new Taxonomy([
        new Term('1', 'type', 'protocol', 'Протокол', 'Решение комиссии', ['Акт приёмки'], true),
        new Term('2', 'tag', 'stamp', 'Печать', 'Факсимиле', [], true),
        new Term('3', 'type', 'draft', 'Проект договора', 'Шаблон договора', [], true),
        new Term('4', 'type', 'candidate', 'Справка', 'Справка о закупке'),
    ]);
}

test('сервер передаёт релевантные запреты, алиасы и кандидатов', function (): void {
    $policy = discoveryPolicy();
    $prompt = $policy->prompt('АКТ_ПРИЁМКИ.PDF', 'Протокол приёмки');
    expect(array_column($prompt['blacklist'], 'code'))->toBe(['protocol'])
        ->and(array_column($prompt['dictionary'], 'code'))->toBe(['candidate'])
        ->and($policy->prompt('Смета.xlsx')['blacklist'])->toBe([]);
    $result = (new DiscoveryValidator)->validate(Text::json(discoveryExclusion()), ['f1' => 'Протокол   приёмки'], $prompt, $policy);
    expect($result->outcome)->toBe(Outcome::Excluded)->and($result->mentions)->toBeEmpty();
});

test('excluded требует выданный запрещённый тип и дословную цитату', function (string $case): void {
    $body = discoveryExclusion();
    if ($case === 'missing') {
        unset($body['evidence']);
    } elseif (in_array($case, ['draft', 'stamp', 'candidate'], true)) {
        $body['excluded_code'] = $case;
    } elseif ($case === 'fragment') {
        $body['evidence']['fragment'] = 'other';
    } else {
        $body['evidence']['quote'] = $case === 'null' ? null : $case;
    }
    $policy = discoveryPolicy();
    expect(fn () => (new DiscoveryValidator)->validate(Text::json($body), ['f1' => 'Протокол приёмки'], $policy->prompt('Протокол печать'), $policy))
        ->toThrow(DomainException::class);
})->with(['missing', 'null', '   ', 'другая цитата', 'fragment', 'stamp', 'draft', 'candidate']);

test('строгая схема и семантика графа отбрасывают повреждённый ответ', function (string $case): void {
    $data = discoveryResponse();
    $node = ['id' => 'a', 'kind' => 'table', 'role' => 'context', 'quantity' => null, 'unit' => null, 'label' => 'Таблица', 'confidence' => 1, 'evidence' => $data['terms'][0]['evidence']];
    $data['nodes'] = [$node, array_replace($node, ['id' => 'b'])];
    $edge = ['from' => 'a', 'to' => 'b', 'relation' => 'contains', 'evidence' => $node['evidence']];
    $data['edges'] = [$edge];
    $validator = new DiscoveryValidator;
    $policy = new Taxonomy;
    $validate = fn (string $json) => $validator->validate($json, ['f1' => 'Поставить цемент'], $policy->prompt(''), $policy);
    expect($validate(Text::json($data))->clean['nodes'])->toContain(['id' => 'root', 'kind' => 'document']);
    match ($case) {
        'loop' => $data['edges'][] = array_replace($edge, ['from' => 'b', 'to' => 'a']),
        'missing' => $data['edges'][0]['to'] = 'c',
        'duplicate' => $data['nodes'][] = $node,
        'root' => $data['nodes'][0]['id'] = 'root',
        'extra' => $data['command'] = 'execute',
        'evidence' => $data['evidence'] = $edge['evidence'],
        'tag' => $data['terms'][0]['kind'] = 'tag',
        'confidence' => $data['terms'][0]['confidence'] = 2,
        'code' => $data['terms'][0]['code'] = 'invented',
        'version' => $data['schema'] = 'document-discovery/2',
        'relation' => $data['edges'][0]['relation'] = 'depicts',
        default => throw new LogicException('unknown case'),
    };
    expect(fn () => $validate(Text::json($data)))->toThrow(DomainException::class);
})->with(['loop', 'missing', 'duplicate', 'root', 'extra', 'evidence', 'tag', 'confidence', 'code', 'version', 'relation']);

test('повторные ключи, превышение лимита и обрыв JSON отклоняются', function (): void {
    $validator = new DiscoveryValidator;
    $policy = new Taxonomy;
    $validate = fn (string $json) => $validator->validate($json, [], $policy->prompt(''), $policy);
    expect(fn () => $validate('{"quote":"1","quo\u0074e":"2"}'))->toThrow(DomainException::class, 'duplicate_key')
        ->and(fn () => $validate(str_repeat('x', 65537)))->toThrow(DomainException::class, 'response_too_large')
        ->and(fn () => $validate('{"schema":'))->toThrow(JsonException::class);
});

test('синонимы в одном ответе и близкие определения не создают второй тип', function (): void {
    $policy = new Taxonomy;
    $data = discoveryResponse();
    $data['terms'][] = discoveryResponse('Ведомость потребности в материалах')['terms'][0];
    $data['terms'][] = array_replace($data['terms'][0], ['label' => 'Перечень сырья']);
    $result = (new DiscoveryValidator)->validate(Text::json($data), ['f1' => 'Поставить цемент'], $policy->prompt(''), $policy);
    expect(array_map(fn ($m) => $m['resolution']->novelty, $result->mentions))->toBe([Novelty::New, Novelty::ProbableAlias, Novelty::ProbableAlias])
        ->and($result->mentions[1]['resolution']->term->id)->toBe($result->mentions[0]['resolution']->term->id);
});

test('полный blacklist защищён от переименования вне отправленного списка', function (): void {
    $policy = new Taxonomy([new Term('1', 'type', 'materials', 'Ведомость материалов', 'Перечень сырья', [], true)]);
    $data = discoveryResponse('Ведомость потребности в материалах');
    expect(fn () => (new DiscoveryValidator)->validate(Text::json($data), ['f1' => 'Поставить цемент'], $policy->prompt(''), $policy))
        ->toThrow(DomainException::class, 'blacklisted_term');
});

test('маскирование происходит после проверки цитаты и до сохранения', function (): void {
    $data = discoveryResponse();
    $data['summary'] = $quote = 'Иванов Иван Иванович +7 (999) 123-45-67 test@example.org';
    $data['terms'][0]['evidence']['quote'] = $quote;
    $policy = new Taxonomy;
    $result = (new DiscoveryValidator)->validate(Text::json($data), ['f1' => $quote], $policy->prompt(''), $policy);
    expect(Text::json($result))->not->toContain('Иванов', '999', 'test@example.org')->toContain('[ПДн]');
});

test('большой blacklist ограничивается по размеру совпавшего подмножества', function (): void {
    $ignored = [];
    for ($i = 1; $i <= 200; $i++) {
        $ignored[] = new Term((string) $i, 'type', 'ignored_'.$i, 'Исключение '.$i, str_repeat('Я', 100), [], true);
    }
    $policy = new Taxonomy($ignored);
    expect($policy->prompt('Смета')['blacklist'])->toBe([])
        ->and($policy->prompt('Исключение 7')['blacklist'])->toHaveCount(1)
        ->and(fn () => $policy->prompt('', ...array_column($ignored, 'label')))->toThrow(DomainException::class, 'policy_too_large');
});

test('текущие и недавние кандидаты передаются, прежние участвуют в проверке даже без подсказки', function (): void {
    $policy = new Taxonomy([new Term('1', 'type', 'old', 'Ведомость материалов', 'Сырьё', [], false, false),
        new Term('2', 'type', 'recent', 'Технический план', 'Схема объекта')]);
    expect(array_column($policy->prompt('')['dictionary'], 'code'))->toBe(['recent'])
        ->and($policy->resolve('type', null, 'Ведомость потребности в материалах', 'Расход')->novelty)->toBe(Novelty::ProbableAlias)
        ->and($policy->resolve('type', null, '  ВЕДОМОСТЬ   материалов ', 'Перечень')->novelty)->toBe(Novelty::Known)
        ->and($policy->resolve('type', null, 'Комплект чертежей', 'Размеры помещений')->novelty)->toBe(Novelty::New);
});

test('запрещённый тег не скрывает допустимый тип', function (): void {
    $data = discoveryResponse();
    $data['terms'][] = array_replace($data['terms'][0], ['kind' => 'tag', 'label' => 'Печать']);
    $policy = discoveryPolicy();
    $result = (new DiscoveryValidator)->validate(Text::json($data), ['f1' => 'Поставить цемент'], $policy->prompt(''), $policy);
    expect($result->mentions)->toHaveCount(1)->and($result->clean['terms'])->toHaveCount(1);
});

test('реквизиты и подписи маскируются', function (string $sensitive): void {
    expect(Text::mask($sensitive))->toBe('[ПДн]');
})->with(['СИДОРОВА МАРИЯ ПЕТРОВНА', 'Иван Иванович Иванов', 'Петров А. А.', '123-456-789 01', 'Подпись: И. Иванов']);
