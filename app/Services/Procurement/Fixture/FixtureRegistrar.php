<?php

declare(strict_types=1);

namespace App\Services\Procurement\Fixture;

use App\Dto\Procurement\Fixture\FixtureManifestEntry;
use App\Repositories\Procurement\Ai\FixtureStoreRepository;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Exceptions\CannotCreateData;
use Throwable;

/**
 * Импорт одной записи манифеста в storage и prc_ai_fixtures. Идемпотентность по sha256;
 * отказ записи не прерывает обработку остальных элементов партии.
 */
final readonly class FixtureRegistrar
{
    public function __construct(private FixtureStoreRepository $fixtures) {}

    /**
     * @param  array<string, mixed>  $entryJson
     * @return list<string>
     */
    public function import(array $entryJson, int $index, string $disk, string $sourceDir, bool $dryRun): array
    {
        try {
            $entry = FixtureManifestEntry::validateAndCreate($entryJson);
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors[] = "fixtures.{$index}.{$field}: ".$this->joinMessages($messages);
            }

            return $errors;
        } catch (CannotCreateData $e) {
            return ["fixtures.{$index}: {$e->getMessage()}"];
        }

        $source = null;
        $storage = Storage::disk($disk);
        if ($storage->exists($entry->storage_path)) {
            $existingHash = CorpusSource::storedHash($storage, $entry->storage_path);
            if ($existingHash === null) {
                return ["fixtures.{$index}.storage_path: существующий файл недоступен для чтения"];
            }

            if ($existingHash !== $entry->sha256) {
                return ["fixtures.{$index}.sha256: файл на диске уже существует с другим содержимым (sha256 разошёлся — перезапись без ведома оператора запрещена)"];
            }
        } else {
            try {
                $source = CorpusSource::open($sourceDir, $entry->source_path ?? '', $entry->size_bytes, $entry->sha256);
            } catch (Throwable $e) {
                return ["fixtures.{$index}.source_path: ".$e->getMessage()];
            }
            if ($source === null) {
                return ["fixtures.{$index}.source_path: файл-источник не найден ({$sourceDir}/{$entry->source_path})"];
            }

            $sourcePath = $source->path;
            $actualHash = hash_file('sha256', $sourcePath);
            $actualSize = filesize($sourcePath);

            if ($actualHash !== $entry->sha256) {
                return ["fixtures.{$index}.sha256: не совпадает с файлом-источником ({$sourcePath})"];
            }

            if ($actualSize !== $entry->size_bytes) {
                return ["fixtures.{$index}.size_bytes: не совпадает с файлом-источником ({$sourcePath})"];
            }
        }

        if ($dryRun) {
            return [];
        }

        return $this->fixtures->withUploadLock(function () use ($entry, $index, $disk, $source, $storage): array {
            if ($storage->exists($entry->storage_path)) {
                $existingHash = CorpusSource::storedHash($storage, $entry->storage_path);
                if ($existingHash === null) {
                    return ["fixtures.{$index}.storage_path: существующий файл недоступен для чтения"];
                }

                if ($existingHash !== $entry->sha256) {
                    return ["fixtures.{$index}.sha256: файл на диске уже существует с другим содержимым (sha256 разошёлся — перезапись без ведома оператора запрещена)"];
                }
            }

            $existingByCode = $this->fixtures->findByCode($entry->code);
            if ($existingByCode !== null && $existingByCode->sha256 !== $entry->sha256) {
                return ["fixtures.{$index}.code: код {$entry->code} уже занят эталоном с другим sha256"];
            }

            $wroteFile = false;

            try {
                if (! $storage->exists($entry->storage_path)) {
                    if ($source === null || ($stream = fopen($source->path, 'rb')) === false) {
                        return ["fixtures.{$index}.source_path: файл-источник недоступен для чтения"];
                    }
                    try {
                        if (! $storage->put($entry->storage_path, $stream)) {
                            return ["fixtures.{$index}.storage_path: не удалось записать файл на диск ({$entry->storage_path})"];
                        }
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                    $wroteFile = true;
                }

                $this->fixtures->storeOrUpdate($entry->code, [
                    'source_format' => $entry->source_format,
                    'storage_path' => $entry->storage_path,
                    'disk' => $disk,
                    'sha256' => $entry->sha256,
                    'size_bytes' => $entry->size_bytes,
                    'mime' => $entry->mime ?? 'application/octet-stream',
                    'original_filename' => $entry->original_filename ?? basename((string) $entry->source_path),
                    'source_path' => (string) $entry->source_path,
                    'generator' => $entry->generator,
                    'cluster_id' => $entry->cluster_id,
                    'document_type' => $entry->document_type,
                    'owner_document_type' => $entry->owner_document_type,
                    'title' => $entry->title,
                    'quirks' => $entry->quirks,
                    'type_profile' => [
                        'class' => $entry->class->value,
                        'form' => $entry->form,
                        'expected_estimates' => $entry->expected_estimates,
                        'expected_rows' => $entry->expected_rows,
                        'gold_source' => $entry->gold_source->value,
                    ],
                    'is_verified' => $entry->is_verified,
                    'notes' => $entry->notes,
                ]);
            } catch (Throwable $e) {
                if ($wroteFile) {
                    try {
                        $storage->delete($entry->storage_path);
                    } catch (Throwable) {
                        // Best-effort cleanup so original exception propagates.
                    }
                }

                throw $e;
            }

            return [];
        });
    }

    private function joinMessages(mixed $messages): string
    {
        if (! is_array($messages)) {
            return is_scalar($messages) ? (string) $messages : 'неизвестная ошибка валидации';
        }

        return implode('; ', array_filter($messages, is_string(...)));
    }
}
