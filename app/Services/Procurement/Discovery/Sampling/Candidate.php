<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Sampling;

use App\Services\Procurement\Discovery\Text;

final readonly class Candidate
{
    /** @param list<int> $procurements */
    public function __construct(
        public int $version,
        public int $document,
        public array $procurements,
        public int $platform,
        public string $hash,
        public int $bytes,
        public string $filename,
        public string $extension,
        public string $mime,
        public ?int $representation,
        public bool $complete,
        public string $screening,
        public bool $blocked = false,
        public bool $studied = false,
        public bool $sizeMismatch = false,
    ) {}

    public function format(): string
    {
        return match (mb_strtolower($this->extension)) {
            'doc','docx','rtf','odt' => 'word',
            'xls','xlsx','xlsb','ods','csv' => 'sheet',
            'png','jpeg','jpg','tif','tiff' => 'image',
            default => mb_strtolower($this->extension) ?: $this->mime,
        };
    }

    public function family(): string
    {
        return Text::hash([$this->format(), Profile::template(pathinfo($this->filename, PATHINFO_FILENAME))]);
    }
}
