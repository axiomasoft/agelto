<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentRead;
use Tests\Support\ProcessCore\AgentHubFixtures;

test('доказательство чтения относится к исходному вложению последней попытки', function (mixed $usage, ?string $reason): void {
    expect(AgentHubDocumentRead::rejection(AgentHubFixtures::FILE, $usage))->toBe($reason);
})->with([
    'нет usage' => [null, 'missing_tool_calls_count'],
    'нет счётчика при доказанном чтении (inotify)' => [['read_attachment_ids' => [AgentHubFixtures::FILE]], null],
    'tool_calls_count=null при доказанном чтении исходника' => [['tool_calls_count' => null, 'read_attachment_ids' => [AgentHubFixtures::FILE]], null],
    'tool_calls_count=null при чтении только reference' => [['tool_calls_count' => null, 'read_attachment_ids' => [AgentHubFixtures::JOB]], 'document_not_read'],
    'tool_calls_count=null при пустом списке чтений' => [['tool_calls_count' => null, 'read_attachment_ids' => []], 'document_not_read'],
    'неизвестное число вызовов и нет read_attachment_ids' => [['tool_calls_count' => null], 'missing_tool_calls_count'],
    'нет счётчика и read_attachment_ids=null' => [['read_attachment_ids' => null], 'missing_tool_calls_count'],
    'ноль вызовов' => [['tool_calls_count' => 0, 'read_attachment_ids' => [AgentHubFixtures::FILE]], 'zero_tool_calls'],
    'отрицательное число' => [['tool_calls_count' => -1], 'invalid_tool_calls_count'],
    'строка вместо числа' => [['tool_calls_count' => '1'], 'invalid_tool_calls_count'],
    'нет списка чтений' => [['tool_calls_count' => 1], 'missing_read_attachment_ids'],
    'нет телеметрии чтения' => [['tool_calls_count' => 1, 'read_attachment_ids' => null], 'missing_read_attachment_ids'],
    'вложений не читали' => [['tool_calls_count' => 1, 'read_attachment_ids' => []], 'document_not_read'],
    'прочитан только reference' => [['tool_calls_count' => 1, 'read_attachment_ids' => [AgentHubFixtures::JOB]], 'document_not_read'],
    'неверный список' => [['tool_calls_count' => 1, 'read_attachment_ids' => AgentHubFixtures::FILE], 'invalid_read_attachment_ids'],
    'дубликаты ID' => [['tool_calls_count' => 2, 'read_attachment_ids' => [AgentHubFixtures::FILE, AgentHubFixtures::FILE]], 'invalid_read_attachment_ids'],
    'есть неверный ID' => [['tool_calls_count' => 2, 'read_attachment_ids' => [AgentHubFixtures::FILE, 'unknown']], 'invalid_read_attachment_ids'],
    'прочитаны оба вложения' => [['tool_calls_count' => 2, 'read_attachment_ids' => [AgentHubFixtures::JOB, AgentHubFixtures::FILE]], null],
    'маленький документ' => [['input_tokens' => 8385, 'tool_calls_count' => 1, 'read_attachment_ids' => [AgentHubFixtures::FILE]], null],
]);

test('без сохранённого идентификатора исходника ответ не подтверждён', function (): void {
    expect(AgentHubDocumentRead::rejection(null, ['tool_calls_count' => 1, 'read_attachment_ids' => [AgentHubFixtures::FILE]]))->toBe('missing_document_id');
});

test('чтение подтверждённого reference_bundle (agelto_reference.txt) засчитывается вместо сырого документа, кроме zero_tool_calls и чужих UUID', function (mixed $usage, ?string $referenceFileId, ?string $expected): void {
    expect(AgentHubDocumentRead::rejection(AgentHubFixtures::FILE, $usage, $referenceFileId))->toBe($expected);
})->with([
    'подтверждённый reference прочитан при tool_calls_count > 0' => [
        ['tool_calls_count' => 3, 'read_attachment_ids' => [AgentHubFixtures::JOB]],
        AgentHubFixtures::JOB,
        null,
    ],
    'подтверждённый reference прочитан (верхний регистр UUID)' => [
        ['tool_calls_count' => 2, 'read_attachment_ids' => [strtoupper(AgentHubFixtures::JOB)]],
        AgentHubFixtures::JOB,
        null,
    ],
    'подтверждённый reference прочитан при tool_calls_count=null (inotify)' => [
        ['tool_calls_count' => null, 'read_attachment_ids' => [AgentHubFixtures::JOB]],
        AgentHubFixtures::JOB,
        null,
    ],
    'подтверждённый reference при нуле вызовов отклоняется как zero_tool_calls' => [
        ['tool_calls_count' => 0, 'read_attachment_ids' => [AgentHubFixtures::JOB]],
        AgentHubFixtures::JOB,
        'zero_tool_calls',
    ],
    'подтверждённый reference не прочитан (пустой список чтений)' => [
        ['tool_calls_count' => 2, 'read_attachment_ids' => []],
        AgentHubFixtures::JOB,
        'document_not_read',
    ],
    'прочитан неподтверждённый UUID при заданном referenceFileId' => [
        ['tool_calls_count' => 2, 'read_attachment_ids' => ['bbbbbbbb-cccc-4ddd-8eee-ffffffffffff']],
        AgentHubFixtures::JOB,
        'document_not_read',
    ],
    'невалидный referenceFileId не засчитывается' => [
        ['tool_calls_count' => 2, 'read_attachment_ids' => [AgentHubFixtures::JOB]],
        'not-a-uuid',
        'document_not_read',
    ],
]);

test('rejectionFromReceipt использует usage последней завершённой попытки при неполном верхнеуровневом usage', function (array $remote, ?string $expected): void {
    expect(AgentHubDocumentRead::rejectionFromReceipt(AgentHubFixtures::FILE, $remote))->toBe($expected);
})->with([
    'верхнеуровневый read_attachment_ids=null дополняется из последней SUCCEEDED попытки' => [[
        'usage' => ['input_tokens' => 100, 'tool_calls_count' => 3, 'read_attachment_ids' => null],
        'attempts' => [
            ['status' => 'FAILED', 'usage' => ['tool_calls_count' => 0, 'read_attachment_ids' => []]],
            ['status' => 'SUCCEEDED', 'usage' => ['tool_calls_count' => 3, 'read_attachment_ids' => [AgentHubFixtures::FILE]]],
        ],
    ], null],
    'отсутствующий верхнеуровневый usage дополняется из последней SUCCEEDED попытки' => [[
        'usage' => null,
        'attempts' => [
            ['status' => 'VALIDATION_FAILED', 'usage' => ['tool_calls_count' => 1, 'read_attachment_ids' => null]],
            ['status' => 'SUCCEEDED', 'usage' => ['tool_calls_count' => 2, 'read_attachment_ids' => [AgentHubFixtures::FILE]]],
        ],
    ], null],
    'не заимствует чтение из FAILED попытки если последняя SUCCEEDED попытка не читала документ' => [[
        'usage' => ['input_tokens' => 100, 'tool_calls_count' => 2, 'read_attachment_ids' => null],
        'attempts' => [
            ['status' => 'FAILED', 'usage' => ['tool_calls_count' => 2, 'read_attachment_ids' => [AgentHubFixtures::FILE]]],
            ['status' => 'SUCCEEDED', 'usage' => ['tool_calls_count' => 1, 'read_attachment_ids' => []]],
        ],
    ], 'document_not_read'],
    'сохраняет zero_tool_calls если последняя попытка имеет нулевое число вызовов' => [[
        'usage' => ['input_tokens' => 100],
        'attempts' => [
            ['status' => 'SUCCEEDED', 'usage' => ['tool_calls_count' => 0, 'read_attachment_ids' => [AgentHubFixtures::FILE]]],
        ],
    ], 'zero_tool_calls'],
]);
