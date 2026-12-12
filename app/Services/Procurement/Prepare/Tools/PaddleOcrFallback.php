<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;

/** Карта страниц относится только к подмножеству, выбранному из текущей партии. */
final readonly class PaddleOcrFallback
{
    private const string ROOT = '/usr/local/lib/agelto-paddle';

    public function __construct(private BoundedToolProcess $process, private PreparePolicy $policy) {}

    /** @param non-empty-list<int> $pages
     * @return array<int,string> */
    public function recognize(string $pdf, array $pages, string $directory, ExecutionContext $execution, float $deadline): array
    {
        $bundle = $this->policy->paddleBundle ?? throw new \LogicException('PaddleOCR disabled');
        $output = $this->process->run(
            [self::ROOT.'/bin/python', '-I', '-B', self::ROOT.'/recognize.py', $pdf, $bundle],
            $directory, $execution, $deadline, $this->policy->tmpBytes,
            memoryBytes: 8589934592,
            maxOutputBytes: PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy),
        );

        return self::map($output, $bundle, $pages);
    }

    /** @param non-empty-list<int> $pages
     * @return array<int,string> */
    public static function map(string $output, string $bundle, array $pages): array
    {
        $reply = json_decode($output, true, 8);
        if (! is_array($reply) || ($reply['bundle'] ?? null) !== $bundle || ! is_array($reply['pages'] ?? null)
            || ! array_is_list($reply['pages']) || count($reply['pages']) !== count($pages)) {
            throw new ToolFailed('paddle_response_mismatch');
        }
        $texts = [];
        foreach ($pages as $index => $page) {
            $item = $reply['pages'][$index];
            if (! is_array($item) || ($item['page'] ?? null) !== $index + 1 || ! is_string($item['text'] ?? null)
                || str_contains($item['text'], "\0") || preg_match('/^\s*\[page:\d+\]/mi', $item['text'])) {
                throw new ToolFailed('paddle_page_mismatch');
            }
            $texts[$page] = $item['text'];
        }

        return $texts;
    }
}
