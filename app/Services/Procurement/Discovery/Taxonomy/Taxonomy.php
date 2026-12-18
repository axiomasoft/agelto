<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Taxonomy;

use App\Services\Procurement\Discovery\Text;
use App\Support\Database\SqlRow;
use DomainException;
use Illuminate\Support\Str;

final class Taxonomy
{
    private const float ALIAS_THRESHOLD = 0.60;

    /** @param list<Term> $terms */
    public function __construct(private array $terms = []) {}

    public static function load(string $runId): self
    {
        $terms = [];
        foreach (SqlRow::all(<<<'SQL'
            SELECT t.*, (t.status='approved_for_pipeline' OR j.run_id=? OR
                t.last_seen_at >= now() - interval '30 days') AS include_in_prompt,
                coalesce((SELECT json_agg(n.original_name ORDER BY n.normalized_name) FROM discovery.names n
                    WHERE n.term_id=t.id AND NOT n.is_primary),'[]') AS aliases
            FROM discovery.terms t JOIN discovery.analyses a ON a.id=t.first_analysis_id
            JOIN discovery.jobs j ON j.id=a.job_id WHERE t.merged_into_id IS NULL ORDER BY t.id
            SQL, [$runId]) as $row) {
            /** @var list<string> $aliases */
            $aliases = json_decode($row->string('aliases'), true, flags: JSON_THROW_ON_ERROR);
            $terms[] = new Term($row->string('id'), $row->string('kind'), $row->string('code'), $row->string('label'),
                $row->string('definition'), $aliases, $row->string('status') === 'ignored_forever', $row->bool('include_in_prompt'));
        }

        return new self($terms);
    }

    /** @return array{dictionary:list<array<string,mixed>>,blacklist:list<array<string,mixed>>} */
    public function prompt(string $filename, string ...$fragments): array
    {
        $haystack = ' '.Text::words(implode("\n", [$filename, ...$fragments])).' ';
        $dictionary = $blacklist = [];
        foreach ($this->terms as $term) {
            if (! $term->ignored) {
                if ($term->includeInPrompt) {
                    $dictionary[] = $term->prompt();
                }

                continue;
            }
            foreach ([$term->label, ...$term->aliases] as $alias) {
                $name = Text::words($alias);
                if ($name !== '' && str_contains($haystack, ' '.$name.' ')) {
                    $blacklist[] = $term->prompt();
                    break;
                }
            }
        }
        if (strlen(Text::json($blacklist)) > 16384) {
            throw new DomainException('policy_too_large');
        }

        return compact('dictionary', 'blacklist');
    }

    public function forbiddenType(?string $code): bool
    {
        foreach ($this->terms as $term) {
            if ($term->kind === 'type' && $term->ignored && $term->code === $code) {
                return true;
            }
        }

        return false;
    }

    public function resolve(string $kind, ?string $code, string $label, string $definition): Resolution
    {
        $name = Text::normalize($label);
        if ($name === '' || mb_strlen($name) > 200 || str_contains($name, '[пдн]')) {
            throw new DomainException('invalid_name');
        }
        $exact = $near = null;
        $best = 0.0;
        foreach ($this->terms as $term) {
            if ($term->kind !== $kind) {
                continue;
            }
            $match = $code === $term->code;
            $score = self::similarity($definition, $term->definition);
            foreach ([$term->label, ...$term->aliases] as $alias) {
                $match = $match || $name === Text::normalize($alias);
                $score = max($score, self::similarity($name, $alias));
            }
            if ($term->ignored && ($match || $score >= self::ALIAS_THRESHOLD)) {
                throw new DomainException('blacklisted_term');
            }
            if ($match) {
                if (($exact !== null && $exact !== $term) || ($code !== null && $code !== $term->code)) {
                    throw new DomainException('term_conflict');
                }
                $exact = $term;
            }
            if ($score >= self::ALIAS_THRESHOLD && $score > $best) {
                $near = $term;
                $best = $score;
            }
        }
        if ($exact !== null) {
            return new Resolution($exact, Novelty::Known);
        }
        if ($code !== null) {
            throw new DomainException('unknown_code');
        }
        if ($near !== null) {
            return new Resolution($near, Novelty::ProbableAlias);
        }
        $term = new Term((string) Str::uuid(), $kind, 'candidate_'.substr(Text::hash([$kind, $name]), 0, 32), $label, $definition);
        $this->terms[] = $term;

        return new Resolution($term, Novelty::New);
    }

    // Sørensen–Dice on Unicode character trigrams. A match flags review, never a permanent merge.
    private static function similarity(string $left, string $right): float
    {
        $a = self::trigrams($left);
        $b = self::trigrams($right);

        return 2 * count(array_intersect_key($a, $b)) / max(1, count($a) + count($b));
    }

    /** @return array<string|int,true> */
    private static function trigrams(string $value): array
    {
        $chars = mb_str_split(' '.Text::words($value).' ');
        $set = [];
        for ($i = 2; $i < count($chars); $i++) {
            $set[$chars[$i - 2].$chars[$i - 1].$chars[$i]] = true;
        }

        return $set;
    }
}
