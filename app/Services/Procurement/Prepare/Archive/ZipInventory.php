<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use RuntimeException;
use ZipArchive;

/** Offline verification in an isolated process. Use the same decoder, limits and CRC check as Prepare. */
final class ZipInventory
{
    /** @var list<array<string,mixed>> */
    private array $parts = [];

    /** @var list<array{address:string,reason:string}> */
    private array $gaps = [];

    /** @var array<string,string> */
    private array $seen = [];

    private int $bytes = 0;

    /** @param array<string,string> $known */
    private function __construct(private readonly array $known, private readonly ZipArchiveAdapter $adapter) {}

    /**
     * @param  array<string,string>  $known  SHA-256 to existing source ID
     * @return array{coverage:string,parts:list<array<string,mixed>>,gaps:list<array{address:string,reason:string}>}
     */
    public static function inspect(string $path, array $known = []): array
    {
        $inventory = new self($known, new ZipArchiveAdapter);
        $inventory->scan($path, '', 1);

        return ['coverage' => $inventory->gaps === [] ? 'complete' : 'partial', 'parts' => $inventory->parts, 'gaps' => $inventory->gaps];
    }

    /**
     * Live expansion already verified the bytes in isolated subprocesses.
     * Each nested archive gets its own directory keyed by its own source SHA.
     * No version, procurement or visibility information belongs in shared IR.
     *
     * @return array{coverage:string,parts:list<array<string,mixed>>,gaps:list<array{address:string,reason:string}>}
     */
    public static function prepared(string $path, ExpandedArchiveResult|UnprocessableDocumentResult $result): array
    {
        if ($result instanceof UnprocessableDocumentResult) {
            $failed = new self([], new ZipArchiveAdapter);
            if (! $failed->truncatedHeader($path, '')) {
                $size = filesize($path);
                $failed->gaps[] = ['address' => $size ? 'bytes:0-'.($size - 1) : 'document', 'reason' => $result->reason->value];
            }

            return ['coverage' => 'partial', 'parts' => $failed->parts, 'gaps' => $failed->gaps];
        }
        $parts = $gaps = [];
        foreach (ArchiveInventory::describe($result, 1) as $index => $member) {
            if (! isset($result->entries[$index], $member['status'], $member['bytes']) || ! array_key_exists('sha256', $member)) {
                throw new \UnexpectedValueException('Incomplete archive index.');
            }
            $name = $result->entries[$index]->path;
            $address = 'member:'.($index + 1);
            $status = $member['status'];
            if ($status === 'read' && (($member['nested_zip'] ?? false) === true || strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip')) {
                $status = 'nested';
            }
            if (! in_array($status, ['directory', 'read', 'duplicate', 'nested'], true)) {
                $gaps[] = ['address' => $address, 'reason' => is_string($status) ? $status : 'missing'];
            }
            $parts[] = ['address' => $address, 'name' => $name, 'depth' => 1,
                'bytes' => $member['bytes'], 'sha256' => $member['sha256'], 'status' => $status]
                + array_intersect_key($member, ['same_as' => true]);
        }
        if ($parts === []) {
            $gaps[] = ['address' => 'document', 'reason' => 'missing_inventory'];
        }

        return ['coverage' => $gaps === [] ? 'complete' : 'partial', 'parts' => $parts, 'gaps' => $gaps];
    }

    /** A truncated local header is evidence of an incomplete volume, never a file to publish. */
    private function truncatedHeader(string $path, string $parent): bool
    {
        $header = file_get_contents($path, length: 270);
        if (! is_string($header) || strlen($header) < 30 || ! str_starts_with($header, "PK\x03\x04")) {
            return false;
        }
        $fields = unpack('vflags/vmethod/x8/Vpacked/Vsize/vname/vextra', $header, 6);
        if (! is_array($fields) || ($fields['flags'] ?? null) !== 0 || ($fields['method'] ?? null) !== 0
            || ! is_int($fields['packed'] ?? null) || $fields['packed'] !== ($fields['size'] ?? null)
            || ! is_int($fields['name'] ?? null) || ! is_int($fields['extra'] ?? null)
            || $fields['name'] < 1 || $fields['name'] > 240) {
            return false;
        }
        $length = (int) filesize($path);
        $available = $length - 30 - $fields['name'] - $fields['extra'];
        if ($available < 0 || $available >= $fields['packed']) {
            return false;
        }
        try {
            $name = ArchiveEntryPath::normalize(ArchiveAdapterSupport::decodeEntryName(substr($header, 30, $fields['name']), false), 240);
        } catch (ArchiveValidationException|ArchiveUnsupportedException) {
            return false;
        }
        $address = ($parent === '' ? '' : $parent.'/').'bytes:0-'.($length - 1);
        $this->parts[] = ['address' => $address, 'status' => 'truncated', 'name' => $name,
            'declared_size' => $fields['packed'], 'available_size' => $available];
        $this->gaps[] = ['address' => $address, 'reason' => 'missing_central_directory'];

        return true;
    }

    private function scan(string $path, string $parent, int $depth): void
    {
        $zip = new ZipArchive;
        $budget = new ArchiveBudget(3, 200 - count($this->parts), 8388608, 16777216, 100, 240);
        try {
            if ($depth > $budget->maxDepth || filesize($path) > $budget->maxTotalBytes) {
                $this->gaps[] = ['address' => $parent, 'reason' => 'resource_limit'];

                return;
            }
            $entries = (new ArchiveEntryValidator)->validate($this->adapter->listEntriesInProcess($path, $budget->maxEntries), $budget, (int) filesize($path));
            if ($entries === [] || $zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new ArchiveUnsupportedException;
            }
        } catch (ArchiveValidationException|ArchivePasswordProtectedException|ArchiveUnsupportedException $e) {
            if ($e instanceof ArchiveUnsupportedException && $this->truncatedHeader($path, $parent)) {
                return;
            }
            $reason = match (true) {
                $e instanceof ArchiveValidationException => $e->violation->value,
                $e instanceof ArchivePasswordProtectedException => 'password_protected',
                default => 'archive_unsupported',
            };
            $this->gaps[] = ['address' => $parent, 'reason' => $reason];

            return;
        }
        try {
            foreach ($entries as $n => $entry) {
                $address = ($parent === '' ? '' : $parent.'/').'member:'.($n + 1);
                $index = count($this->parts);
                if ($index >= 200 || $this->bytes + $entry->declaredSize > $budget->maxTotalBytes) {
                    $this->gaps[] = ['address' => $address, 'reason' => 'resource_limit'];

                    return;
                }
                $this->parts[] = ['address' => $address, 'name' => $entry->path, 'depth' => $depth,
                    'bytes' => $entry->declaredSize, 'sha256' => null, 'status' => 'directory'];
                if ($entry->isDirectory) {
                    continue;
                }
                $file = sys_get_temp_dir().'/zip-member-'.bin2hex(random_bytes(16));
                try {
                    $this->adapter->extractFromOpenArchive($zip, $entry, $file, $budget, $this->bytes, null);
                    $hash = hash_file('sha256', $file);
                    if ($hash === false) {
                        throw new RuntimeException('Missing extracted member.');
                    }
                    $this->parts[$index]['sha256'] = $hash;
                    $status = 'read';
                    if (isset($this->known[$hash])) {
                        $status = 'duplicate';
                        $this->parts[$index]['target'] = $this->known[$hash];
                    } elseif (isset($this->seen[$hash])) {
                        $status = 'duplicate';
                        $this->parts[$index]['same_as'] = $this->seen[$hash];
                    } elseif (strtolower(pathinfo($entry->path, PATHINFO_EXTENSION)) === 'zip') {
                        $status = 'nested';
                        $this->scan($file, $address, $depth + 1);
                    }
                    $this->seen[$hash] ??= $address;
                } catch (ArchiveValidationException|ArchiveUnsupportedException $e) {
                    $status = $e->getMessage() === 'crc_mismatch' ? 'crc_mismatch' : 'unreadable';
                    $this->gaps[] = ['address' => $address, 'reason' => $status];
                } finally {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                $this->parts[$index]['status'] = $status;
            }
        } finally {
            $zip->close();
        }
    }
}
