<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

/** Потоковая проверка текста во время сверки SHA. Текст документа нигде не сохраняется. */
final class RepresentationEstimateSignals
{
    private string $incomplete = '';

    private string $overlap = '';

    private string $pendingMarker = '';

    private bool $invalid = false;

    private bool $hasText = false;

    private bool $estimate = false;

    public function observe(string $bytes): void
    {
        if ($this->invalid) {
            return;
        }

        $text = $this->incomplete.$bytes;
        $this->incomplete = '';
        // fread can split a UTF-8 code point. Never repair corrupt input before making a deletion decision.
        if (! mb_check_encoding($text, 'UTF-8')) {
            $length = strlen($text);
            for ($cut = 1; $cut <= min(3, $length); $cut++) {
                $part = substr($text, 0, -$cut);
                if (mb_check_encoding($part, 'UTF-8')) {
                    $this->incomplete = substr($text, -$cut);
                    $text = $part;
                    break;
                }
            }
            if ($this->incomplete === '') {
                $this->invalid = true;

                return;
            }
        }

        $window = preg_replace('/\s+/u', ' ', $this->overlap.$text);
        if ($window === null || str_contains($window, "\0")) {
            $this->invalid = true;

            return;
        }
        if (! $this->hasText) {
            $this->observeBody($text);
        }
        $this->estimate = $this->estimate || self::containsEstimate($window);
        // Keep enough normalized characters for a whole phrase across consecutive reads.
        $this->overlap = mb_substr($window, -96, null, 'UTF-8');
    }

    public static function estimateMarker(string $text): bool
    {
        return preg_match('/(?<!\p{L})(?:смет[а-яё]*|лср|ссрсс|сср|оср|вор|кс[\s._-]*[23]|гэсн|фер|тер(?=[\s._-]*\d)|gsfx?|smeta|lsr|estimate[s]?)(?!\p{L})/iu', $text) !== 0;
    }

    /** Do not mistake a preparation marker split across two reads for any actual document text. */
    private function observeBody(string $chunk): void
    {
        $body = $this->pendingMarker.$chunk;
        $this->pendingMarker = '';
        $open = strrpos($body, '[');
        if ($open !== false && strpos($body, ']', $open) === false) {
            if (strlen($body) - $open > 512) {
                $this->invalid = true;

                return;
            }
            $this->pendingMarker = substr($body, $open);
            $body = substr($body, 0, $open);
        }
        $body = preg_replace('/\[(?:page|sheet|slide|row|chunk):[^\]]*\]/iu', '', $body);
        $this->hasText = $body !== null && preg_match('/\p{L}/u', $body) === 1;
    }

    public static function containsEstimate(string $text): bool
    {
        return self::estimateMarker($text) || preg_match('/[гл]окальн.{0,30}смет|локальн.{0,20}расч[её]т|сметн.{0,20}(?:стоимост|расч[её]т)|смета.{0,12}№|сводн.{0,16}смет|объектн.{0,20}смет|гранд[- ]?смет|гэсн|(?:фер|тер|тсн|фссц)[- ]?\d{2}[-.]\d{2}|(?:^|\W)лср(?:\W|$)|всего по смете|зимнее удорожание|сметная прибыль|в базисн.{0,10}ценах|прямые затраты|в текущем уровне цен|основание.{0,30}(?:затрат|смет)/isu', $text) !== 0;
    }

    public function allowsRemoval(bool $estimateDue): bool
    {
        return ! $this->invalid && $this->incomplete === '' && $this->hasText && (! $this->estimate || $estimateDue);
    }
}
