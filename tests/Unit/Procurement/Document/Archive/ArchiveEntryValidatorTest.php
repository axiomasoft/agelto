<?php

declare(strict_types=1);

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ZipArchiveAdapter;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

function archiveBudget(): ArchiveBudget
{
    return new ArchiveBudget(maxDepth: 2, maxEntries: 2, maxEntryBytes: 10, maxTotalBytes: 12, maxCompressionRatio: 3, maxPathLength: 20);
}

function archiveEntry(string $path, int $size = 1, ?int $compressed = 1, string $type = 'file', bool $encrypted = false): ArchiveEntry
{
    return new ArchiveEntry(path: $path, declaredSize: $size, compressedSize: $compressed, isEncrypted: $encrypted, type: $type);
}

test('нормализует допустимый путь', function () {
    $entries = app(ArchiveEntryValidator::class)->validate([
        archiveEntry('nested/file.txt'),
        archiveEntry('win\\file.txt'),
    ], archiveBudget());

    expect($entries[0]->path)->toBe('nested/file.txt')
        ->and($entries[1]->path)->toBe('win/file.txt');
});

test('отклоняет hostile пути, коллизии и special entry', function (ArchiveEntry $entry) {
    app(ArchiveEntryValidator::class)->validate([$entry], archiveBudget());
})->with([
    'absolute' => [archiveEntry('/file.txt')],
    'drive' => [archiveEntry('C:/file.txt')],
    'backslash' => [archiveEntry('\\file.txt')],
    'nul' => [archiveEntry("file\0.txt")],
    'dot dot' => [archiveEntry('../file.txt')],
    'empty segment' => [archiveEntry('nested//file.txt')],
    'long path' => [archiveEntry(str_repeat('a', 21))],
    'symlink' => [archiveEntry('link', type: 'symlink')],
    'command option' => [archiveEntry('-so')],
    'list file' => [archiveEntry('@files.txt')],
    'wildcard star' => [archiveEntry('nested/*.pdf')],
    'wildcard question' => [archiveEntry('file?.pdf')],
    'metadata newline' => [archiveEntry("file\nSize = 0")],
    'terminal escape' => [archiveEntry("file\x1b.pdf")],
])->throws(ArchiveValidationException::class);

test('отклоняет дубликаты с case-fold коллизией', function () {
    app(ArchiveEntryValidator::class)->validate([archiveEntry('File.txt'), archiveEntry('file.txt')], archiveBudget());
})->throws(ArchiveValidationException::class);

test('отклоняет дубликаты с Unicode NFC и NFD коллизией, сохраняя исходный NFD путь для одиночной записи', function (): void {
    $nfcPath = "отч\u{0451}т.txt";
    $nfdPath = "отч\u{0435}\u{0308}т.txt";

    expect($nfcPath)->not->toBe($nfdPath);

    $single = app(ArchiveEntryValidator::class)->validate([archiveEntry($nfdPath)], archiveBudget());
    expect($single)->toHaveCount(1)
        ->and($single[0]->path)->toBe($nfdPath);

    expect(fn () => app(ArchiveEntryValidator::class)->validate([
        archiveEntry($nfcPath),
        archiveEntry($nfdPath),
    ], archiveBudget()))->toThrow(ArchiveValidationException::class);
});

test('7z с зашифрованными заголовками отклоняется неинтерактивно как ArchivePasswordProtectedException', function (): void {
    $workspace = PipelineTemporaryFile::createDirectory(prefix: 'archive_mhe_');

    try {
        file_put_contents($workspace.'/secret.txt', 'secret-payload');
        $archive = $workspace.'/encrypted-headers.7z';
        $binary = (string) config('ai.tools.sevenzip_bin');
        $result = Process::path($workspace)->run([
            $binary,
            'a',
            '-t7z',
            '-mhe=on',
            '-pSecret123',
            $archive,
            'secret.txt',
        ]);

        expect($result->successful())->toBeTrue($result->errorOutput());

        expect(fn () => app(ArchiveExtractor::class)->listEntries(
            archivePath: $archive,
            format: '7z',
        ))->toThrow(ArchivePasswordProtectedException::class);
    } finally {
        File::deleteDirectory($workspace);
    }
});

test('отклоняет encryption', function () {
    app(ArchiveEntryValidator::class)->validate([archiveEntry('file', encrypted: true)], archiveBudget());
})->throws(ArchivePasswordProtectedException::class);

test('отклоняет невозможные resource metadata', function (ArchiveEntry $entry) {
    app(ArchiveEntryValidator::class)->validate([$entry], archiveBudget());
})->with([
    'entry bytes' => [archiveEntry('file', size: 11)],
    'zero compressed' => [archiveEntry('file', size: 1, compressed: 0)],
    'ratio' => [archiveEntry('file', size: 4, compressed: 1)],
])->throws(ArchiveValidationException::class);

test('просроченный archive deadline не запускает новый внешний процесс', function (): void {
    Process::fake();

    expect(fn () => app(ArchiveExtractor::class)->listEntries(
        archivePath: '/tmp/not-read.7z',
        format: '7z',
        deadlineAt: microtime(true) - 1,
    ))->toThrow(OperationBudgetExceeded::class);

    Process::assertNothingRan();
});

test('разрешает литеральные квадратные скобки в именах записей архива', function (): void {
    $budget = new ArchiveBudget(maxDepth: 3, maxEntries: 5, maxEntryBytes: 1024, maxTotalBytes: 2048, maxCompressionRatio: 10, maxPathLength: 240);
    $entries = app(ArchiveEntryValidator::class)->validate([
        archiveEntry('ЛСР [ред. 2].xlsx'),
        archiveEntry('Раздел 1/[ab].pdf'),
    ], $budget);

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->path)->toBe('ЛСР [ред. 2].xlsx')
        ->and($entries[1]->path)->toBe('Раздел 1/[ab].pdf');
});

test('solid 7z member без собственного Packed Size не считается zero-byte metadata', function (): void {
    $validator = app(ArchiveEntryValidator::class);
    $entries = [
        archiveEntry('first.txt', size: 4, compressed: 2),
        archiveEntry('second.txt', size: 4, compressed: null),
    ];
    $budget = archiveBudget();
    $validated = $validator->validate($entries, $budget, archiveSizeBytes: 3);

    expect($validated)->toHaveCount(2)
        ->and($validated[1]->compressedSize)->toBeNull()
        ->and(fn () => $validator->validate($entries, $budget))->toThrow(ArchiveValidationException::class, 'физический размер архива')
        ->and(fn () => $validator->validate($entries, $budget, archiveSizeBytes: 2))->toThrow(ArchiveValidationException::class, 'суммарный коэффициент сжатия');
});

test('реальные solid 7z, non-solid 7z и zip проходят listing, validation и bounded extraction', function (string $format, array $options): void {
    $workspace = PipelineTemporaryFile::createDirectory(prefix: 'archive_contract_');

    try {
        file_put_contents($workspace.'/first.bin', random_bytes(4096));
        file_put_contents($workspace.'/second.bin', random_bytes(4096));
        $archive = $workspace."/sample.{$format}";
        $binary = (string) config('ai.tools.sevenzip_bin');
        $result = Process::path($workspace)->run([
            $binary,
            'a',
            "-t{$format}",
            ...$options,
            $archive,
            'first.bin',
            'second.bin',
        ]);

        expect($result->successful())->toBeTrue($result->errorOutput());

        $extractor = app(ArchiveExtractor::class);
        $budget = new ArchiveBudget(
            maxDepth: 2,
            maxEntries: 10,
            maxEntryBytes: 8192,
            maxTotalBytes: 16384,
            maxCompressionRatio: 100,
            maxPathLength: 100,
        );
        $entries = app(ArchiveEntryValidator::class)->validate(
            $extractor->listEntries(archivePath: $archive, format: $format),
            $budget,
            archiveSizeBytes: filesize($archive),
        );
        $files = array_values(array_filter($entries, fn (ArchiveEntry $entry): bool => ! $entry->isDirectory));
        $totalBytes = 0;

        foreach ($files as $index => $entry) {
            $extractor->extractEntry(
                archivePath: $archive,
                format: $format,
                entry: $entry,
                targetPath: $workspace."/out-{$index}.bin",
                budget: $budget,
                totalBytes: $totalBytes,
            );
        }

        expect($files)->toHaveCount(2)
            ->and($totalBytes)->toBe(8192);
    } finally {
        File::deleteDirectory($workspace);
    }
})->with([
    'solid 7z' => ['7z', ['-ms=on']],
    'non-solid 7z' => ['7z', ['-ms=off']],
    'zip' => ['zip', []],
]);

test('ZipArchiveAdapter отклоняет ZIP с numFiles > maxEntries до перечисления записей', function (): void {
    $zipPath = PipelineTemporaryFile::create(prefix: 'zip_max_entries_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        foreach (['a.txt', 'b.txt', 'c.txt', 'secret.txt'] as $name) {
            expect($zip->addFromString($name, 'ok'))->toBeTrue();
        }
        expect($zip->setEncryptionName('secret.txt', ZipArchive::EM_AES_256, 'pw'))->toBeTrue()
            ->and($zip->close())->toBeTrue();

        $adapter = new ZipArchiveAdapter;
        expect(fn () => $adapter->listEntries($zipPath, maxEntries: 3))
            ->toThrow(ArchiveValidationException::class, 'превышен лимит числа записей архива');

        // Confirm within budget still enumerates all 4 entries including the encrypted flag.
        expect($adapter->listEntries($zipPath, maxEntries: 4))->toHaveCount(4);
    } finally {
        @unlink($zipPath);
    }
});

test('CP866 сср.xls, Win-1251 «Смета» — [ред. 2].xlsx, ZIP UTF-8 bit 11 и Info-ZIP 0x7075 декодируются корректно', function (): void {
    $adapter = new ZipArchiveAdapter;

    // 1. Short CP866 name "сср.xls" with DOS/OEM creator OS decodes cleanly without colliding into Win-1251 "бба.xls".
    $cp866Short = iconv('UTF-8', 'CP866', 'сср.xls');
    expect($cp866Short)->toBeString();
    $cp866DosZip = PipelineTemporaryFile::create(prefix: 'cp866_dos_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($cp866DosZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue()
            ->and($zip->addFromString($cp866Short, 'cp866-short'))->toBeTrue()
            ->and($zip->setExternalAttributesName($cp866Short, ZipArchive::OPSYS_DOS, 0x20))->toBeTrue()
            ->and($zip->close())->toBeTrue();

        // Force version_made_by upper byte = OPSYS_DOS (0) in the central directory header as DOS PKZIP does.
        $bytes = (string) file_get_contents($cp866DosZip);
        $cdPos = strpos($bytes, "PK\x01\x02");
        expect($cdPos)->toBeInt();
        $bytes[$cdPos + 5] = "\x00";
        file_put_contents($cp866DosZip, $bytes);

        $listed = $adapter->listEntries($cp866DosZip);
        expect($listed)->toHaveCount(1)->and($listed[0]->path)->toBe('сср.xls');
    } finally {
        @unlink($cp866DosZip);
    }

    // 2. Archive-level voting favours CP866 for "сср.xls" even without OPSYS_DOS when paired with clear CP866 entries.
    $cp866Long = iconv('UTF-8', 'CP866', 'Локальная смета №1.txt');
    expect($cp866Long)->toBeString();
    $cp866VotedZip = PipelineTemporaryFile::create(prefix: 'cp866_vote_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($cp866VotedZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue()
            ->and($zip->addFromString($cp866Short, 'cp866-short'))->toBeTrue()
            ->and($zip->addFromString($cp866Long, 'cp866-long'))->toBeTrue()
            ->and($zip->close())->toBeTrue();

        $paths = array_map(static fn (ArchiveEntry $e): string => $e->path, $adapter->listEntries($cp866VotedZip));
        expect($paths)->toBe(['сср.xls', 'Локальная смета №1.txt']);
    } finally {
        @unlink($cp866VotedZip);
    }

    // 3. Win-1251 "«Смета» — [ред. 2].xlsx" still decodes cleanly even when DOS/OEM creator OS is set.
    $win1251Name = iconv('UTF-8', 'Windows-1251', '«Смета» — [ред. 2].xlsx');
    expect($win1251Name)->toBeString();
    $winZip = PipelineTemporaryFile::create(prefix: 'win1251_dos_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($winZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue()
            ->and($zip->addFromString($win1251Name, 'win1251'))->toBeTrue()
            ->and($zip->close())->toBeTrue();

        $bytes = (string) file_get_contents($winZip);
        $cdPos = strpos($bytes, "PK\x01\x02");
        expect($cdPos)->toBeInt();
        $bytes[$cdPos + 5] = "\x00";
        file_put_contents($winZip, $bytes);

        $listed = $adapter->listEntries($winZip);
        expect($listed)->toHaveCount(1)->and($listed[0]->path)->toBe('«Смета» — [ред. 2].xlsx');
    } finally {
        @unlink($winZip);
    }

    // 4. Authoritative UTF-8 bit 11 and Info-ZIP Unicode Path extra field (0x7075).
    $utf8Bit11Zip = PipelineTemporaryFile::create(prefix: 'utf8_bit11_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($utf8Bit11Zip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue()
            ->and($zip->addFromString('Сметы/«Смета» — [ред. 2].xlsx', 'utf8'))->toBeTrue()
            ->and($zip->close())->toBeTrue();
        expect($adapter->listEntries($utf8Bit11Zip)[0]->path)->toBe('Сметы/«Смета» — [ред. 2].xlsx');
    } finally {
        @unlink($utf8Bit11Zip);
    }

    // Build a minimal ZIP with legacy ASCII raw name "fallback.txt" and Info-ZIP 0x7075 extra field carrying "«Юникод» — тест.xlsx".
    $infoZipPath = PipelineTemporaryFile::create(prefix: 'infozip_7075_', extension: 'zip');
    try {
        $legacyRaw = 'fallback.txt';
        $unicodeTarget = '«Юникод» — тест.xlsx';
        $extra7075 = pack('vvCV', 0x7075, 5 + strlen($unicodeTarget), 1, crc32($legacyRaw)).$unicodeTarget;
        $localHeader = pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 0, 0, 0, 0, 0, 0, strlen($legacyRaw), 0).$legacyRaw;
        $cdOffset = strlen($localHeader);
        $cdHeader = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50, 0x031E, 20, 0, 0, 0, 0, 0, 0, 0,
            strlen($legacyRaw), strlen($extra7075), 0, 0, 0, 0, 0,
        ).$legacyRaw.$extra7075;
        $eocd = pack('VvvvvVVv', 0x06054B50, 0, 0, 1, 1, strlen($cdHeader), $cdOffset, 0);
        file_put_contents($infoZipPath, $localHeader.$cdHeader.$eocd);

        expect($adapter->listEntries($infoZipPath)[0]->path)->toBe($unicodeTarget);
    } finally {
        @unlink($infoZipPath);
    }
});

test('сообщает типизированную причину отказа, а не только текст', /** @param list<ArchiveEntry> $entries */ function (array $entries, ArchiveViolation $violation, UnprocessableReason $reason): void {
    $caught = null;
    try {
        app(ArchiveEntryValidator::class)->validate($entries, archiveBudget());
    } catch (ArchiveValidationException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(ArchiveValidationException::class)
        ->and($caught?->violation)->toBe($violation)
        ->and($caught?->violation->unprocessableReason())->toBe($reason);
})->with([
    'path traversal' => [[archiveEntry('../etc/passwd')], ArchiveViolation::UnsafePath, UnprocessableReason::UnreadableFormat],
    'case-fold collision' => [[archiveEntry('A.txt'), archiveEntry('a.txt')], ArchiveViolation::UnsafePath, UnprocessableReason::UnreadableFormat],
    'symlink' => [[archiveEntry('link', type: 'symlink')], ArchiveViolation::SpecialEntry, UnprocessableReason::UnreadableFormat],
    'negative size' => [[archiveEntry('a.txt', size: -1)], ArchiveViolation::CorruptMetadata, UnprocessableReason::UnreadableFormat],
    'zero packed size' => [[archiveEntry('a.txt', size: 5, compressed: 0)], ArchiveViolation::CorruptMetadata, UnprocessableReason::UnreadableFormat],
    'too many entries' => [[archiveEntry('a'), archiveEntry('b'), archiveEntry('c')], ArchiveViolation::ResourceLimit, UnprocessableReason::ZipBomb],
    'compression ratio' => [[archiveEntry('a.txt', size: 10, compressed: 1)], ArchiveViolation::ResourceLimit, UnprocessableReason::ZipBomb],
    'solid unknown packed size' => [[new ArchiveEntry('a.txt', declaredSize: 5, compressedSize: null, compressionBlock: 0)], ArchiveViolation::CorruptMetadata, UnprocessableReason::UnreadableFormat],
    'solid compression ratio' => [[new ArchiveEntry('a.txt', declaredSize: 10, compressedSize: 1, compressionBlock: 0)], ArchiveViolation::ResourceLimit, UnprocessableReason::ZipBomb],
]);

test('отсутствующий физический размер для записи без Packed Size даёт CorruptMetadata', function (): void {
    $caught = null;
    try {
        app(ArchiveEntryValidator::class)->validate([archiveEntry('solid.txt', size: 4, compressed: null)], archiveBudget());
    } catch (ArchiveValidationException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(ArchiveValidationException::class)
        ->and($caught?->violation)->toBe(ArchiveViolation::CorruptMetadata);
});
