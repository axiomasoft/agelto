<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Contract;

use App\Enums\Procurement\Intelligence\Contract\PiiState;

/**
 * Детерминированный редактор персональных данных (минимальный контур 152-ФЗ, S02, S03, S11).
 *
 * Работает на границе записи синтеза/IR/витрины:
 * - маскирует email, СНИЛС, паспортные данные РФ, телефоны (+7/8), ИНН-12 (физлица/ИП)
 *   и ФИО рядом с контактными/подписными маркерами;
 * - не искажает 10-значные ИНН юрлиц, ГОСТы, марки оборудования и числовые характеристики;
 * - идемпотентен: повторный прогон по очищенному тексту/payload возвращает идентичный результат;
 * - всегда возвращает `PiiState::Clean` или `PiiState::Redacted` (никогда `PiiState::Unchecked`).
 */
final readonly class PiiRedactor
{
    public const int REDACTOR_VERSION = 1;

    private const string EMAIL_PATTERN = '/(?<![\p{L}\p{N}._%+-])[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,24}(?![\p{L}\p{N}-])/u';

    private const string SNILS_LABELED_PATTERN = '/(\bСНИЛС\b[ \t:—–№#-]*)\d{3}[-\s]?\d{3}[-\s]?\d{3}[-\s]?\d{2}(?!\d)/iu';

    private const string SNILS_FORMATTED_PATTERN = '/(?<!\d)\d{3}-\d{3}-\d{3}[ -]\d{2}(?!\d)/u';

    private const string PASSPORT_LABELED_PATTERN = '/(\bпаспорт(?:ные[ \t]+данные)?(?:\h+РФ|\h+гражданина\h+РФ)?\b[ \t:,—–-]*)(?:серия[ \t]+)?\d{2}[ \t]?\d{2}[ \t,№#-]+(?:номер[ \t]+|№[ \t]*)?\d{6}(?!\d)/iu';

    private const string PASSPORT_SERIES_PATTERN = '/(\bсерия\b[ \t]+)\d{2}[ \t]?\d{2}[ \t,]+(?:номер|№|н\.)[ \t]*\d{6}(?!\d)/iu';

    private const string PHONE_CANDIDATE_PATTERN = '/(?<!\d)(?:\+7(?:[ \t-]*\(\d{3,5}\)[ \t-]*\d(?:[ \t-]*\d){4,6}|(?:[ \t-]*\d){10})|8[ \t-]*\(\d{3,5}\)[ \t-]*\d(?:[ \t-]*\d){4,6}|[78](?:[ \t-]+\d{3}){2}[ \t-]+\d{2}[ \t-]+\d{2}|8[3489]\d{9})(?!\d)/u';

    private const string INN12_LABELED_PATTERN = '/(\bИНН\b(?:\h+(?:физического\h+лица|физ\.?\h*лица|ИП))?[ \t:—–№#-]*)\d{12}(?!\d)/iu';

    private const string INN12_STANDALONE_PATTERN = '/(?<![\d.\-\/])\d{12}(?![\d.\-\/])/u';

    private const string FIO_MARKER_PATTERN = '/((?i:(?:\b(?:контактное\h+лицо|контактный\h+специалист|ответственный\h+исполнитель|ответственный|исполнитель|подписала?|согласовала?|утвердила?|разработала?|проверила?|составила?|подготовила?|представитель(?:\h+(?:заказчика|подрядчика|поставщика))?|фио)\b|\bф\.\h*и\.\h*о\.?)))([ \t:—–\-\/_]+)(?-i:(?:[А-ЯЁ][а-яё]{1,}(?:-[А-ЯЁ][а-яё]{1,})?\h+[А-ЯЁ][а-яё]{1,}\h+[А-ЯЁ][а-яё]{1,}|[А-ЯЁ][а-яё]{1,}(?:-[А-ЯЁ][а-яё]{1,})?\h+[А-ЯЁ]\.\h*[А-ЯЁ]\.|[А-ЯЁ]\.\h*[А-ЯЁ]\.\h*[А-ЯЁ][а-яё]{1,}(?:-[А-ЯЁ][а-яё]{1,})?|[А-ЯЁ][а-яё]{1,}(?:-[А-ЯЁ][а-яё]{1,})?\h+[А-ЯЁ][а-яё]{1,}))/u';

    public function redactText(string $text): RedactionResult
    {
        $counts = [];
        $redacted = $this->applyRules($text, $counts);
        $wasRedacted = array_sum($counts) > 0;

        return new RedactionResult(
            payload: ['text' => $redacted],
            piiState: $wasRedacted ? PiiState::Redacted : PiiState::Clean,
            redactorVersion: self::REDACTOR_VERSION,
            text: $redacted,
            redactedCounts: $counts,
        );
    }

    /**
     * Рекурсивно очищает все строковые значения в массиве payload.
     *
     * @param  array<mixed>  $payload
     */
    public function redactPayload(array $payload): RedactionResult
    {
        $counts = [];
        $cleaned = $this->redactRecursive($payload, $counts);
        $wasRedacted = array_sum($counts) > 0;

        return new RedactionResult(
            payload: $cleaned,
            piiState: $wasRedacted ? PiiState::Redacted : PiiState::Clean,
            redactorVersion: self::REDACTOR_VERSION,
            text: null,
            redactedCounts: $counts,
        );
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, int>  $counts
     * @return array<mixed>
     */
    private function redactRecursive(array $value, array &$counts): array
    {
        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $result[$key] = $this->applyRules($item, $counts);
            } elseif (is_array($item)) {
                $result[$key] = $this->redactRecursive($item, $counts);
            } else {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function applyRules(string $text, array &$counts): string
    {
        if ($text === '') {
            return '';
        }

        $current = $text;

        // 1. Email
        $current = $this->replaceCounted(self::EMAIL_PATTERN, '[EMAIL]', $current, 'email', $counts);

        // 2. СНИЛС (до телефонов, чтобы 11-значный СНИЛС не путался с телефоном)
        $current = $this->replaceCounted(self::SNILS_LABELED_PATTERN, '$1[SNILS]', $current, 'snils', $counts);
        $current = $this->replaceCounted(self::SNILS_FORMATTED_PATTERN, '[SNILS]', $current, 'snils', $counts);

        // 3. Паспорт РФ (серия и номер при явном маркере)
        $current = $this->replaceCounted(self::PASSPORT_LABELED_PATTERN, '$1[PASSPORT]', $current, 'passport', $counts);
        $current = $this->replaceCounted(self::PASSPORT_SERIES_PATTERN, '$1[PASSPORT]', $current, 'passport', $counts);

        // 4. Телефоны (+7 / 8, ровно 11 цифр)
        $current = $this->replacePhones($current, $counts);

        // 5. ИНН-12 (физлица/ИП), строго сохраняя 10-значные ИНН юрлиц
        $current = $this->replaceCounted(self::INN12_LABELED_PATTERN, '$1[INN12]', $current, 'inn12', $counts);
        $current = $this->replaceStandaloneInn12($current, $counts);

        // 6. ФИО рядом с контактными и подписными маркерами
        $current = $this->replaceCounted(self::FIO_MARKER_PATTERN, '$1$2[PERSON]', $current, 'fio', $counts);

        return $current;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function replaceCounted(
        string $pattern,
        string $replacement,
        string $subject,
        string $category,
        array &$counts,
    ): string {
        $replacedCount = 0;
        $result = preg_replace($pattern, $replacement, $subject, -1, $replacedCount);

        if ($result === null) {
            return $subject;
        }

        if ($replacedCount > 0) {
            $counts[$category] = ($counts[$category] ?? 0) + $replacedCount;
        }

        return $result;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function replacePhones(string $subject, array &$counts): string
    {
        $replaced = preg_replace_callback(
            self::PHONE_CANDIDATE_PATTERN,
            static function (array $matches) use (&$counts): string {
                $candidate = $matches[0];
                $digits = (string) preg_replace('/\D+/', '', $candidate);

                if (strlen($digits) !== 11) {
                    return $candidate;
                }

                $counts['phone'] = ($counts['phone'] ?? 0) + 1;

                return '[PHONE]';
            },
            $subject,
        );

        return $replaced ?? $subject;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function replaceStandaloneInn12(string $subject, array &$counts): string
    {
        $replaced = preg_replace_callback(
            self::INN12_STANDALONE_PATTERN,
            static function (array $matches) use (&$counts): string {
                $candidate = $matches[0];

                if (! self::isValidRussianInn12($candidate)) {
                    return $candidate;
                }

                $counts['inn12'] = ($counts['inn12'] ?? 0) + 1;

                return '[INN12]';
            },
            $subject,
        );

        return $replaced ?? $subject;
    }

    /**
     * Проверка контрольных цифр 12-значного ИНН физлица / ИП по алгоритму ФНС РФ.
     */
    private static function isValidRussianInn12(string $digits): bool
    {
        if (strlen($digits) !== 12 || str_starts_with($digits, '00')) {
            return false;
        }

        $w11 = [7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
        $w12 = [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8];

        $sum11 = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum11 += ((int) $digits[$i]) * $w11[$i];
        }

        $check11 = ($sum11 % 11) % 10;
        if ($check11 !== (int) $digits[10]) {
            return false;
        }

        $sum12 = 0;
        for ($i = 0; $i < 11; $i++) {
            $sum12 += ((int) $digits[$i]) * $w12[$i];
        }

        $check12 = ($sum12 % 11) % 10;

        return $check12 === (int) $digits[11];
    }
}
