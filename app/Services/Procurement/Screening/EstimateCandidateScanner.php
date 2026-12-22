<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use Generator;

/**
 * Обходит подготовленный текст. Сигнал означает повод проверить фрагмент,
 * не тип документа, количество смет или доказательство наличия позиций.
 *
 * @phpstan-type Candidate array{address:string, reason:string, sample:string}
 */
final class EstimateCandidateScanner
{
    public const string VERSION = 'estimate-signals/1';

    private const int SAMPLE_BUDGET = 6144;

    /** @return Generator<int,Candidate> */
    public function scan(string $content): Generator
    {
        yield from $this->regions($this->lines($content));
    }

    /**
     * В метаданные попадают только адреса и типы сигналов. Остальные адреса
     * воспроизводимы из того же представления, в том числе после чтения IR.
     *
     * @param  string|resource  $source
     * @return array{version:string, regions:int, examples:list<array{address:string, reason:string}>}
     */
    public function summary(mixed $source): array
    {
        $count = 0;
        $examples = [];
        $lines = is_string($source) ? $this->lines($source) : $this->streamLines($source);
        foreach ($this->regions($lines) as $candidate) {
            $count++;
            if ($count <= 8) {
                $examples[] = ['address' => $candidate['address'], 'reason' => $candidate['reason']];
            }
        }

        return ['version' => self::VERSION, 'regions' => $count, 'examples' => $examples];
    }

    /**
     * Порядковые номера с единицы в пределах версии сканера и одного SHA входа.
     *
     * @return Generator<int,array{first:int,last:int,text:string}>
     */
    public function batches(string $content): Generator
    {
        $first = 1;
        $used = $total = 0;
        $text = '';
        foreach ($this->scan($content) as $candidate) {
            $anchor = str_replace(':line:', '][line:', $candidate['address']);
            $sample = "[{$anchor}] {$candidate['reason']}\n{$candidate['sample']}\n";
            $length = mb_strlen($sample);
            if ($used + $length > self::SAMPLE_BUDGET) {
                yield ['first' => $first, 'last' => $total, 'text' => $text];
                $first = $total + 1;
                $used = 0;
                $text = '';
            }
            $text .= $sample;
            $used += $length;
            $total++;
        }
        if ($text !== '') {
            yield ['first' => $first, 'last' => $total, 'text' => $text];
        }
    }

    /** Второе мнение получает следующую группу, если первая не вместила весь список. */
    public function preview(string $content, bool $secondOpinion): string
    {
        $total = 0;
        $selected = null;
        foreach ($this->batches($content) as $index => $batch) {
            $total = $batch['last'];
            if ($index === 0 || ($secondOpinion && $index === 1)) {
                $selected = $batch;
            }
        }
        if ($selected === null) {
            return '';
        }

        return '### LOCAL_SIGNALS '.self::VERSION." {$selected['first']}-{$selected['last']}/{$total} (фрагменты для проверки, возможны повторы в превью)\n"
            .$selected['text']."\n";
    }

    /** @return Generator<int,string> */
    private function lines(string $text): Generator
    {
        $size = strlen($text);
        for ($i = 0; $i < $size; $i++) {
            $length = strcspn($text, "\r\n", $i);
            yield substr($text, $i, $length);
            $i += $length;
            if (($text[$i] ?? null) === "\r" && ($text[$i + 1] ?? null) === "\n") {
                $i++;
            }
        }
    }

    /**
     * @param  resource  $stream
     * @return Generator<int,string>
     */
    private function streamLines(mixed $stream): Generator
    {
        if (! rewind($stream)) {
            throw new \RuntimeException('Не удалось открыть подготовленный текст для скрининга.');
        }
        while (($line = fgets($stream)) !== false) {
            yield from $this->lines($line);
        }
        if (! feof($stream)) {
            throw new \RuntimeException('Подготовленный текст прочитан не полностью.');
        }
    }

    /**
     * Один образец на серию соседних совпадений с общим признаком.
     * Храним только две предыдущие и одну следующую строку того же листа.
     *
     * @param  iterable<string>  $lines
     * @return Generator<int,Candidate>
     */
    private function regions(iterable $lines): Generator
    {
        $sheet = $number = 0;
        $container = '';
        $row = $pending = $previousReason = null;
        $context = [];
        foreach ($lines as $raw) {
            $line = trim($raw);
            if (preg_match('/^\[page:(\d{1,10})\]$/D', $line, $page) || str_starts_with($line, '## SHEET: ')) {
                if ($pending !== null) {
                    yield $pending;
                }
                $container = isset($page[1]) ? "page:{$page[1]}" : 'sheet:'.(++$sheet);
                $number = 0;
                $context = [];
                $row = $pending = $previousReason = null;

                continue;
            }
            if (preg_match('/^\[(sheet:\d{1,10}:row:\d{1,10})\]$/D', $line, $marker)) {
                $row = $marker[1];

                continue;
            }

            $number++;
            $address = $row ?? ($container === '' ? '' : $container.':')."line:{$number}";
            $row = null;
            if ($line === '') {
                $previousReason = null;

                continue;
            }

            $short = mb_strlen($line) <= 360 ? $line : mb_substr($line, 0, 200).' […] '.mb_substr($line, -150);
            if ($pending !== null) {
                $pending['sample'] .= "\n".$short;
                yield $pending;
                $pending = null;
            }
            $reason = $this->reason($line);
            if ($reason !== null && $reason !== $previousReason) {
                $sample = implode("\n", [...$context, $short]);
                $pending = compact('address', 'reason', 'sample');
            }
            $previousReason = $reason;
            $context = [...array_slice($context, -1), $short];
        }
        if ($pending !== null) {
            yield $pending;
        }
    }

    private function reason(string $line): ?string
    {
        if (preg_match('/(?<![\pL\d])(?:ГЭСН|ФЕР|ТЕР|ФССЦ|ФСБЦ|ФСЭМ)[а-я]{0,3}\s*\d{1,3}[-.]\d{1,3}|ТЦ_\d/iu', $line)) {
            return 'rate_code';
        }
        if (preg_match('/\b(?:ЛСР|ССРСС|КС[- ]?[23]|032200[15]|локальн(?:ая|ый)\s+смет\pL*|объектная\s+смета|сводный\s+сметный|сметная\s+(?:стоимость|прибыль)|смета\s+контракта|ведомость\s+объ[её]мов|дефектная\s+ведомость|итого\s+по\s+позиции)\b/iu', $line)) {
            return 'form';
        }
        if (preg_match('/\b(?:наименование|работы|работ)\b/iu', $line)
            && preg_match('/\b(?:ед(?:иница)?\.?\s*изм|количество|кол-во|объ[её]м)\b\.?/iu', $line)
            && preg_match('/[\t|;]|\h{2,}|\b(?:цена|стоимость|расценка|сумма)\b/iu', $line)) {
            return 'table_header';
        }
        if (preg_match('/\pL{3}/u', $line)
            && preg_match('/(?:^|[\h|;])(?:1000?\h*)?(?:[мm][23²³]?|шт|ед|кг|т|км|л|компл(?:ект)?|чел[-.]ч|маш[-.]ч)\.?(?:[\h|;])+[-−+]?\d/iu', $line)
            && preg_match('/[\t|;]|\h{2,}|^\d{1,7}[.)]?\h+/u', $line)) {
            return 'quantity_row';
        }

        return null;
    }
}
