<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentRead;
use Tests\Support\ProcessCore\AgentHubFixtures;

test('доказательство чтения относится к исходному вложению последней попытки', function (mixed $usage, ?string $reason): void {
    expect(AgentHubDocumentRead::rejection(AgentHubFixtures::FILE, $usage))->toBe($reason);
})->with([
    'нет usage' => [null, 'missing_tool_calls_count'],
    'нет счётчика' => [['read_attachment_ids' => [AgentHubFixtures::FILE]], 'missing_tool_calls_count'],
    'неизвестное число вызовов' => [['tool_calls_count' => null], 'missing_tool_calls_count'],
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
