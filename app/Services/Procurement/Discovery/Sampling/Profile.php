<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Sampling;

use App\Services\Procurement\Discovery\Text;

final readonly class Profile
{
    public const string VERSION = 'structure/1';

    /** @param list<string> $tokens */
    public function __construct(
        public string $signature, public string $structure, public array $tokens,
        public bool $demand, public bool $weak,
    ) {}

    public static function template(string $value): string
    {
        $value = preg_replace([
            '/\b[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\b/u',
            '/\b\d{1,4}[.\/-]\d{1,2}[.\/-]\d{2,4}\b/u',
            '/(?:№|no|редакция|версия|rev|v)?\s*\b\d+\b/u',
        ], ' ', Text::normalize($value));

        return Text::words($value ?? '');
    }

    public static function build(Candidate $candidate, ?string $preview): self
    {
        $text = Text::normalize(Text::mask($preview ?? ''));
        $headers = [];
        $columns = 0;
        foreach (array_slice(explode("\n", $preview ?? ''), 0, 24) as $line) {
            $count = substr_count($line, "\t") + substr_count($line, '|') + substr_count($line, ';');
            $columns = max($columns, $count);
            if (count($headers) < 3 || ($count > 0 && count($headers) < 5)) {
                $header = self::template(Text::mask(mb_substr($line, 0, 120)));
                if ($header !== '') {
                    $headers[] = $header;
                }
            }
        }
        preg_match_all('/\b(?:кг|шт|т|м[23]?|л|комплект|упак|ед\s*изм)\b/u', $text, $matches);
        $units = array_unique($matches[0]);
        sort($units);
        $demand = preg_match('/количеств|потребност|материал|артикул|товар|ед\.?\s*изм/u', $text) === 1;
        $visual = preg_match('/(?:изображение|скриншот|\[image\])/u', $text) === 1;
        $structure = Text::hash([$candidate->format(), min(6, $columns), $units, $demand, $visual]);
        $tokens = array_values(array_unique(array_filter(explode(' ', implode(' ', $headers)))));
        // Persist comparable keys only. Unrecognized names must not leak into selection or the GIN index.
        $tokens = array_map(static fn (string $word): string => hash('sha256', $word), $tokens);
        $signature = Text::hash([$structure, $tokens === [] ? $candidate->family() : $headers]);
        $name = self::template(pathinfo($candidate->filename, PATHINFO_FILENAME));
        $weak = $name === '' || str_contains($name, 'внешней системы') || str_contains($candidate->filename, '�');

        return new self($signature, $structure, $tokens, $demand, $weak);
    }

    public function similar(self $other): bool
    {
        if ($this->signature === $other->signature) {
            return true;
        }

        return $this->structure === $other->structure && $this->tokens !== []
            && count(array_intersect($this->tokens, $other->tokens)) / count(array_unique([...$this->tokens, ...$other->tokens])) >= 0.85;
    }
}
