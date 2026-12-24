<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use UnexpectedValueException;

/** An ordered, independently readable directory. This cannot recreate the ZIP bytes. */
final class ZipDocumentIr
{
    public const string REPRESENTATION = 'zip-inventory/1';

    private const string ADDRESS = '~^(?:member:[1-9]\d*/)*(?:member:[1-9]\d*|bytes:0-\d+)$~D';

    /**
     * @param  array{coverage:string,parts:list<array<string,mixed>>,gaps:list<array{address:string,reason:string}>}  $inventory
     */
    public static function build(array $inventory): DocumentIrEnvelope
    {
        $parts = $outline = [];
        $redactor = new PiiRedactor;
        $pii = PiiState::Clean;
        $seen = [];
        $shape = [];
        $gaps = array_map(static fn (array $gap): array => ['address' => $gap['address'], 'reason' => $gap['reason']], $inventory['gaps']);
        if ($inventory['coverage'] !== ($gaps === [] ? 'complete' : 'partial') || count($inventory['parts']) > 10000
            || ($inventory['parts'] === [] && $gaps === []) || count($gaps) > 10001) {
            throw new UnexpectedValueException('Invalid ZIP inventory.');
        }
        $missing = [];
        foreach ($gaps as $gap) {
            if (! preg_match('/^[a-z_]{1,48}$/D', $gap['reason'])
                || (! in_array($gap['address'], ['', 'document'], true) && ! preg_match(self::ADDRESS, $gap['address']))) {
                throw new UnexpectedValueException('Invalid ZIP observation.');
            }
            $missing[$gap['address']] = true;
        }
        foreach ($inventory['parts'] as $i => $member) {
            $address = $member['address'] ?? null;
            $status = $member['status'] ?? null;
            $sha = $member['sha256'] ?? null;
            if (! is_string($address) || ! preg_match(self::ADDRESS, $address)
                || isset($seen[$address]) || ! is_string($member['name'] ?? null) || ! is_string($status)
                || ! in_array($status, ['directory', 'read', 'duplicate', 'nested', 'truncated', 'crc_mismatch', 'missing', 'skipped', 'unreadable'], true)
                || array_diff(array_keys($member), ['address', 'name', 'depth', 'bytes', 'sha256', 'status', 'same_as', 'declared_size', 'available_size']) !== []
                || (in_array($status, ['read', 'duplicate', 'nested'], true) ? ! is_string($sha) || ! preg_match('/^[0-9a-f]{64}$/D', $sha) : $sha !== null)
                || ($status === 'duplicate' && (! is_string($member['same_as'] ?? null) || ($seen[$member['same_as']] ?? null) !== $sha))
                || ($status !== 'duplicate' && isset($member['same_as']))
                || (! in_array($status, ['directory', 'read', 'duplicate', 'nested'], true) && ! isset($missing[$address]))
                || ! self::validSize($member, $address, $status)) {
                throw new UnexpectedValueException('Invalid ZIP member.');
            }
            $seen[$address] = $sha ?? true;
            $clean = $redactor->redactText($member['name']);
            if ($clean->wasRedacted()) {
                $pii = PiiState::Redacted;
            }
            $member['name'] = $clean->text;
            $inventory['parts'][$i] = $member;
            $parts[] = ['kind' => 'member'] + $member;
            $outline[] = ['part_index' => $i, 'kind' => 'member', 'title' => $address, 'kind_hint' => $status];
            $shape[] = [$address, $status];
        }
        $meta = [
            'source_ext' => 'zip', 'mime' => 'application/zip', 'builder_version' => DocumentIrEnvelope::BUILDER_VERSION,
            'representation' => self::REPRESENTATION, 'prepared_sha256' => self::digest(['coverage' => $inventory['coverage'], 'parts' => $inventory['parts'], 'gaps' => $gaps]),
            'pii_state' => $pii->value, 'ocr_quality' => 'native', 'coverage' => $inventory['coverage'],
            'gaps' => array_values(array_unique(array_column($gaps, 'reason'))), 'member_gaps' => $gaps,
        ];

        return new DocumentIrEnvelope(DocumentIrEnvelope::SCHEMA, $meta, $outline, $parts,
            DocumentIrEnvelope::computeKindFlags($parts), DocumentIrEnvelope::OCR_NATIVE, $pii,
            PiiRedactor::REDACTOR_VERSION, self::digest($shape), sourceExt: 'zip');
    }

    /** @param array<string,mixed> $member */
    private static function validSize(array $member, string $address, string $status): bool
    {
        if ($status === 'truncated') {
            return str_contains($address, 'bytes:') && ! isset($member['depth']) && ! isset($member['bytes'])
                && is_int($member['available_size'] ?? null) && $member['available_size'] >= 0
                && is_int($member['declared_size'] ?? null) && $member['declared_size'] > $member['available_size'];
        }

        return ! str_contains($address, 'bytes:') && ($member['depth'] ?? null) === substr_count($address, 'member:')
            && is_int($member['bytes'] ?? null) && $member['bytes'] >= 0
            && ! isset($member['declared_size']) && ! isset($member['available_size']);
    }

    /**
     * Cross-file identities are resolved exclusively in the caller's authorised set.
     *
     * @param  array<string,string>  $known
     * @return array{coverage:string,parts:list<array<string,mixed>>,gaps:list<array{address:string,reason:string}>}
     */
    public static function inventory(DocumentIrEnvelope $ir, array $known = []): array
    {
        $gaps = $ir->meta['member_gaps'] ?? null;
        $coverage = $ir->meta['coverage'] ?? null;
        if (($ir->meta['representation'] ?? null) !== self::REPRESENTATION || $ir->sourceExt !== 'zip'
            || ! is_array($gaps) || ! array_is_list($gaps) || ! is_string($coverage)
            || count($ir->outline) !== count($ir->parts)) {
            throw new UnexpectedValueException('Missing ZIP inventory.');
        }
        $parts = [];
        foreach ($ir->parts as $i => $part) {
            if (($part['kind'] ?? null) !== 'member' || ($ir->outline[$i]['part_index'] ?? null) !== $i
                || ($ir->outline[$i]['title'] ?? null) !== ($part['address'] ?? null)) {
                throw new UnexpectedValueException('ZIP inventory order mismatch.');
            }
            unset($part['kind']);
            $parts[] = $part;
        }
        if (self::digest(compact('coverage', 'parts', 'gaps')) !== ($ir->meta['prepared_sha256'] ?? null)) {
            throw new UnexpectedValueException('ZIP inventory checksum mismatch.');
        }
        foreach ($parts as $index => $part) {
            $sha = $part['sha256'] ?? null;
            if (is_string($sha) && isset($known[$sha]) && ($part['status'] ?? null) === 'read') {
                $parts[$index]['status'] = 'duplicate';
                $parts[$index]['target'] = $known[$sha];
            }
        }

        /** @var list<array{address:string,reason:string}> $gaps */
        return compact('coverage', 'parts', 'gaps');
    }

    /** @param array<mixed> $data */
    private static function digest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
