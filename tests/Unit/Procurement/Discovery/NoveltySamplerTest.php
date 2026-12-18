<?php

declare(strict_types=1);

use App\Services\Procurement\Discovery\Execution\RunRequest;
use App\Services\Procurement\Discovery\Sampling\Candidate;
use App\Services\Procurement\Discovery\Sampling\Catalog;
use App\Services\Procurement\Discovery\Sampling\NoveltySampler;
use App\Services\Procurement\Discovery\Sampling\Profile;
use App\Services\Procurement\Discovery\Text;

function discoveryCandidate(int $id, ?string $hash = null, int $size = 100, bool $complete = true, bool $blocked = false, bool $known = false, string $name = 'Проект контракта'): Candidate
{
    return new Candidate($id, $id, [$id], 1, $hash ?? hash('sha256', (string) $id), $size, "$name № $id.docx", 'docx', 'word', $id, $complete, 'unknown', $blocked, $known);
}

test('границы выборки покрывают весь год UTC без пересечений', function (): void {
    $windows = Catalog::windows(2026, 42);
    expect($windows)->toHaveCount(200)->toBe(Catalog::windows(2026, 42))->and($windows === Catalog::windows(2026, 43))->toBeFalse();
    $cursor = strtotime('2026-01-01 UTC');
    foreach ($windows as $window) {
        expect($window['lo'])->toBe($cursor);
        $cursor = $window['hi'];
    }
    expect($cursor)->toBe(strtotime('2027-01-01 UTC'));
});

test('тысячи договоров дают один кластер, чтение не выходит за пределы', function (): void {
    $pool = (static function () {
        for ($i = 1; $i <= 2000; $i++) {
            yield discoveryCandidate($i);
        }
        throw new LogicException('read limit');
    })();
    $calls = 0;
    $selection = (new NoveltySampler)->select($pool, 42, 20, function (Candidate $version) use (&$calls) {
        $calls++;

        return 'Проект контракта № '.$version->version.' от 15.03.2025';
    }, fn () => []);
    expect($selection['read'])->toBe(2000)->and($calls)->toBe(100)->and($selection['picks'])->toHaveCount(1);
});

test('разные шапки и единицы отделены даже при одном имени', function (): void {
    $pool = [discoveryCandidate(1), discoveryCandidate(2), discoveryCandidate(3)];
    $preview = fn (Candidate $candidate) => $candidate->version !== 1 ? 'Проект контракта' : 'Материал | Количество | Ед. изм. | кг';
    $sample = fn (Candidate ...$pool) => (new NoveltySampler)->select($pool, 42, 10, $preview, fn () => []);
    $picks = $sample(...$pool)['picks'];
    expect($picks)->toHaveCount(2)->and($picks[0]['profile']->demand)->toBeTrue()
        ->and(Text::json($picks))->toBe(Text::json($sample(...array_reverse($pool))['picks']));
    expect(Profile::build($pool[0], 'Материал | шт')->similar(Profile::build($pool[0], 'Материал | кг')))->toBeFalse();
});

test('подтверждённое исключение, история, хеш и размер проверяются до превью', function (): void {
    $hash = str_repeat('a', 64);
    $conflict = str_repeat('b', 64);
    $pool = [discoveryCandidate(1, $hash, blocked: true), discoveryCandidate(2, $hash, complete: false), discoveryCandidate(3, $hash),
        discoveryCandidate(4, known: true), discoveryCandidate(5, $conflict), discoveryCandidate(6, $conflict, 101)];
    $result = (new NoveltySampler)->select($pool, 4, 10, fn () => null, fn () => []);
    expect(array_column($result['picks'], 'version'))->toBe([3])->and($result['previews'])->toBe(1)
        ->and($result['skipped'])->toBe(['verified_exclusion' => 1, 'duplicate' => 2, 'known_hash' => 1, 'hash_size_conflict' => 1]);
});

test('известный кластер доступен для одного контроля и исключён из цели documents', function (): void {
    $item = discoveryCandidate(1);
    $sample = fn (bool $documents, bool $controlled) => (new NoveltySampler)->select([$item], 42, 10, fn () => 'Договор',
        fn ($profiles) => [['profile' => $profiles[0], 'family' => $item->family(), 'controlled' => $controlled]], $documents)['picks'];
    expect($sample(false, false)[0]['reason'])->toBe('control')
        ->and($sample(true, false))->toBe([])->and($sample(false, true))->toBe([]);
});

test('превышение квоты и неверная цель запрещены', function (): void {
    $id = '28d33f8b-b728-4de0-a30a-5e329845688c';
    expect(fn () => new RunRequest($id, 2026, 42, 21))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RunRequest($id, 2026, 42, 20, 'more', 'tags', 1))->toThrow(InvalidArgumentException::class);
});
