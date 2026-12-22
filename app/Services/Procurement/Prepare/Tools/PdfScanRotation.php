<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Support\Config\TypedConfig;
use App\Support\Time\Monotonic;

/** Test page rotations explicitly on bounded thumbnails when the PDF declares a rotation.
 * Sparse scans do not always have enough text for OCRmyPDF's orientation detector. */
final readonly class PdfScanRotation
{
    public function __construct(private BoundedToolProcess $tools, private PreparePolicy $policy) {}

    public function correction(string $pdf, int $page, string $directory, ExecutionContext $ctx, float $deadline): ?int
    {
        $prefix = $directory.'/orientation-'.bin2hex(random_bytes(8));
        $rotated = $prefix.'.pdf';
        $image = $prefix.'.pgm';
        $scores = [];
        try {
            foreach ([0, 90, 180, 270] as $angle) {
                $this->tools->run([TypedConfig::nonEmptyString('ai.tools.qpdf_bin', 'qpdf'), $pdf, '--pages', '.', (string) $page, '--',
                    '--rotate=+'.$angle.':1', $rotated], $directory, $ctx, $deadline, $this->policy->tmpBytes);
                $this->tools->run([TypedConfig::nonEmptyString('ai.tools.pdftoppm_bin', 'pdftoppm'), '-scale-to', '1100',
                    '-singlefile', '-gray', $rotated, $prefix], $directory, $ctx, $deadline, $this->policy->tmpBytes);
                $tsv = $this->tools->run([TypedConfig::nonEmptyString('ai.tools.tesseract_bin', 'tesseract'), $image, 'stdout',
                    '-l', $this->policy->languages, '--psm', '6', 'tsv'], $directory, $ctx,
                    min($deadline, Monotonic::seconds() + $this->policy->tesseractTimeout), $this->policy->tmpBytes, maxOutputBytes: 1048576);
                $scores[$angle] = self::score($tsv);
            }
            arsort($scores);
            $winner = array_key_first($scores);
            $rank = array_values($scores);

            return $rank[0] >= 75 && $rank[0] - $rank[1] >= 10 ? $winner : null;
        } finally {
            if (! PrepareWorkspace::directoryHasActiveTools($directory)) {
                foreach ([$rotated, $image] as $file) {
                    if (is_file($file) || is_link($file)) {
                        @unlink($file);
                    }
                }
            }
        }
    }

    private static function score(string $tsv): float
    {
        $sum = 0.0;
        $count = 0;
        foreach (explode("\n", $tsv) as $line) {
            $fields = explode("\t", $line, 12);
            if ($fields[0] !== '5' || ! isset($fields[11]) || ! is_numeric($fields[10])) {
                continue;
            }
            $weight = preg_match_all('/[\pL\pN]/u', $fields[11]);
            if ($weight !== false && $weight >= 2) {
                $sum += $weight * (float) $fields[10];
                $count += $weight;
            }
        }

        return $count >= 6 ? $sum / $count : 0.0;
    }
}
