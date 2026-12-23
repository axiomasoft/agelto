<?php

declare(strict_types=1);

use App\Services\Procurement\Intelligence\Ir\OfficeImageReader;

test('встроенные изображения читаются по содержимому и адресу с ограничением числа, ссылки остаются в описи', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'media-');
    try {
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        $zip->addFromString('xl/externalLinks/link1.xml', 'https://example.invalid');
        $zip->addFromString('xl/embeddings/object.bin', $bytes);
        for ($i = 0; $i < 17; $i++) {
            $zip->addFromString("xl/media/picture$i.bin", $bytes);
        }
        $zip->close();
        $members = iterator_to_array((new OfficeImageReader)->members($path, 'xlsx'));
        expect($members)->toHaveCount(19)
            ->and($members[0])->toBe(['status' => 'externallinks'])
            ->and($members[1])->toBe(['status' => 'embeddings'])
            ->and($members[2])->toBe(['status' => 'image', 'sha' => hash('sha256', $bytes), 'data' => $bytes, 'ext' => 'png'])
            ->and($members[18])->toBe(['status' => 'limit']);
    } finally {
        unlink($path);
    }
});
