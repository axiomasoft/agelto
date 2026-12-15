<?php

declare(strict_types=1);

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryPath;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;

function makeArchiveBudget(
    int $maxDepth = 3,
    int $maxEntries = 10,
    int $maxEntryBytes = 100,
    int $maxTotalBytes = 200,
    int $maxCompressionRatio = 5,
    int $maxPathLength = 40,
): ArchiveBudget {
    return new ArchiveBudget(
        maxDepth: $maxDepth,
        maxEntries: $maxEntries,
        maxEntryBytes: $maxEntryBytes,
        maxTotalBytes: $maxTotalBytes,
        maxCompressionRatio: $maxCompressionRatio,
        maxPathLength: $maxPathLength,
    );
}

function makeArchiveEntry(
    string $path = 'file.txt',
    int $declaredSize = 10,
    ?int $compressedSize = 5,
    bool $isDirectory = false,
    bool $isEncrypted = false,
    string $type = 'file',
    ?int $compressionBlock = null,
    ?string $rawPath = null,
    ?int $entryIndex = null,
): ArchiveEntry {
    return new ArchiveEntry(
        path: $path,
        declaredSize: $declaredSize,
        compressedSize: $compressedSize,
        isDirectory: $isDirectory,
        isEncrypted: $isEncrypted,
        type: $type,
        compressionBlock: $compressionBlock,
        rawPath: $rawPath,
        entryIndex: $entryIndex,
    );
}

function expectArchiveViolation(Closure $callback, ArchiveViolation $expectedViolation): ArchiveValidationException
{
    $caught = null;
    try {
        $callback();
    } catch (ArchiveValidationException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(ArchiveValidationException::class)
        ->and($caught?->violation)->toBe($expectedViolation);

    assert($caught instanceof ArchiveValidationException);

    return $caught;
}

// ============================================================================
// ArchiveEntryPath::normalize()
// ============================================================================

test('ArchiveEntryPath::normalize нормализует допустимые пути и граничную длину', function (string $input, int $maxLength, string $expected): void {
    expect(ArchiveEntryPath::normalize($input, $maxLength))->toBe($expected);
})->with([
    'simple file' => ['file.txt', 20, 'file.txt'],
    'nested backslashes' => ['dir\\sub\\file.txt', 20, 'dir/sub/file.txt'],
    'trailing slash' => ['dir/', 10, 'dir'],
    'trailing backslash' => ['dir\\', 10, 'dir'],
    'space and tilde allowed' => ["my dir/a~b\x7e.txt", 20, "my dir/a~b\x7e.txt"],
    'dot inside filename and dotfile' => ['.hidden/a..b.txt', 20, '.hidden/a..b.txt'],
    'hyphen or at not at start' => ['a-b/@c.txt', 20, 'a-b/@c.txt'],
    'colon not at start and non-letter drive' => ['1:/a/b:c', 20, '1:/a/b:c'],
    'exact maxPathLength' => [str_repeat('a', 12), 12, str_repeat('a', 12)],
    'trailing slash removed before maxPathLength check' => [str_repeat('a', 12).'/', 12, str_repeat('a', 12)],
    'utf8 exact byte boundary' => ['аа', 4, 'аа'],
]);

test('ArchiveEntryPath::normalize отклоняет небезопасные пути с ArchiveViolation::UnsafePath', function (string $input, int $maxLength): void {
    expectArchiveViolation(
        fn (): string => ArchiveEntryPath::normalize($input, $maxLength),
        ArchiveViolation::UnsafePath,
    );
})->with([
    'empty string' => ['', 40],
    'single slash' => ['/', 40],
    'single backslash' => ['\\', 40],
    'leading slash' => ['/etc/passwd', 40],
    'leading backslash' => ['\\etc\\passwd', 40],
    'double slash' => ['a//b.txt', 40],
    'trailing double slash' => ['dir//', 40],
    'single dot' => ['.', 40],
    'leading dot segment' => ['./file.txt', 40],
    'middle dot segment' => ['a/./b.txt', 40],
    'trailing dot segment' => ['a/.', 40],
    'dot dot' => ['..', 40],
    'leading dot dot' => ['../a.txt', 40],
    'middle dot dot' => ['a/../b.txt', 40],
    'trailing dot dot' => ['a/..', 40],
    'nul byte' => ["a\x00b.txt", 40],
    'ctrl 0x01' => ["a\x01b.txt", 40],
    'newline' => ["a\nb.txt", 40],
    'ctrl 0x1f' => ["a\x1fb.txt", 40],
    'del 0x7f' => ["a\x7fb.txt", 40],
    'wildcard star' => ['a/*.txt', 40],
    'wildcard question' => ['a/?.txt', 40],
    'leading hyphen' => ['-rf', 40],
    'leading at' => ['@list.txt', 40],
    'windows drive upper' => ['C:/file.txt', 40],
    'windows drive lower' => ['z:file.txt', 40],
    'windows drive backslash' => ['D:\\file.txt', 40],
    'maxPathLength + 1 ascii' => [str_repeat('a', 13), 12],
    'utf8 strlen exceeds byte limit even when mb_strlen fits' => ['ааa', 4],
]);

// ============================================================================
// ArchiveEntryValidator::validate() — пустой архив, DTO-поля и базовые границы
// ============================================================================

test('ArchiveEntryValidator возвращает пустой список для пустого архива при null и 0 байтах', function (): void {
    $validator = new ArchiveEntryValidator;
    $budget = makeArchiveBudget();

    expect($validator->validate([], $budget, null))->toBe([])
        ->and($validator->validate([], $budget, 0))->toBe([]);
});

test('ArchiveEntryValidator отклоняет отрицательный archiveSizeBytes как CorruptMetadata', function (): void {
    $validator = new ArchiveEntryValidator;

    expectArchiveViolation(
        fn (): array => $validator->validate([], makeArchiveBudget(), -1),
        ArchiveViolation::CorruptMetadata,
    );
});

test('ArchiveEntryValidator сохраняет все поля ArchiveEntry DTO и нормализованный путь', function (): void {
    $validator = new ArchiveEntryValidator;
    $budget = makeArchiveBudget(maxEntries: 5, maxEntryBytes: 50, maxTotalBytes: 100, maxCompressionRatio: 5);

    $entries = [
        makeArchiveEntry(
            path: 'docs\\',
            declaredSize: 0,
            compressedSize: 0,
            isDirectory: true,
            isEncrypted: false,
            type: 'directory',
            compressionBlock: null,
            rawPath: 'docs\\',
            entryIndex: 0,
        ),
        makeArchiveEntry(
            path: 'docs\\report.pdf',
            declaredSize: 25,
            compressedSize: 5,
            isDirectory: false,
            isEncrypted: false,
            type: 'file',
            compressionBlock: null,
            rawPath: 'docs\\report.pdf',
            entryIndex: 1,
        ),
        makeArchiveEntry(
            path: "отч\u{0435}\u{0308}т.txt",
            declaredSize: 10,
            compressedSize: 2,
            isDirectory: false,
            isEncrypted: false,
            type: 'file',
            compressionBlock: 0,
            rawPath: 'raw-nfd',
            entryIndex: 2,
        ),
    ];

    $result = $validator->validate($entries, $budget, archiveSizeBytes: 10);

    expect($result)->toHaveCount(3)
        ->and($result[0]->path)->toBe('docs')
        ->and($result[0]->declaredSize)->toBe(0)
        ->and($result[0]->compressedSize)->toBe(0)
        ->and($result[0]->isDirectory)->toBeTrue()
        ->and($result[0]->isEncrypted)->toBeFalse()
        ->and($result[0]->type)->toBe('directory')
        ->and($result[0]->compressionBlock)->toBeNull()
        ->and($result[0]->rawPath)->toBe('docs\\')
        ->and($result[0]->entryIndex)->toBe(0)
        ->and($result[1]->path)->toBe('docs/report.pdf')
        ->and($result[1]->declaredSize)->toBe(25)
        ->and($result[1]->compressedSize)->toBe(5)
        ->and($result[1]->isDirectory)->toBeFalse()
        ->and($result[1]->isEncrypted)->toBeFalse()
        ->and($result[1]->type)->toBe('file')
        ->and($result[1]->compressionBlock)->toBeNull()
        ->and($result[1]->rawPath)->toBe('docs\\report.pdf')
        ->and($result[1]->entryIndex)->toBe(1)
        ->and($result[2]->path)->toBe("отч\u{0435}\u{0308}т.txt")
        ->and($result[2]->declaredSize)->toBe(10)
        ->and($result[2]->compressedSize)->toBe(2)
        ->and($result[2]->compressionBlock)->toBe(0)
        ->and($result[2]->rawPath)->toBe('raw-nfd')
        ->and($result[2]->entryIndex)->toBe(2);
});

// ============================================================================
// Коллизии путей (NFC/NFD, UTF-8 регистр, trailing slash)
// ============================================================================

test('ArchiveEntryValidator отклоняет NFC/NFD, UTF-8 case-insensitive и directory slash коллизии как UnsafePath', function (array $paths): void {
    $validator = new ArchiveEntryValidator;
    $entries = array_map(
        static fn (string $path): ArchiveEntry => makeArchiveEntry(path: $path, declaredSize: 1, compressedSize: 1),
        $paths,
    );

    expectArchiveViolation(
        fn (): array => $validator->validate($entries, makeArchiveBudget()),
        ArchiveViolation::UnsafePath,
    );
})->with([
    'ascii case collision' => [['Report.txt', 'report.txt']],
    'utf8 cyrillic case collision' => [['Смета.xlsx', 'смета.xlsx']],
    'nfc vs nfd collision' => [["отч\u{0451}т.txt", "отч\u{0435}\u{0308}т.txt"]],
    'nfc uppercase vs nfd lowercase collision' => [["ОТЧ\u{0401}Т.TXT", "отч\u{0435}\u{0308}т.txt"]],
    'directory trailing slash vs plain name' => [['folder/', 'folder']],
]);

// ============================================================================
// Шифрование, special entry, отрицательные размеры
// ============================================================================

test('ArchiveEntryValidator выбрасывает ArchivePasswordProtectedException для зашифрованной записи', function (): void {
    $validator = new ArchiveEntryValidator;

    expect(fn (): array => $validator->validate([
        makeArchiveEntry(path: 'secret.txt', isEncrypted: true),
    ], makeArchiveBudget()))->toThrow(ArchivePasswordProtectedException::class);
});

test('ArchiveEntryValidator отклоняет special entry с типом отличным от file и directory', function (string $type): void {
    $validator = new ArchiveEntryValidator;

    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'link', declaredSize: 0, compressedSize: 0, type: $type),
        ], makeArchiveBudget()),
        ArchiveViolation::SpecialEntry,
    );
})->with(['symlink', 'fifo', 'char', '']);

test('ArchiveEntryValidator отклоняет отрицательные declaredSize и compressedSize как CorruptMetadata', function (int $declaredSize, ?int $compressedSize): void {
    $validator = new ArchiveEntryValidator;

    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'bad.bin', declaredSize: $declaredSize, compressedSize: $compressedSize),
        ], makeArchiveBudget()),
        ArchiveViolation::CorruptMetadata,
    );
})->with([
    'negative declaredSize' => [-1, 1],
    'negative compressedSize' => [1, -1],
    'zero declared and negative compressed' => [0, -1],
]);

// ============================================================================
// Лимиты maxEntries, maxEntryBytes, maxTotalBytes, ratio обычных записей
// ============================================================================

test('ArchiveEntryValidator проверяет точные границы maxEntries, maxEntryBytes и maxTotalBytes', function (): void {
    $validator = new ArchiveEntryValidator;
    $budget = makeArchiveBudget(maxEntries: 2, maxEntryBytes: 10, maxTotalBytes: 15, maxCompressionRatio: 5);

    $atLimits = $validator->validate([
        makeArchiveEntry(path: 'a.txt', declaredSize: 10, compressedSize: 2),
        makeArchiveEntry(path: 'b.txt', declaredSize: 5, compressedSize: 1),
    ], $budget);
    expect($atLimits)->toHaveCount(2);

    // count === maxEntries + 1
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'a.txt', declaredSize: 1, compressedSize: 1),
            makeArchiveEntry(path: 'b.txt', declaredSize: 1, compressedSize: 1),
            makeArchiveEntry(path: 'c.txt', declaredSize: 1, compressedSize: 1),
        ], $budget),
        ArchiveViolation::ResourceLimit,
    );

    // declaredSize === maxEntryBytes + 1
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'big.txt', declaredSize: 11, compressedSize: 5),
        ], $budget),
        ArchiveViolation::ResourceLimit,
    );

    // totalBytes === maxTotalBytes + 1
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'a.txt', declaredSize: 10, compressedSize: 2),
            makeArchiveEntry(path: 'b.txt', declaredSize: 6, compressedSize: 2),
        ], $budget),
        ArchiveViolation::ResourceLimit,
    );
});

test('ArchiveEntryValidator проверяет ratio и null/zero compressedSize у обычных записей', function (): void {
    $validator = new ArchiveEntryValidator;
    $budget = makeArchiveBudget(maxEntries: 5, maxEntryBytes: 100, maxTotalBytes: 200, maxCompressionRatio: 4);

    // declaredSize === 0 не вызывает ошибку при compressedSize === 0 или null (и не помечает hasUnknownCompressedSize)
    $zeroAndNormal = $validator->validate([
        makeArchiveEntry(path: 'empty-zero.txt', declaredSize: 0, compressedSize: 0),
        makeArchiveEntry(path: 'empty-null.txt', declaredSize: 0, compressedSize: null),
        makeArchiveEntry(path: 'exact-ratio.txt', declaredSize: 20, compressedSize: 5),
    ], $budget, archiveSizeBytes: null);
    expect($zeroAndNormal)->toHaveCount(3);

    // declaredSize > 0 при compressedSize === 0 -> CorruptMetadata (даже при заданном archiveSizeBytes)
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'zero-packed.txt', declaredSize: 1, compressedSize: 0),
        ], $budget, archiveSizeBytes: 10),
        ArchiveViolation::CorruptMetadata,
    );

    // declaredSize > 0, compressedSize === null, archiveSizeBytes === null -> CorruptMetadata
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'no-size.txt', declaredSize: 4, compressedSize: null),
        ], $budget, archiveSizeBytes: null),
        ArchiveViolation::CorruptMetadata,
    );

    // declaredSize > 0, compressedSize === null, archiveSizeBytes === 0 -> CorruptMetadata
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'zero-archive.txt', declaredSize: 4, compressedSize: null),
        ], $budget, archiveSizeBytes: 0),
        ArchiveViolation::CorruptMetadata,
    );

    // declaredSize / compressedSize > maxCompressionRatio -> ResourceLimit
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'bomb.txt', declaredSize: 21, compressedSize: 5),
        ], $budget),
        ArchiveViolation::ResourceLimit,
    );

    // declaredSize / archiveSizeBytes === maxCompressionRatio (ok) vs > maxCompressionRatio (ResourceLimit)
    expect($validator->validate([
        makeArchiveEntry(path: 'solid-member.txt', declaredSize: 20, compressedSize: null),
    ], $budget, archiveSizeBytes: 5))->toHaveCount(1);

    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'solid-bomb.txt', declaredSize: 21, compressedSize: null),
        ], $budget, archiveSizeBytes: 5),
        ArchiveViolation::ResourceLimit,
    );
});

// ============================================================================
// Solid-блоки (compressionBlock !== null)
// ============================================================================

test('ArchiveEntryValidator валидирует solid-блоки: packed size, нулевые размеры, границы ratio и суммирование блоков', function (): void {
    $validator = new ArchiveEntryValidator;
    $budget = makeArchiveBudget(maxEntries: 10, maxEntryBytes: 100, maxTotalBytes: 200, maxCompressionRatio: 4);

    // Два solid-блока + обычная запись; порядок packed size: в block 0 сначала packed, потом null; в block 1 сначала null, потом packed;
    // block 2 с expanded === 0 и packed === 0 допустим.
    $ok = $validator->validate([
        makeArchiveEntry(path: 'b0-first.txt', declaredSize: 12, compressedSize: 5, compressionBlock: 0),
        makeArchiveEntry(path: 'b0-second.txt', declaredSize: 8, compressedSize: null, compressionBlock: 0),
        makeArchiveEntry(path: 'b1-first.txt', declaredSize: 6, compressedSize: null, compressionBlock: 1),
        makeArchiveEntry(path: 'b1-second.txt', declaredSize: 6, compressedSize: 3, compressionBlock: 1),
        makeArchiveEntry(path: 'b2-empty.txt', declaredSize: 0, compressedSize: null, compressionBlock: 2),
        makeArchiveEntry(path: 'regular.txt', declaredSize: 8, compressedSize: 2, compressionBlock: null),
    ], $budget, archiveSizeBytes: 10);
    // block0: 20/5 = 4 (== max), block1: 12/3 = 4 (== max), total: 40 / min(10, 10) = 4 (== max)
    expect($ok)->toHaveCount(6);

    // Суммирование knownCompressedBytes из нескольких solid-блоков и обычных записей:
    // Если block 0 packed=2, block 1 packed=2, regular compressed=1 -> knownCompressedBytes=5 -> total=20 -> 20/5=4 (ok),
    // а при total=21 -> 21/5=4.2 > 4 -> ResourceLimit.
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'b0.txt', declaredSize: 8, compressedSize: 2, compressionBlock: 0),
            makeArchiveEntry(path: 'b1.txt', declaredSize: 8, compressedSize: 2, compressionBlock: 1),
            makeArchiveEntry(path: 'reg.txt', declaredSize: 5, compressedSize: 1, compressionBlock: null),
        ], $budget),
        ArchiveViolation::ResourceLimit,
    );

    // Дублирующийся packed size в одном solid-блоке -> CorruptMetadata
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 's1.txt', declaredSize: 4, compressedSize: 2, compressionBlock: 0),
            makeArchiveEntry(path: 's2.txt', declaredSize: 4, compressedSize: 2, compressionBlock: 0),
        ], $budget),
        ArchiveViolation::CorruptMetadata,
    );

    // Дублирующийся packed size даже когда второй равен 0 -> CorruptMetadata
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 's1.txt', declaredSize: 4, compressedSize: 2, compressionBlock: 0),
            makeArchiveEntry(path: 's2.txt', declaredSize: 0, compressedSize: 0, compressionBlock: 0),
        ], $budget),
        ArchiveViolation::CorruptMetadata,
    );

    // packed === 0 (или null) при expanded > 0 -> CorruptMetadata
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 's1.txt', declaredSize: 4, compressedSize: 0, compressionBlock: 0),
        ], $budget),
        ArchiveViolation::CorruptMetadata,
    );
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 's1.txt', declaredSize: 4, compressedSize: null, compressionBlock: 0),
        ], $budget, archiveSizeBytes: 100),
        ArchiveViolation::CorruptMetadata,
    );

    // declaredSize === 1 в solid-блоке с packed === null (убивает expanded => -1 и expanded > 1)
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 's1.txt', declaredSize: 1, compressedSize: null, compressionBlock: 0),
            makeArchiveEntry(path: 'reg.txt', declaredSize: 1, compressedSize: 1, compressionBlock: null),
        ], $budget, archiveSizeBytes: 10),
        ArchiveViolation::CorruptMetadata,
    );

    // Ratio solid-блока > maxCompressionRatio -> ResourceLimit (даже если archiveSizeBytes большой)
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 's1.txt', declaredSize: 5, compressedSize: 2, compressionBlock: 0),
            makeArchiveEntry(path: 's2.txt', declaredSize: 4, compressedSize: null, compressionBlock: 0),
        ], $budget, archiveSizeBytes: 100),
        ArchiveViolation::ResourceLimit,
    );
});

// ============================================================================
// hasUnknownCompressedSize и итоговый denominator
// ============================================================================

test('ArchiveEntryValidator корректно выбирает denominator при hasUnknownCompressedSize true и false', function (): void {
    $validator = new ArchiveEntryValidator;
    $budget = makeArchiveBudget(maxEntries: 10, maxEntryBytes: 100, maxTotalBytes: 200, maxCompressionRatio: 3);

    // hasUnknownCompressedSize = true (первая запись с compressedSize=null, вторая с известным compressedSize):
    // knownCompressedBytes = 4, totalBytes = 12, archiveSizeBytes = 3 => denominator должен быть archiveSizeBytes (3), 12/3 = 4 > 3 -> ResourceLimit
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'unknown.txt', declaredSize: 6, compressedSize: null),
            makeArchiveEntry(path: 'known.txt', declaredSize: 6, compressedSize: 4),
        ], $budget, archiveSizeBytes: 3),
        ArchiveViolation::ResourceLimit,
    );

    // Обратный случай для hasUnknownCompressedSize = true: knownCompressedBytes меньше, чем archiveSizeBytes:
    // knownCompressedBytes = 2, totalBytes = 12, archiveSizeBytes = 4 => denominator = archiveSizeBytes = 4, 12/4 = 3 <= 3 -> ok!
    expect($validator->validate([
        makeArchiveEntry(path: 'unknown.txt', declaredSize: 6, compressedSize: null),
        makeArchiveEntry(path: 'known.txt', declaredSize: 6, compressedSize: 2),
    ], $budget, archiveSizeBytes: 4))->toHaveCount(2);

    // hasUnknownCompressedSize = false -> denominator = min(knownCompressedBytes, archiveSizeBytes):
    // 1) archiveSizeBytes < knownCompressedBytes: known=10, archive=3, total=10 => 10/3 > 3 -> ResourceLimit
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'a.txt', declaredSize: 10, compressedSize: 10),
        ], $budget, archiveSizeBytes: 3),
        ArchiveViolation::ResourceLimit,
    );

    // 2) knownCompressedBytes < archiveSizeBytes: known=3, archive=10, total=10 => each entry 10/3 > 3? Use 2 entries 5/2=2.5 (<=3) + 5/2=2.5 (<=3), wait: known=4, total=13 -> 13/4=3.25 > 3, while 13/10=1.3 <= 3
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'a.txt', declaredSize: 6, compressedSize: 2),
            makeArchiveEntry(path: 'b.txt', declaredSize: 7, compressedSize: 2),
        ], $budget, archiveSizeBytes: 10),
        ArchiveViolation::ResourceLimit,
    );

    // 3) archiveSizeBytes === 0 при totalBytes === 1 и knownCompressedBytes === 1 -> totalBytes > 0 проверяется, denominator = 0 -> ResourceLimit
    expectArchiveViolation(
        fn (): array => $validator->validate([
            makeArchiveEntry(path: 'a.txt', declaredSize: 1, compressedSize: 1),
        ], $budget, archiveSizeBytes: 0),
        ArchiveViolation::ResourceLimit,
    );

    // 4) denominator === 1 при totalBytes === 1 -> <= 0 не срабатывает, 1/1 <= 3 -> ok!
    expect($validator->validate([
        makeArchiveEntry(path: 'a.txt', declaredSize: 1, compressedSize: 1),
    ], $budget, archiveSizeBytes: 1))->toHaveCount(1);

    // 5) archiveSizeBytes === null при hasUnknownCompressedSize = false -> denominator = knownCompressedBytes
    expect($validator->validate([
        makeArchiveEntry(path: 'a.txt', declaredSize: 6, compressedSize: 2),
        makeArchiveEntry(path: 'b.txt', declaredSize: 6, compressedSize: 2),
    ], $budget, archiveSizeBytes: null))->toHaveCount(2);
});
