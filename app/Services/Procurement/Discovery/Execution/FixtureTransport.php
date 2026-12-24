<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\Outcome;

// No network. Reconstruct the same fixture receipt by key even after a worker crash.
class FixtureTransport implements Capture, Transport
{
    public function target(): string
    {
        return 'fixture/1';
    }

    /** @param array{dictionary:list<array<string,mixed>>,blacklist:list<array<string,mixed>>} $policy */
    public function receipt(string $key, string $text, array $policy): Receipt
    {
        return $this->fixture($key, $text, $policy);
    }

    public function fetch(Work $work): Receipt
    {
        return $this->fixture($work->key, $work->text, $work->policy);
    }

    /** @param array{dictionary:list<array<string,mixed>>,blacklist:list<array<string,mixed>>} $policy */
    private function fixture(string $key, string $text, array $policy): Receipt
    {
        $body = ['schema' => 'document-discovery/1', 'outcome' => Outcome::Insufficient->value, 'excluded_code' => null, 'summary' => '', 'terms' => [], 'nodes' => [], 'edges' => []];
        // Only explicit synthetic markers can produce findings. Ordinary files never receive invented classifications.
        if (preg_match('/^\[discovery-fixture\] ([^\r\n]{1,120})/u', $text, $match) === 1) {
            $label = $match[1];
            $evidence = ['fragment' => 'f1', 'quote' => $label];
            foreach ($policy['blacklist'] as $entry) {
                if ($entry['kind'] === 'type' && $entry['label'] === $label) {
                    $body['outcome'] = Outcome::Excluded->value;
                    $body['excluded_code'] = $entry['code'];
                    $body['evidence'] = $evidence;

                    return new Receipt($key, Text::json($body));
                }
            }
            $body['outcome'] = Outcome::Found->value;
            $body['summary'] = $label;
            $body['terms'][] = ['kind' => 'type', 'code' => null, 'label' => $label, 'confidence' => 1, 'reason' => $label, 'evidence' => $evidence];
        }

        return new Receipt($key, Text::json($body));
    }
}
