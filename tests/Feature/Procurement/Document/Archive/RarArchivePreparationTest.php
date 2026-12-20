<?php

declare(strict_types=1);

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\PreparationResult;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

beforeEach(fn () => StoredDocumentFixtures::reset());

function rarPrepVint(int $value): string
{
    $bytes = '';
    do {
        $byte = $value & 0x7F;
        $value >>= 7;
        if ($value > 0) {
            $byte |= 0x80;
        }
        $bytes .= chr($byte);
    } while ($value > 0);

    return $bytes;
}

/**
 * @param  list<array{name: string, data?: string, dir?: bool, symlink?: bool, flags?: int, unpSize?: int}>  $entries
 */
function rarPrepBuildRar4(array $entries, int $mainFlags = 0, int $endFlags = 0x4000): string
{
    $out = "Rar!\x1a\x07\x00";

    $mainBody = pack('CvvvV', 0x73, $mainFlags, 13, 0, 0);
    $out .= pack('v', crc32($mainBody) & 0xFFFF).$mainBody;

    foreach ($entries as $entry) {
        $name = $entry['name'];
        $data = $entry['data'] ?? '';
        $isDir = $entry['dir'] ?? false;
        $isSymlink = $entry['symlink'] ?? false;
        $flags = 0x8000 | ($entry['flags'] ?? 0);

        if ($isDir) {
            $flags |= 0x00E0;
            $attr = 0040755;
        } elseif ($isSymlink) {
            $attr = 0120777;
        } else {
            $attr = 0100644;
        }

        $packSize = strlen($data);
        $unpSize = $entry['unpSize'] ?? $packSize;
        $headSize = 32 + strlen($name);

        $fileBody = pack(
            'CvvVVCVVCCvV',
            0x74,
            $flags,
            $headSize,
            $packSize,
            $unpSize,
            3, // Unix host OS
            crc32($data) & 0xFFFFFFFF,
            0, // ftime
            20, // unp_ver
            0x30, // store
            strlen($name),
            $attr,
        ).$name;

        $out .= pack('v', crc32($fileBody) & 0xFFFF).$fileBody.$data;
    }

    $endBody = pack('Cvv', 0x7B, $endFlags, 7);
    $out .= pack('v', crc32($endBody) & 0xFFFF).$endBody;

    return $out;
}

function rarPrepRar5Block(int $type, int $flags, string $body, string $extra = '', ?string $data = null): string
{
    $effectiveFlags = $flags;
    if ($extra !== '') {
        $effectiveFlags |= 0x0001;
    }
    if ($data !== null) {
        $effectiveFlags |= 0x0002;
    }

    $content = rarPrepVint($type).rarPrepVint($effectiveFlags);
    if ($extra !== '') {
        $content .= rarPrepVint(strlen($extra));
    }
    if ($data !== null) {
        $content .= rarPrepVint(strlen($data));
    }
    $content .= $body.$extra;

    $headSize = rarPrepVint(strlen($content));
    $crc = crc32($headSize.$content) & 0xFFFFFFFF;

    return pack('V', $crc).$headSize.$content.($data ?? '');
}

/**
 * @param  list<array{name: string, data?: string, dir?: bool, symlink?: bool, target?: string, encrypted?: bool, hflags?: int, unpSize?: int}>  $entries
 */
function rarPrepBuildRar5(array $entries, int $archiveFlags = 0, bool $encryptedHeader = false, ?int $endFlags = null): string
{
    $out = "Rar!\x1a\x07\x01\x00";

    if ($encryptedHeader) {
        $encBody = rarPrepVint(0).rarPrepVint(0)."\x0f".str_repeat("\x00", 28);
        $out .= rarPrepRar5Block(4, 0, $encBody);

        return $out;
    }

    $out .= rarPrepRar5Block(1, 0, rarPrepVint($archiveFlags));

    foreach ($entries as $entry) {
        $name = $entry['name'];
        $data = $entry['data'] ?? '';
        $isDir = $entry['dir'] ?? false;
        $isSymlink = $entry['symlink'] ?? false;

        $fileFlags = 0x0004; // CRC32 present
        if ($isDir) {
            $fileFlags |= 0x0001;
            $attr = 0040755;
        } elseif ($isSymlink) {
            $attr = 0120777;
        } else {
            $attr = 0100644;
        }

        $unpSize = $entry['unpSize'] ?? strlen($data);
        $body = rarPrepVint($fileFlags)
            .rarPrepVint($unpSize)
            .rarPrepVint($attr)
            .pack('V', crc32($data) & 0xFFFFFFFF)
            .rarPrepVint(0) // store compression
            .rarPrepVint(1) // Unix host OS
            .rarPrepVint(strlen($name))
            .$name;

        $extra = '';
        if ($entry['encrypted'] ?? false) {
            $encRec = rarPrepVint(0x01).rarPrepVint(0).rarPrepVint(0)."\x0f".str_repeat("\x00", 32);
            $extra .= rarPrepVint(strlen($encRec)).$encRec;
        }
        if ($isSymlink) {
            $target = $entry['target'] ?? '/etc/passwd';
            $redRec = rarPrepVint(0x05).rarPrepVint(1).rarPrepVint(0).rarPrepVint(strlen($target)).$target;
            $extra .= rarPrepVint(strlen($redRec)).$redRec;
        }

        $out .= rarPrepRar5Block(2, $entry['hflags'] ?? 0, $body, $extra, $data);
    }

    $resolvedEndFlags = $endFlags ?? (($archiveFlags & 0x0001) !== 0 ? 1 : 0);
    $out .= rarPrepRar5Block(5, 0, rarPrepVint($resolvedEndFlags));

    return $out;
}

/** @return array{0: Document, 1: DocumentVersion} */
function rarPrepMakeDocument(string $bytes, string $filename = 'package.rar', int $depth = 0): array
{
    $document = Document::factory()->create([
        'status' => DocumentStatus::Downloaded,
        'extension' => 'rar',
        'archive_depth' => $depth,
    ]);
    $disk = Storage::fake((string) config('documents.disk'));
    $storagePath = 'documents/'.bin2hex(random_bytes(8)).'-'.$filename;
    $disk->put($storagePath, $bytes);

    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'filename' => $filename,
        'extension' => 'rar',
        'storage_path' => $storagePath,
        'content_hash' => hash('sha256', $bytes),
        'size_bytes' => strlen($bytes),
    ]);

    return [$document, $version];
}

test('AC-1: реальные однотомные RAR4 и RAR5 с кириллицей и вложенными папками распаковываются под полным Landlock+Seccomp без доступа к /tmp и /proc/<pid>/cmdline', function (string $format, string $bytes): void {
    $versionCheck = Process::timeout(5)->run(['bsdtar', '--version']);
    expect($versionCheck->successful())->toBeTrue($versionCheck->errorOutput())
        ->and($versionCheck->output())->toContain('libarchive');

    [$document, $version] = rarPrepMakeDocument($bytes, "sample-{$format}.rar");

    $result = app(ArchiveStrategy::class)->process($document, $version);

    expect($result)->toBe(PreparationResult::ExpandedContainer)
        ->and($document->refresh()->status)->toBe(DocumentStatus::Expanded)
        ->and($document->last_error)->toBeNull();

    $childA = Document::query()
        ->where('external_id', "{$version->id}:Раздел 1/«Смета» — [ред. 2].txt")
        ->first();
    $childB = Document::query()
        ->where('external_id', "{$version->id}:Раздел 1/Пояснительная записка.txt")
        ->first();

    expect($childA)->not->toBeNull()
        ->and($childB)->not->toBeNull();

    $disk = Storage::disk((string) config('documents.disk'));
    $verA = DocumentVersion::query()->where('document_id', $childA->id)->firstOrFail();
    $verB = DocumentVersion::query()->where('document_id', $childB->id)->firstOrFail();

    expect($verA->parent_version_id)->toBe($version->id)
        ->and($verA->filename)->toBe('«Смета» — [ред. 2].txt')
        ->and($disk->get($verA->storage_path))->toBe("Содержимое сметы ({$format})\n")
        ->and($verB->filename)->toBe('Пояснительная записка.txt')
        ->and($disk->get($verB->storage_path))->toBe("Пояснение к проекту ({$format})");
})->with([
    'RAR4' => [
        'rar4',
        rarPrepBuildRar4([
            ['name' => 'Раздел 1/', 'dir' => true],
            ['name' => 'Раздел 1/«Смета» — [ред. 2].txt', 'data' => "Содержимое сметы (rar4)\n"],
            ['name' => 'Раздел 1/Пояснительная записка.txt', 'data' => 'Пояснение к проекту (rar4)'],
        ]),
    ],
    'RAR4 Win-1251' => [
        'rar4-cp1251',
        rarPrepBuildRar4([
            ['name' => (string) iconv('UTF-8', 'Windows-1251', 'Раздел 1/'), 'dir' => true],
            ['name' => (string) iconv('UTF-8', 'Windows-1251', 'Раздел 1/«Смета» — [ред. 2].txt'), 'data' => "Содержимое сметы (rar4-cp1251)\n"],
            ['name' => (string) iconv('UTF-8', 'Windows-1251', 'Раздел 1/Пояснительная записка.txt'), 'data' => 'Пояснение к проекту (rar4-cp1251)'],
        ]),
    ],
    'RAR5' => [
        'rar5',
        rarPrepBuildRar5([
            ['name' => 'Раздел 1', 'dir' => true],
            ['name' => 'Раздел 1/«Смета» — [ред. 2].txt', 'data' => "Содержимое сметы (rar5)\n"],
            ['name' => 'Раздел 1/Пояснительная записка.txt', 'data' => 'Пояснение к проекту (rar5)'],
        ]),
    ],
]);

test('AC-1 & Landlock: песочница по-прежнему жёстко запрещает запись в /tmp и чтение /proc/1/cmdline', function (): void {
    $tools = new BoundedToolProcess;
    $probe = $tools->inWorkspace('rar_landlock_probe_', static fn (string $dir): string => $tools->run(
        command: ['python3', '-c', <<<'PY'
import errno, json, os

results = {}
try:
    with open('/tmp/agelto_landlock_forbidden_write', 'wb') as f:
        f.write(b'nope')
    results['tmp_write'] = 'allowed'
except OSError as exc:
    results['tmp_write'] = f'denied:{exc.errno == errno.EACCES}'

try:
    with open('/proc/1/cmdline', 'rb') as f:
        f.read(16)
    results['proc_pid_cmdline'] = 'allowed'
except OSError as exc:
    results['proc_pid_cmdline'] = f'denied:{exc.errno == errno.EACCES}'

print(json.dumps(results))
PY],
        directory: $dir,
        execution: null,
        deadline: Monotonic::seconds() + 10,
    ));

    expect(json_decode($probe, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'tmp_write' => 'denied:True',
        'proc_pid_cmdline' => 'denied:True',
    ]);
});

test('AC-2: path traversal в RAR4 и RAR5 жёстко блокируется до создания дочерних документов', function (string $bytes): void {
    [$document, $version] = rarPrepMakeDocument($bytes, 'traversal.rar');

    $result = app(ArchiveStrategy::class)->process($document, $version);

    expect($result)->toBe(PreparationResult::Unprocessable)
        ->and($document->refresh()->status)->toBe(DocumentStatus::Unprocessable)
        ->and($document->last_error)->toContain('unreadable_format')
        ->and(Document::query()->where('external_id', 'like', '%evil.txt')->exists())->toBeFalse();
})->with([
    'RAR4 ../evil.txt' => [rarPrepBuildRar4([['name' => '../evil.txt', 'data' => 'payload']])],
    'RAR5 ../evil.txt' => [rarPrepBuildRar5([['name' => '../evil.txt', 'data' => 'payload']])],
    'RAR5 nested traversal' => [rarPrepBuildRar5([['name' => 'safe/../../evil.txt', 'data' => 'payload']])],
]);

test('AC-2: symlink-записи в RAR4 и RAR5 жёстко блокируются как special entry', function (string $bytes): void {
    [$document, $version] = rarPrepMakeDocument($bytes, 'symlink.rar');

    $result = app(ArchiveStrategy::class)->process($document, $version);

    expect($result)->toBe(PreparationResult::Unprocessable)
        ->and($document->refresh()->status)->toBe(DocumentStatus::Unprocessable)
        ->and($document->last_error)->toContain('unreadable_format')
        ->and(Document::query()->where('parent_document_id', $document->id)->exists())->toBeFalse();
})->with([
    'RAR4 symlink' => [rarPrepBuildRar4([['name' => 'evil_link', 'symlink' => true, 'data' => '/etc/passwd']])],
    'RAR5 symlink' => [rarPrepBuildRar5([['name' => 'evil_link', 'symlink' => true, 'target' => '/etc/passwd']])],
]);

test('AC-2: запароленный RAR4 и RAR5 (заголовки и содержимое) детерминированно дают password_protected', function (string $bytes): void {
    $file = PipelineTemporaryFile::create(prefix: 'rar_enc_', extension: 'rar');
    try {
        file_put_contents($file, $bytes);
        expect(fn () => app(ArchiveExtractor::class)->listEntries($file, 'rar'))
            ->toThrow(ArchivePasswordProtectedException::class);
    } finally {
        @unlink($file);
    }

    [$document, $version] = rarPrepMakeDocument($bytes, 'encrypted.rar');
    $result = app(ArchiveStrategy::class)->process($document, $version);

    expect($result)->toBe(PreparationResult::Unprocessable)
        ->and($document->refresh()->status)->toBe(DocumentStatus::Unprocessable)
        ->and($document->last_error)->toContain('password_protected');
})->with([
    'RAR4 encrypted header' => [rarPrepBuildRar4([['name' => 'secret.txt', 'data' => '0123456789abcdef']], mainFlags: 0x0080)],
    'RAR4 encrypted file' => [rarPrepBuildRar4([['name' => 'secret.txt', 'data' => '0123456789abcdef', 'flags' => 0x0004]])],
    'RAR5 encrypted header' => [rarPrepBuildRar5([], encryptedHeader: true)],
    'RAR5 encrypted file' => [rarPrepBuildRar5([['name' => 'secret.txt', 'data' => '0123456789abcdef', 'encrypted' => true]])],
]);

test('AC-2: zip-bomb и лимиты config/ai.php (max_ratio, max_files, max_entry_mb, max_total_mb, max_depth) жёстко блокируются', function (): void {
    // 1. max_ratio (заявленный размер 500 000 байт при упакованных 16 байтах -> ratio > 100)
    $bombBytes = rarPrepBuildRar5([
        ['name' => 'bomb.txt', 'data' => str_repeat('A', 16), 'unpSize' => 500_000],
    ]);
    [$docRatio, $verRatio] = rarPrepMakeDocument($bombBytes, 'ratio-bomb.rar');
    expect(app(ArchiveStrategy::class)->process($docRatio, $verRatio))->toBe(PreparationResult::Unprocessable)
        ->and($docRatio->refresh()->last_error)->toContain('zip_bomb');

    // 2. max_files
    config(['ai.prepare.archive.max_files' => 1]);
    $twoFiles = rarPrepBuildRar5([
        ['name' => 'a.txt', 'data' => 'alpha'],
        ['name' => 'b.txt', 'data' => 'beta'],
    ]);
    [$docFiles, $verFiles] = rarPrepMakeDocument($twoFiles, 'too-many.rar');
    expect(app(ArchiveStrategy::class)->process($docFiles, $verFiles))->toBe(PreparationResult::Unprocessable)
        ->and($docFiles->refresh()->last_error)->toContain('zip_bomb');

    // 3. max_entry_mb & max_total_mb
    config(['ai.prepare.archive.max_files' => 200]);
    $entryPath = PipelineTemporaryFile::create(prefix: 'rar_limit_', extension: 'rar');
    try {
        file_put_contents($entryPath, rarPrepBuildRar5([
            ['name' => 'one.txt', 'data' => str_repeat('x', 2048)],
            ['name' => 'two.txt', 'data' => str_repeat('y', 2048)],
        ]));
        $entries = app(ArchiveExtractor::class)->listEntries($entryPath, 'rar');

        $entryLimitBudget = new ArchiveBudget(maxDepth: 3, maxEntries: 200, maxEntryBytes: 1024, maxTotalBytes: 10_000, maxCompressionRatio: 100, maxPathLength: 240);
        expect(fn () => app(ArchiveEntryValidator::class)->validate($entries, $entryLimitBudget, filesize($entryPath)))
            ->toThrow(fn (ArchiveValidationException $e) => expect($e->violation)->toBe(ArchiveViolation::ResourceLimit));

        $totalLimitBudget = new ArchiveBudget(maxDepth: 3, maxEntries: 200, maxEntryBytes: 4096, maxTotalBytes: 3000, maxCompressionRatio: 100, maxPathLength: 240);
        expect(fn () => app(ArchiveEntryValidator::class)->validate($entries, $totalLimitBudget, filesize($entryPath)))
            ->toThrow(fn (ArchiveValidationException $e) => expect($e->violation)->toBe(ArchiveViolation::ResourceLimit));
    } finally {
        @unlink($entryPath);
    }

    // 4. max_depth
    config(['ai.prepare.archive.max_depth' => 2]);
    [$docDeep, $verDeep] = rarPrepMakeDocument(
        rarPrepBuildRar5([['name' => 'inner.txt', 'data' => 'ok']]),
        'deep.rar',
        depth: 2,
    );
    expect(app(ArchiveStrategy::class)->process($docDeep, $verDeep))->toBe(PreparationResult::Unprocessable)
        ->and($docDeep->refresh()->last_error)->toContain('archive_depth_exceeded');
});

test('AC-2: битый, усечённый и неполный многотомный RAR (part1 без part2 / part2) дают детерминированный отказ без ошибок gnustep-base', function (string $filename, string $bytes): void {
    $file = PipelineTemporaryFile::create(prefix: 'rar_bad_', extension: 'rar');
    try {
        file_put_contents($file, $bytes);
        expect(fn () => app(ArchiveExtractor::class)->listEntries($file, 'rar'))
            ->toThrow(ArchiveUnsupportedException::class);
    } finally {
        @unlink($file);
    }

    [$document, $version] = rarPrepMakeDocument($bytes, $filename);
    $result = app(ArchiveStrategy::class)->process($document, $version);

    expect($result)->toBe(PreparationResult::Unprocessable)
        ->and($document->refresh()->status)->toBe(DocumentStatus::Unprocessable)
        ->and($document->last_error)->toContain('archive_unsupported')
        ->and($document->last_error)->not->toContain('gnustep-base')
        ->and($document->last_error)->not->toContain('/proc/')
        ->and($document->last_error)->not->toContain('/tmp/');
})->with([
    'битый файл не RAR' => ['broken.rar', 'это не rar архив вообще'],
    'усечённый RAR5' => ['truncated.rar', substr(rarPrepBuildRar5([['name' => 'a.txt', 'data' => 'abcdef']]), 0, 14)],
    'RAR4 part1 без part2 (MHD_VOLUME)' => [
        'archive.part1.rar',
        rarPrepBuildRar4([['name' => 'big.bin', 'data' => 'abcd', 'flags' => 0x0002]], mainFlags: 0x0001 | 0x0100, endFlags: 0x4001),
    ],
    'RAR4 part2 (LHD_SPLIT_BEFORE)' => [
        'archive.part2.rar',
        rarPrepBuildRar4([['name' => 'big.bin', 'data' => 'efgh', 'flags' => 0x0001]], mainFlags: 0x0001),
    ],
    'RAR5 part1 без part2 (ARCHIVE_FLAGS volume)' => [
        'archive.part1.rar',
        rarPrepBuildRar5([['name' => 'split.bin', 'data' => 'abcd', 'hflags' => 0x0010]], archiveFlags: 0x0001),
    ],
    'RAR5 part2 (HFL_SPLITBEFORE)' => [
        'archive.part2.rar',
        rarPrepBuildRar5([['name' => 'split.bin', 'data' => 'efgh', 'hflags' => 0x0008]], archiveFlags: 0x0001, endFlags: 0),
    ],
]);

test('Идемпотентность: повторная распаковка одного RAR даёт идентичный набор записей, SHA-256 и не дублирует дочерние документы', function (): void {
    $bytes = rarPrepBuildRar5([
        ['name' => 'Сметы/ЛСР-1.txt', 'data' => 'Идемпотентное содержимое 1'],
        ['name' => 'Сметы/ЛСР-2.txt', 'data' => 'Идемпотентное содержимое 2'],
    ]);
    $archive = PipelineTemporaryFile::create(prefix: 'rar_idem_', extension: 'rar');
    $outDir = PipelineTemporaryFile::createDirectory('rar_idem_out_');

    try {
        file_put_contents($archive, $bytes);
        $extractor = app(ArchiveExtractor::class);
        $budget = ArchiveBudget::fromConfig();

        $runExtract = static function () use ($extractor, $archive, $budget, $outDir): array {
            $entries = app(ArchiveEntryValidator::class)->validate(
                $extractor->listEntries($archive, 'rar'),
                $budget,
                filesize($archive) ?: null,
            );
            $hashes = [];
            $total = 0;
            foreach ($entries as $index => $entry) {
                if ($entry->isDirectory) {
                    continue;
                }
                $target = "{$outDir}/entry_{$index}.bin";
                @unlink($target);
                $extractor->extractEntry($archive, 'rar', $entry, $target, $budget, $total);
                $hashes[$entry->path] = hash_file('sha256', $target);
                @unlink($target);
            }

            return $hashes;
        };

        $firstHashes = $runExtract();
        $secondHashes = $runExtract();
        expect($secondHashes)->toBe($firstHashes)
            ->and($firstHashes)->toBe([
                'Сметы/ЛСР-1.txt' => hash('sha256', 'Идемпотентное содержимое 1'),
                'Сметы/ЛСР-2.txt' => hash('sha256', 'Идемпотентное содержимое 2'),
            ]);
    } finally {
        @unlink($archive);
        PipelineTemporaryFile::deleteDirectory($outDir);
    }

    [$document, $version] = rarPrepMakeDocument($bytes, 'idempotent.rar');
    expect(app(ArchiveStrategy::class)->process($document, $version))->toBe(PreparationResult::ExpandedContainer);
    $countAfterFirst = Document::query()->count();
    expect(app(ArchiveStrategy::class)->process($document, $version))->toBe(PreparationResult::ExpandedContainer)
        ->and(Document::query()->count())->toBe($countAfterFirst);
});

test('Конкурентность: параллельная распаковка двух RAR (RAR4 и RAR5) в изолированных workspace не оставляет процессов и временных файлов', function (): void {
    $ws1 = PipelineTemporaryFile::createDirectory('rar_conc_ws1_');
    $ws2 = PipelineTemporaryFile::createDirectory('rar_conc_ws2_');
    $rar1 = $ws1.'/first.rar';
    $rar2 = $ws2.'/second.rar';
    $out1 = $ws1.'/out.bin';
    $out2 = $ws2.'/out.bin';

    $payload1 = str_repeat('RAR4-КИРИЛЛИЦА-1-', 512);
    $payload2 = str_repeat('RAR5-КИРИЛЛИЦА-2-', 512);
    file_put_contents($rar1, rarPrepBuildRar4([['name' => 'Папка/файл [1].txt', 'data' => $payload1]]));
    file_put_contents($rar2, rarPrepBuildRar5([['name' => 'Папка/файл [2].txt', 'data' => $payload2]]));

    $workerScript = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$archive, $workspace, $target] = [$argv[1], $argv[2], $argv[3]];
$extractor = app(App\Services\Procurement\Prepare\Archive\ArchiveExtractor::class);
$validator = app(App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator::class);
$budget = App\Dto\Procurement\Prepare\Archive\ArchiveBudget::fromConfig();

$listed = $extractor->listEntries($archive, 'rar', workspaceDirectory: $workspace);
$validated = $validator->validate($listed, $budget, filesize($archive) ?: null);
$total = 0;
$extractor->extractEntry($archive, 'rar', $validated[0], $target, $budget, $total, workspaceDirectory: $workspace);
echo hash_file('sha256', $target);
PHP;

    $proc1 = new SymfonyProcess([PHP_BINARY, '-r', $workerScript, $rar1, $ws1, $out1], base_path());
    $proc2 = new SymfonyProcess([PHP_BINARY, '-r', $workerScript, $rar2, $ws2, $out2], base_path());

    try {
        $proc1->start();
        $proc2->start();
        $proc1->wait();
        $proc2->wait();

        expect($proc1->getExitCode())->toBe(0, $proc1->getErrorOutput())
            ->and($proc2->getExitCode())->toBe(0, $proc2->getErrorOutput())
            ->and(trim($proc1->getOutput()))->toBe(hash('sha256', $payload1))
            ->and(trim($proc2->getOutput()))->toBe(hash('sha256', $payload2))
            ->and(glob($ws1.'/tool-*.active'))->toBe([])
            ->and(glob($ws1.'/tool-*.lock'))->toBe([])
            ->and(glob($ws2.'/tool-*.active'))->toBe([])
            ->and(glob($ws2.'/tool-*.lock'))->toBe([])
            ->and(PrepareWorkspace::directoryHasActiveTools($ws1))->toBeFalse()
            ->and(PrepareWorkspace::directoryHasActiveTools($ws2))->toBeFalse()
            ->and(glob($ws1.'/tool-*.stopped'))->toHaveCount(2)
            ->and(glob($ws2.'/tool-*.stopped'))->toHaveCount(2);
    } finally {
        PipelineTemporaryFile::deleteDirectory($ws1);
        PipelineTemporaryFile::deleteDirectory($ws2);
    }
});
