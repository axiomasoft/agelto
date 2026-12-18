<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Sampling;

use App\Services\Procurement\Discovery\Text;
use InvalidArgumentException;

/**
 * @phpstan-type Pick array{version:int,document:int,procurements:list<int>,hash:string,bytes:int,representation:?int,complete:bool,family:string,profile:Profile,reason:string,rank:int}
 * @phpstan-type History array{profile:Profile,controlled:bool,family:string}
 */
final class NoveltySampler
{
    /**
     * @param  iterable<Candidate>  $pool
     * @param  callable(Candidate):?string  $preview
     * @param  callable(list<Profile>,list<string>):list<History>  $history
     * @return array{algorithm:string,read:int,previews:int,skipped:array<string,int>,picks:list<Pick>}
     */
    public function select(iterable $pool, int $seed, int $limit, callable $preview, callable $history, bool $documents = false): array
    {
        if ($limit < 1 || $limit > 20) {
            throw new InvalidArgumentException('invalid_limit');
        }
        $read = $previews = 0;
        $skipped = $sizes = $invalid = $best = [];
        foreach ($pool as $item) {
            $read++;
            $key = $item->hash;
            if ($item->sizeMismatch || ($sizes[$key] ?? $item->bytes) !== $item->bytes) {
                $invalid[$key] = true;
            }
            $sizes[$key] = $item->bytes;
            $reason = match (true) {
                $item->blocked => 'verified_exclusion',
                $item->studied => 'known_hash',
                default => null,
            };
            if ($reason !== null) {
                $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
            } else {
                if (isset($best[$key])) {
                    $skipped['duplicate'] = ($skipped['duplicate'] ?? 0) + 1;
                }
                if (! isset($best[$key]) || $this->order($item, $seed) < $this->order($best[$key], $seed)) {
                    $best[$key] = $item;
                }
            }
            if ($read === 2000) {
                break;
            }
        }
        $groups = [];
        foreach ($best as $key => $item) {
            if (isset($invalid[$key])) {
                $skipped['hash_size_conflict'] = ($skipped['hash_size_conflict'] ?? 0) + 1;

                continue;
            }
            $groups[$item->family()][] = $item;
        }
        foreach ($groups as $family => $items) {
            usort($items, fn (Candidate $a, Candidate $b) => $this->order($a, $seed) <=> $this->order($b, $seed));
            $groups[$family] = $items;
        }
        uksort($groups, static fn (string $a, string $b) => Text::hash([$seed, $a]) <=> Text::hash([$seed, $b]));
        $profiles = [];
        // Reserve ten slots for a second look, reclaim unused places for other groups.
        $ordered = [[], []];
        foreach ($groups as $items) {
            foreach ($items as $offset => $item) {
                $ordered[$offset][] = $item;
            }
        }
        $first = array_splice($ordered[0], 0, 90);
        $seconds = array_splice($ordered[1], 0, 10);
        $examples = array_slice(array_merge($first, $seconds, ...$ordered), 0, 100);
        foreach ($examples as $item) {
            $fragment = null;
            if ($item->representation !== null) {
                $previews++;
                $fragment = $preview($item);
            }
            $profiles[] = Profile::build($item, $fragment === null ? null : mb_strcut($fragment, 0, 32768));
        }
        $past = $history($profiles, array_keys($groups));
        $families = array_column($past, 'family');
        $clusters = $choices = $counts = [];
        foreach ($examples as $i => $item) {
            $profile = $profiles[$i];
            $reason = in_array($item->family(), $families, true) ? 'variant' : 'novel';
            foreach ($past as $known) {
                if ($profile->similar($known['profile'])) {
                    if ($documents || $known['controlled']) {
                        continue 2;
                    }
                    $reason = 'control';
                    $profile = $known['profile'];
                    break;
                }
            }
            foreach ($clusters as $representative) {
                if ($profile->similar($representative)) {
                    $profile = $representative;
                    break;
                }
            }
            $key = $profile->signature;
            $clusters[$key] = $profile;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if (! isset($choices[$key]) || $this->order($item, $seed) < $this->order($choices[$key][0], $seed)) {
                $choices[$key] = [$item, $profile, $reason];
            }
        }
        $picks = $used = $diversity = [];
        for ($slot = 1; $slot <= $limit; $slot++) {
            $quota = match ($slot % 10) {
                8, 9 => 'variant',
                0 => 'control',
                default => 'novel',
            };
            $ranked = [];
            foreach ($choices as $key => [$item, $profile, $reason]) {
                $family = $profile->weak ? $key : $item->family();
                if (($used[$family] ?? 0) >= 2 || ($reason === 'control' && $quota !== 'control')) {
                    continue;
                }
                $bucket = $item->platform.':'.$item->format().':'.$item->screening;
                $ranked[$key] = [$item->representation === null, $quota !== $reason, $diversity[$bucket] ?? 0, $counts[$key], ! $profile->demand, $this->order($item, $seed)];
            }
            asort($ranked);
            $winner = array_key_first($ranked);
            if ($winner === null) {
                continue;
            }
            [$item, $profile, $reason] = $choices[$winner];
            unset($choices[$winner]);
            $bucket = $item->platform.':'.$item->format().':'.$item->screening;
            $diversity[$bucket] = ($diversity[$bucket] ?? 0) + 1;
            $family = $profile->weak ? $winner : $item->family();
            $used[$family] = ($used[$family] ?? 0) + 1;
            $picks[] = ['version' => $item->version, 'document' => $item->document, 'procurements' => $item->procurements,
                'hash' => $item->hash, 'bytes' => $item->bytes, 'representation' => $item->representation, 'complete' => $item->complete,
                'family' => $item->family(), 'profile' => $profile, 'reason' => $reason, 'rank' => count($picks) + 1];
        }

        return ['algorithm' => Profile::VERSION, ...compact('read', 'previews', 'skipped', 'picks')];
    }

    /** @return array{bool,bool,string} */
    private function order(Candidate $item, int $seed): array
    {
        return [! $item->complete, $item->representation === null, Text::hash([$seed, $item->version])];
    }
}
