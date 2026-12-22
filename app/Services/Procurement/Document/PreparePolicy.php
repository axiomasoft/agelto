<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Delivery\ProcessSupervisor;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Contracts\Config\Repository;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** @phpstan-type OcrRecipe array{maxPages:int,languages:string,qualityThreshold:float,hash:ContentHash} */
final class PreparePolicy
{
    public int $maxPages {
        get => $this->recipe()['maxPages'];
    }

    public readonly int $chainSeconds;

    public readonly int $reserveSeconds;

    public readonly int $setupSeconds;

    public readonly int $batchSeconds;

    public readonly int $persistenceSeconds;

    public readonly int $tmpBytes;

    public readonly int $artifactBytes;

    public float $qualityThreshold {
        get => $this->recipe()['qualityThreshold'];
    }

    public readonly int $tesseractTimeout;

    public string $languages {
        get => $this->recipe()['languages'];
    }

    public readonly string $toolsVersion;

    public readonly ?string $paddleBundle;

    public readonly string $durableDomain;

    public readonly string $temporaryDomain;

    public readonly string $disk;

    public readonly string $temporaryDisk;

    public ContentHash $hash {
        get => $this->recipe()['hash'];
    }

    public bool $settingsUnavailable {
        get {
            try {
                $this->recipe();

                return false;
            } catch (PolicyUnavailableException) {
                return true;
            }
        }
    }

    private readonly int $defaultMaxPages;

    private readonly string $defaultLanguages;

    private readonly float $defaultThreshold;

    /** @var OcrRecipe|null */
    private ?array $snapshot = null;

    public function __construct(Repository $config)
    {
        $timeout = $config->get('documents.prepare.tesseract_timeout_seconds');
        if (! is_int($timeout) || $timeout < 0 || $timeout > 150) {
            throw new \InvalidArgumentException('documents.prepare.tesseract_timeout_seconds');
        }
        $this->tesseractTimeout = $timeout;
        $this->defaultMaxPages = $this->integer($config, 'max_ocr_pages', 10000);
        $this->setupSeconds = $this->integer($config, 'setup_seconds', 200);
        $this->batchSeconds = $this->integer($config, 'batch_seconds', 200);
        $this->persistenceSeconds = $this->integer($config, 'persistence_seconds', 200);
        $this->chainSeconds = $this->integer($config, 'chain_seconds', 200);
        $this->reserveSeconds = $this->integer($config, 'reserve_seconds', 60);
        $this->tmpBytes = $this->integer($config, 'tmp_bytes', 2147483647);
        $this->artifactBytes = $this->integer($config, 'artifact_bytes', 268435456);
        $this->defaultLanguages = $this->text($config, 'languages');
        $bundle = $config->get('documents.prepare.paddle_bundle');
        if ($bundle !== null && $bundle !== '' && (! is_string($bundle) || ! preg_match('/^[0-9a-f]{64}$/D', $bundle))) {
            throw new \InvalidArgumentException('documents.prepare.paddle_bundle');
        }
        $this->paddleBundle = $bundle === '' ? null : $bundle;
        $this->toolsVersion = $this->text($config, 'tools_version');
        $this->durableDomain = $this->text($config, 'durable_domain');
        $this->temporaryDomain = $this->text($config, 'temporary_domain');
        $this->disk = $this->text($config, 'disk');
        $this->temporaryDisk = $this->text($config, 'temporary_disk');
        $threshold = $config->get('documents.prepare.quality_threshold');
        if ((! is_float($threshold) && ! is_int($threshold)) || $threshold < 0 || $threshold > 1) {
            throw new \InvalidArgumentException('documents.prepare.quality_threshold');
        }
        $this->defaultThreshold = (float) $threshold;
        $slice = $config->integer('process.stages.prepare.slice');
        $job = $config->integer('process.queues.prepare.job_timeout');
        $claim = $config->integer('process.stages.prepare.claim_visibility');
        $lease = $config->integer('process.stages.prepare.lease');
        $horizon = $config->integer('horizon.defaults.'.ProcessSupervisor::Prepare->value.'.timeout');
        $grace = $this->integer($config, 'kill_grace_seconds', 300);
        if ($slice >= $job || $job >= $claim || $job >= $horizon || $horizon + $grace >= $lease) {
            throw new \InvalidArgumentException('Invalid prepare slice, job, claim or worker shutdown deadlines.');
        }
        if ($this->setupSeconds + $this->batchSeconds + $this->persistenceSeconds > $this->chainSeconds
            || $this->reserveSeconds < 30 || $this->chainSeconds + $this->reserveSeconds > $slice || $this->tmpBytes < $this->artifactBytes
            || $this->durableDomain === $this->temporaryDomain || $config->get('documents.prepare.allow_degraded_representation') !== false) {
            throw new \InvalidArgumentException('Incompatible prepare profile or unsafe coverage default.');
        }
    }

    /** Include staged input, three converter copies, 120% of the unpack limit and one OCR batch. */
    public function workspaceBytes(int $sourceBytes, int $unpackedBytes, int $rasterBytes): int
    {
        if ($sourceBytes < 0 || $unpackedBytes < 1 || $rasterBytes < 1) {
            throw new \InvalidArgumentException('Missing prepare workspace estimate.');
        }

        return max($this->tmpBytes, 4 * $sourceBytes + $unpackedBytes + intdiv($unpackedBytes + 4, 5) + $rasterBytes);
    }

    /** No external reads inside the publication transaction. */
    public function resolvedHash(): ?ContentHash
    {
        return $this->snapshot['hash'] ?? null;
    }

    /**
     * Resolve only when the recipe is needed. A failed read leaves the snapshot
     * uninitialized so the same worker can retry after the backend recovers.
     *
     * @return OcrRecipe
     */
    private function recipe(): array
    {
        if (isset($this->snapshot)) {
            return $this->snapshot;
        }

        $maxPages = $this->defaultMaxPages;
        $languages = $this->defaultLanguages;
        $threshold = $this->defaultThreshold;
        // A non-default deployment setting remains effective until the operator changes
        // the corresponding default. Freeze values before computing the immutable recipe.
        try {
            $settings = app(DocumentAcquisitionSettings::class);
            $pages = $settings->prepare_max_ocr_pages;
            $language = $settings->prepare_ocr_languages;
            $quality = $settings->prepare_quality_threshold;
            if ($pages !== 300) {
                $maxPages = $pages;
            }
            if ($language !== 'rus+eng') {
                $languages = $language;
            }
            if ($quality !== 0.1) {
                $threshold = $quality;
            }
        } catch (MissingSettings) {
            // During initial setup only the deployment defaults are available.
        } catch (\Exception $failure) {
            throw new PolicyUnavailableException('Unable to resolve effective OCR settings.', previous: $failure);
        }
        if ($maxPages < 1 || $maxPages > 10000 || ! is_finite($threshold) || $threshold < 0 || $threshold > 1
            || preg_match('/^[a-zA-Z0-9_.:+ -]{1,200}$/D', $languages) !== 1) {
            throw new \InvalidArgumentException('Invalid effective OCR settings.');
        }
        $hash = ContentHash::of(json_encode(['v' => 5, 'positions' => PositionManifest::ALGORITHM, 'tools' => $this->toolsVersion, 'languages' => $languages, 'tesseract_timeout' => $this->tesseractTimeout,
            'max_pages' => $maxPages, 'setup' => $this->setupSeconds, 'batch' => $this->batchSeconds, 'persistence' => $this->persistenceSeconds, 'chain' => $this->chainSeconds, 'quality_threshold' => $threshold,
            'allow_degraded' => false, 'split' => 'whole_pages_singleton_two_failures', 'target_seconds' => 150, 'max_batch' => 20,
            ...($this->paddleBundle === null ? [] : ['paddle_vl_1_8' => $this->paddleBundle])], JSON_THROW_ON_ERROR));

        return $this->snapshot = [
            'maxPages' => $maxPages,
            'languages' => $languages,
            'qualityThreshold' => $threshold,
            'hash' => $hash,
        ];
    }

    /** @param array<string, mixed> $meta */
    public static function representationRecipe(ContentHash $recipe, RepresentationKind $kind, array $meta): ContentHash
    {
        $rules = $meta['rules_hash'] ?? null;
        if (! is_string($rules) || $rules === '' || ($kind !== RepresentationKind::TextGrid
            && ! ($kind === RepresentationKind::Text && in_array($meta['fallback_from'] ?? null, ['xls', 'xlsx', 'xlsb', 'ods'], true)))) {
            return $recipe;
        }

        return ContentHash::of('spreadsheet-rules:v1:'.$recipe->hex.':'.$rules);
    }

    private function text(Repository $config, string $key): string
    {
        $value = $config->get('documents.prepare.'.$key);
        if (! is_string($value) || preg_match('/^[a-zA-Z0-9_.:+ -]{1,200}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('documents.prepare.'.$key);
        }

        return $value;
    }

    private function integer(Repository $c, string $key, int $max): int
    {
        $v = $c->get('documents.prepare.'.$key);

        return is_int($v) && $v > 0 && $v <= $max ? $v : throw new \InvalidArgumentException('documents.prepare.'.$key);
    }
}
