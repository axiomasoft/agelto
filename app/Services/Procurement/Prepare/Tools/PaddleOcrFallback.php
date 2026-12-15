<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;

/** Карта страниц относится только к подмножеству, выбранному из текущей партии. */
final readonly class PaddleOcrFallback
{
    private const string ROOT = '/usr/local/lib/agelto-paddle';

    private const int EX_UNAVAILABLE = 69;

    private const int EX_CONFIG = 78;

    public function __construct(
        private BoundedToolProcess $process,
        private PreparePolicy $policy,
        private string $python = self::ROOT.'/bin/python',
        private string $script = self::ROOT.'/recognize.py',
    ) {}

    /** @param non-empty-list<int> $pages
     * @return array<int,string> */
    public function recognize(string $pdf, array $pages, string $directory, ExecutionContext $execution, float $deadline): array
    {
        $bundle = $this->policy->paddleBundle ?? throw new \LogicException('PaddleOCR disabled');
        if (! is_file($this->script) || ! is_readable($this->script)) {
            throw new ToolUnavailable('paddle_script_unavailable');
        }
        try {
            $output = $this->process->run(
                [$this->python, '-I', '-B', $this->script, $pdf, $bundle],
                $directory, $execution, $deadline, $this->policy->tmpBytes,
                memoryBytes: 8_589_934_592,
                maxOutputBytes: PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy),
            );
        } catch (ToolFailed $failure) {
            // Сбой установки одинаков для всех страниц. Дробление партии его не исправит.
            if ($failure->reason !== null) {
                throw $failure;
            }
            throw match ($failure->exitCode) {
                self::EX_CONFIG => new PreparationRecipeMismatch('paddle_bundle_mismatch', previous: $failure),
                self::EX_UNAVAILABLE => new ToolUnavailable('paddle_dependency_unavailable', previous: $failure),
                default => $failure,
            };
        }

        return self::map($output, $bundle, $pages);
    }

    /** @param non-empty-list<int> $pages
     * @return array<int,string> */
    public static function map(string $output, string $bundle, array $pages): array
    {
        $reply = json_decode($output, true, 8);
        if (! is_array($reply) || ! is_string($reply['bundle'] ?? null)) {
            throw new ToolFailed('paddle_response_mismatch');
        }
        if ($reply['bundle'] !== $bundle) {
            throw new PreparationRecipeMismatch('paddle_bundle_mismatch');
        }
        $replyPages = $reply['pages'] ?? null;
        if (! is_array($replyPages) || ! array_is_list($replyPages) || count($replyPages) !== count($pages)) {
            throw new ToolFailed('paddle_response_mismatch');
        }
        $texts = [];
        foreach ($pages as $index => $page) {
            if (! array_key_exists($index, $replyPages)) {
                throw new ToolFailed('paddle_response_mismatch');
            }
            $item = $replyPages[$index];
            if (! is_array($item) || ($item['page'] ?? null) !== $index + 1 || ! is_string($item['text'] ?? null)
                || str_contains($item['text'], "\0") || preg_match('/^\s*\[page:\d+\]/mi', $item['text'])) {
                throw new ToolFailed('paddle_page_mismatch');
            }
            $texts[$page] = $item['text'];
        }

        return $texts;
    }
}
