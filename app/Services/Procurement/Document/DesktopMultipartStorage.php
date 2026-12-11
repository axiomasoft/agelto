<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Support\Database\TransactionGuard;
use Aws\Exception\AwsException;
use Aws\ResultInterface;
use Aws\Signature\S3SignatureV4;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\StreamInterface;

/** Подписывает только части. Завершение, чтение и копирование остаются на сервере. */
final readonly class DesktopMultipartStorage
{
    public const int PART_BYTES = 8 * 1024 * 1024;

    public const int MAX_BYTES = 256 * 1024 * 1024;

    public const int UPLOAD_SECONDS = 600;

    public function enabled(string $disk): bool
    {
        $endpoint = config('services.desktop_s3.upload_endpoint');
        if (! is_string($endpoint) || $endpoint === '' || config("filesystems.disks.{$disk}.driver") !== 's3') {
            return false;
        }

        $url = parse_url($endpoint);

        return is_array($url) && isset($url['host']) && ! isset($url['user']) && ! isset($url['pass'])
            && ! isset($url['query']) && ! isset($url['fragment'])
            && (($url['scheme'] ?? null) === 'https' || (app()->environment('testing') && ($url['scheme'] ?? null) === 'http'));
    }

    public static function partCount(int $bytes): int
    {
        return intdiv($bytes + self::PART_BYTES - 1, self::PART_BYTES);
    }

    public function start(string $disk, string $key): string
    {
        $adapter = $this->adapter($disk);
        $result = $this->execute($adapter, 'CreateMultipartUpload', $key, [
            'ContentType' => 'application/octet-stream',
            'ChecksumAlgorithm' => 'SHA256',
        ]);
        $uploadId = $result->get('UploadId');
        if (! is_string($uploadId) || $uploadId === '') {
            throw new ArtifactUnavailable('Object storage omitted the multipart upload ID.');
        }

        return $uploadId;
    }

    /**
     * @param  list<string>  $checksums  Base64 от SHA-256 каждой части в порядке записи.
     * @return list<array{number: int, bytes: int, url: string, headers: array<string, string>}>
     */
    public function signedParts(string $disk, string $key, string $uploadId, int $bytes, array $checksums, int $expiresAt): array
    {
        TransactionGuard::forbidActive('Signing direct S3 upload');
        $configuration = config()->array("filesystems.disks.{$disk}");
        $signer = Storage::build([
            ...$configuration,
            'endpoint' => config()->string('services.desktop_s3.upload_endpoint'),
            'signature_version' => 's3v4',
            'signature_provider' => static fn (string $_version, string $service, string $region): S3SignatureV4 => new class($service, $region) extends S3SignatureV4
            {
                /** @return array<string, bool> */
                protected function getHeaderBlacklist(): array
                {
                    // Длина части известна заранее и должна проверяться самим хранилищем.
                    /** @var array<string, bool> $headers */
                    $headers = parent::getHeaderBlacklist();
                    unset($headers['content-length']);

                    return $headers;
                }
            },
        ]);
        if (! $signer instanceof AwsS3V3Adapter) {
            throw new ArtifactUnavailable('Direct upload requires an S3 adapter.');
        }

        $client = $signer->getClient();
        $parts = [];
        foreach ($checksums as $index => $checksum) {
            $number = $index + 1;
            $size = min(self::PART_BYTES, $bytes - $index * self::PART_BYTES);
            $command = $client->getCommand('UploadPart', [
                'Bucket' => $this->bucket($disk),
                'Key' => $signer->path($key),
                'UploadId' => $uploadId,
                'PartNumber' => $number,
                'ContentLength' => $size,
                'ChecksumSHA256' => $checksum,
            ]);
            $signed = $client->createPresignedRequest($command, $expiresAt);
            parse_str($signed->getUri()->getQuery(), $query);
            $query = array_change_key_case($query, CASE_LOWER);
            $signedHeaders = $query['x-amz-signedheaders'] ?? null;
            $headers = is_string($signedHeaders) ? explode(';', $signedHeaders) : [];
            $payloadMode = $signed->getHeaderLine('x-amz-content-sha256') ?: ($query['x-amz-content-sha256'] ?? null);
            if (! in_array('content-length', $headers, true) || ! in_array('x-amz-checksum-sha256', $headers, true) || $payloadMode !== 'UNSIGNED-PAYLOAD') {
                throw new ArtifactUnavailable('S3 did not bind the size and SHA-256 to the signed part.');
            }
            $parts[] = ['number' => $number, 'bytes' => $size, 'url' => (string) $signed->getUri(), 'headers' => [
                'content-length' => (string) $size,
                'x-amz-checksum-sha256' => $checksum,
                'x-amz-content-sha256' => $payloadMode,
            ]];
        }

        return $parts;
    }

    /** @param list<string> $checksums */
    public function complete(string $disk, string $key, string $uploadId, int $bytes, array $checksums): string
    {
        $adapter = $this->adapter($disk);
        try {
            $head = $this->execute($adapter, 'HeadObject', $key);
        } catch (AwsException $error) {
            if ($error->getStatusCode() !== 404) {
                throw $error;
            }
            $list = $this->execute($adapter, 'ListParts', $key, ['UploadId' => $uploadId, 'MaxParts' => 33]);
            $uploaded = $list->get('Parts');
            if ($list->get('IsTruncated') || ! is_array($uploaded) || count($uploaded) !== count($checksums)) {
                throw new \DomainException('Multipart upload is incomplete.');
            }

            $parts = [];
            foreach ($checksums as $index => $checksum) {
                $size = min(self::PART_BYTES, $bytes - $index * self::PART_BYTES);
                $part = $uploaded[$index] ?? [];
                if (! is_array($part) || filter_var($part['PartNumber'] ?? null, FILTER_VALIDATE_INT) !== $index + 1
                    || filter_var($part['Size'] ?? null, FILTER_VALIDATE_INT) !== $size || ! is_string($part['ETag'] ?? null)) {
                    throw new \DomainException('Multipart upload part number, size or ETag is invalid.');
                }
                if (($part['ChecksumSHA256'] ?? null) !== $checksum) {
                    throw new \DomainException('Multipart upload part checksum is invalid.');
                }
                $parts[] = ['PartNumber' => $index + 1, 'ETag' => $part['ETag'], 'ChecksumSHA256' => $checksum];
            }
            $this->execute($adapter, 'CompleteMultipartUpload', $key, [
                'UploadId' => $uploadId,
                'MultipartUpload' => ['Parts' => $parts],
                'MpuObjectSize' => $bytes,
            ]);
            $head = $this->execute($adapter, 'HeadObject', $key);
        }

        $etag = $head->get('ETag');
        if (filter_var($head->get('ContentLength'), FILTER_VALIDATE_INT) !== $bytes || ! is_string($etag) || $etag === '') {
            throw new \DomainException('Multipart object size is invalid.');
        }

        return $etag;
    }

    public function prefix(string $disk, string $key, string $etag): string
    {
        $result = $this->execute($this->adapter($disk), 'GetObject', $key, ['Range' => 'bytes=0-8191', 'IfMatch' => $etag]);
        $body = $result->get('Body');
        if (! $body instanceof StreamInterface) {
            throw new ArtifactUnavailable('Object storage omitted the multipart content.');
        }
        try {
            return $body->read(8192);
        } finally {
            $body->close();
        }
    }

    public function copyToReservation(StorageReservationRequest $reservation, string $key, string $etag): void
    {
        $adapter = $this->adapter($reservation->disk);
        $source = implode('/', array_map(rawurlencode(...), explode('/', $this->bucket($reservation->disk).'/'.$adapter->path($key))));
        $this->execute($adapter, 'CopyObject', $reservation->objectKey(), [
            'CopySource' => $source,
            'CopySourceIfMatch' => $etag,
        ]);
    }

    public function delete(string $disk, string $key): void
    {
        $this->execute($this->adapter($disk), 'DeleteObject', $key);
    }

    public function abort(string $disk, string $key, string $uploadId): void
    {
        try {
            $this->execute($this->adapter($disk), 'AbortMultipartUpload', $key, ['UploadId' => $uploadId]);
        } catch (AwsException $error) {
            if ($error->getStatusCode() !== 404) {
                throw $error;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return ResultInterface&iterable<string, mixed>
     */
    private function execute(AwsS3V3Adapter $adapter, string $operation, string $key, array $options = []): ResultInterface
    {
        TransactionGuard::forbidActive('Direct multipart S3 operation');
        $client = $adapter->getClient();

        return $client->execute($client->getCommand($operation, [
            ...$options,
            'Bucket' => $adapter->getConfig()['bucket'],
            'Key' => $adapter->path($key),
        ]));
    }

    private function bucket(string $disk): string
    {
        return config()->string("filesystems.disks.{$disk}.bucket");
    }

    private function adapter(string $disk): AwsS3V3Adapter
    {
        $adapter = Storage::disk($disk);
        if (! $adapter instanceof AwsS3V3Adapter) {
            throw new ArtifactUnavailable('Direct upload requires an S3 adapter.');
        }

        return $adapter;
    }
}
