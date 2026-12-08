<?php

declare(strict_types=1);

namespace App\Services\Llm\Billing;

use App\Dto\Llm\Billing\OpenAiCostBucket;
use App\Dto\Llm\Billing\OpenAiCostLineItem;
use App\Dto\Llm\Billing\OpenAiCostsReport;
use App\Dto\Llm\Requests\CostMath;
use App\Services\Llm\Contracts\OpenAiCostsTransport;
use Carbon\CarbonImmutable;

/**
 * Client for OpenAI Organization Admin Costs API (GET /v1/organization/costs).
 * Supports next_page cursor pagination, sliding 7-day reconciliation windows,
 * and exact PHP 8.6 BCMath USD -> microUSD aggregation (PHP_ROUND_HALF_EVEN).
 */
final readonly class OpenAiCostsClient
{
    public const string BUCKET_WIDTH_DAILY = '1d';

    public const int DEFAULT_LIMIT = 180;

    public const int DEFAULT_SLIDING_WINDOW_DAYS = 7;

    public const int DEFAULT_MAX_PAGES = 50;

    public const int DEFAULT_TIMEOUT_SECONDS = 30;

    private const array GROUP_BY_FIELDS = ['project_id', 'api_key_id', 'line_item'];

    public function __construct(
        private string $origin = 'https://api.openai.com',
        private ?OpenAiCostsTransport $transport = null,
        private int $limit = self::DEFAULT_LIMIT,
        private int $maxPages = self::DEFAULT_MAX_PAGES,
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if ($limit < 1 || $limit > 180) {
            throw new \InvalidArgumentException('OpenAI Costs API limit must be between 1 and 180.');
        }
        if ($maxPages < 1 || $maxPages > 500) {
            throw new \InvalidArgumentException('OpenAI Costs API maxPages must be between 1 and 500.');
        }
        if ($timeoutSeconds < 1 || $timeoutSeconds > 300) {
            throw new \InvalidArgumentException('OpenAI Costs API timeout must be between 1 and 300 seconds.');
        }
    }

    public function fetchSlidingWindowCosts(
        #[\SensitiveParameter] string $adminKey,
        ?CarbonImmutable $asOf = null,
        int $windowDays = self::DEFAULT_SLIDING_WINDOW_DAYS,
        ?string $projectId = null,
        ?string $apiKeyId = null,
    ): OpenAiCostsReport {
        if ($windowDays < 1 || $windowDays > 180) {
            throw new \InvalidArgumentException('Sliding window days must be between 1 and 180.');
        }
        $end = ($asOf ?? CarbonImmutable::now('UTC'))->utc();
        $start = $end->subDays($windowDays);

        return $this->fetchDailyCosts(
            adminKey: $adminKey,
            startUnix: $start->getTimestamp(),
            endUnix: $end->getTimestamp(),
            projectId: $projectId,
            apiKeyId: $apiKeyId,
        );
    }

    public function fetchDailyCosts(
        #[\SensitiveParameter] string $adminKey,
        int $startUnix,
        int $endUnix,
        ?string $projectId = null,
        ?string $apiKeyId = null,
    ): OpenAiCostsReport {
        if ($adminKey === '' || preg_match('/[\r\n\x00]/', $adminKey) === 1) {
            throw new \InvalidArgumentException('OpenAI Admin API key is required.');
        }
        if ($startUnix < 0 || $endUnix <= $startUnix) {
            throw new \InvalidArgumentException('OpenAI Costs API requires 0 <= startUnix < endUnix.');
        }
        if ($projectId !== null && $projectId === '') {
            throw new \InvalidArgumentException('OpenAI projectId filter cannot be empty.');
        }
        if ($apiKeyId !== null && $apiKeyId === '') {
            throw new \InvalidArgumentException('OpenAI apiKeyId filter cannot be empty.');
        }

        $baseUrl = rtrim($this->origin, '/').'/v1/organization/costs';

        $buckets = [];
        /** @var array<string, numeric-string> $byDayUsd */
        $byDayUsd = [];
        /** @var array<string, numeric-string> $byProjectUsd */
        $byProjectUsd = [];
        /** @var array<string, numeric-string> $byApiKeyUsd */
        $byApiKeyUsd = [];
        /** @var numeric-string $totalUsd */
        $totalUsd = '0';

        $pageCursor = null;
        $seenCursors = [];
        $pagesFetched = 0;

        do {
            $pagesFetched++;
            if ($pagesFetched > $this->maxPages) {
                throw new \RuntimeException("OpenAI Costs API pagination exceeded maximum page cap ({$this->maxPages}).");
            }

            $url = $baseUrl.'?'.$this->buildQueryString($startUnix, $endUnix, $projectId, $pageCursor);
            $response = $this->sendGet($url, $adminKey);

            if ($response['status'] < 200 || $response['status'] >= 300) {
                throw new \RuntimeException(sprintf(
                    'OpenAI Costs API request failed with HTTP %d.',
                    $response['status'],
                ));
            }

            $payload = $this->decodeExactPayload($response['body']);
            $data = $payload['data'] ?? null;
            if (! is_array($data) || ! array_is_list($data)) {
                throw new \RuntimeException('OpenAI Costs API response missing data array.');
            }

            foreach ($data as $rawBucket) {
                if (! is_array($rawBucket) || ! is_int($rawBucket['start_time'] ?? null) || ! is_int($rawBucket['end_time'] ?? null)) {
                    throw new \RuntimeException('Invalid OpenAI Costs API bucket structure.');
                }
                $rawResults = $rawBucket['results'] ?? [];
                if (! is_array($rawResults) || ! array_is_list($rawResults)) {
                    throw new \RuntimeException('Invalid OpenAI Costs API bucket results.');
                }

                $startTime = CarbonImmutable::createFromTimestampUTC($rawBucket['start_time']);
                $endTime = CarbonImmutable::createFromTimestampUTC($rawBucket['end_time']);
                $dayUtc = $startTime->toDateString();

                $items = [];
                /** @var numeric-string $bucketUsd */
                $bucketUsd = '0';

                foreach ($rawResults as $rawItem) {
                    if (! is_array($rawItem)) {
                        throw new \RuntimeException('Invalid OpenAI Costs API result item.');
                    }
                    $itemProjectId = is_string($rawItem['project_id'] ?? null) ? $rawItem['project_id'] : null;
                    $itemApiKeyId = is_string($rawItem['api_key_id'] ?? null) ? $rawItem['api_key_id'] : null;

                    if ($projectId !== null && $itemProjectId !== $projectId) {
                        continue;
                    }
                    if ($apiKeyId !== null && $itemApiKeyId !== $apiKeyId) {
                        continue;
                    }

                    $amount = $rawItem['amount'] ?? null;
                    if (! is_array($amount)) {
                        throw new \RuntimeException('OpenAI Costs API result item missing amount object.');
                    }
                    $currency = is_string($amount['currency'] ?? null) ? strtoupper($amount['currency']) : 'USD';
                    if ($currency !== 'USD') {
                        throw new \RuntimeException("Unsupported OpenAI Costs API currency: {$currency}.");
                    }

                    $amountUsd = self::parseExactDecimalString($amount['value'] ?? null);
                    $amountMicros = CostMath::usdStringToMicros($amountUsd);
                    $lineItemName = is_string($rawItem['line_item'] ?? null) ? $rawItem['line_item'] : null;

                    $items[] = new OpenAiCostLineItem(
                        amountUsd: $amountUsd,
                        amountMicros: $amountMicros,
                        currency: $currency,
                        projectId: $itemProjectId,
                        apiKeyId: $itemApiKeyId,
                        lineItem: $lineItemName,
                    );

                    $bucketUsd = self::exactAdd($bucketUsd, $amountUsd);
                    $totalUsd = self::exactAdd($totalUsd, $amountUsd);
                    $byDayUsd[$dayUtc] = self::exactAdd($byDayUsd[$dayUtc] ?? '0', $amountUsd);

                    if ($itemProjectId !== null) {
                        $byProjectUsd[$itemProjectId] = self::exactAdd($byProjectUsd[$itemProjectId] ?? '0', $amountUsd);
                    }
                    if ($itemApiKeyId !== null) {
                        $byApiKeyUsd[$itemApiKeyId] = self::exactAdd($byApiKeyUsd[$itemApiKeyId] ?? '0', $amountUsd);
                    }
                }

                $buckets[] = new OpenAiCostBucket(
                    startTime: $startTime,
                    endTime: $endTime,
                    dayUtc: $dayUtc,
                    results: $items,
                    bucketCostMicros: CostMath::usdStringToMicros($bucketUsd),
                );
            }

            $hasMore = ($payload['has_more'] ?? false) === true;
            $nextPage = $payload['next_page'] ?? null;

            if ($hasMore) {
                if (! is_string($nextPage) || $nextPage === '') {
                    throw new \RuntimeException('OpenAI Costs API returned has_more=true without next_page cursor.');
                }
                if (isset($seenCursors[$nextPage])) {
                    throw new \RuntimeException('OpenAI Costs API returned a repeated next_page cursor.');
                }
                $seenCursors[$nextPage] = true;
                $pageCursor = $nextPage;
            } else {
                $pageCursor = null;
            }
        } while ($pageCursor !== null);

        $byDayMicros = [];
        ksort($byDayUsd);
        foreach ($byDayUsd as $day => $usd) {
            $byDayMicros[$day] = CostMath::usdStringToMicros($usd);
        }

        $byProjectMicros = [];
        ksort($byProjectUsd);
        foreach ($byProjectUsd as $proj => $usd) {
            $byProjectMicros[$proj] = CostMath::usdStringToMicros($usd);
        }

        $byApiKeyMicros = [];
        ksort($byApiKeyUsd);
        foreach ($byApiKeyUsd as $key => $usd) {
            $byApiKeyMicros[$key] = CostMath::usdStringToMicros($usd);
        }

        $totalCostMicros = CostMath::usdStringToMicros($totalUsd);
        $totalCostUsd = bcdiv((string) $totalCostMicros, '1000000', 8);

        return new OpenAiCostsReport(
            startUnix: $startUnix,
            endUnix: $endUnix,
            buckets: $buckets,
            totalCostMicros: $totalCostMicros,
            totalCostUsd: $totalCostUsd,
            byDayMicros: $byDayMicros,
            byProjectMicros: $byProjectMicros,
            byApiKeyMicros: $byApiKeyMicros,
            pagesFetched: $pagesFetched,
        );
    }

    /**
     * Routes OpenAI Costs GET requests through the owned OpenAiCostsTransport port.
     *
     * @return array{status: int, body: string}
     */
    private function sendGet(string $url, #[\SensitiveParameter] string $adminKey): array
    {
        $transport = $this->transport ?? app(OpenAiCostsTransport::class);

        return $transport->get($this->origin, $url, $adminKey, $this->timeoutSeconds);
    }

    private function buildQueryString(int $startUnix, int $endUnix, ?string $projectId, ?string $pageCursor): string
    {
        $parts = [
            'start_time='.rawurlencode((string) $startUnix),
            'end_time='.rawurlencode((string) $endUnix),
            'bucket_width='.self::BUCKET_WIDTH_DAILY,
            'limit='.rawurlencode((string) $this->limit),
        ];

        foreach (self::GROUP_BY_FIELDS as $field) {
            $parts[] = 'group_by='.rawurlencode($field);
        }

        if ($projectId !== null) {
            $parts[] = 'project_ids='.rawurlencode($projectId);
        }

        if ($pageCursor !== null) {
            $parts[] = 'page='.rawurlencode($pageCursor);
        }

        return implode('&', $parts);
    }

    /**
     * Quotes bare numeric amount.value tokens before JSON decoding so decimal precision is preserved without IEEE-754 floats.
     *
     * @return array<array-key, mixed>
     */
    private function decodeExactPayload(string $rawBody): array
    {
        $preserved = preg_replace_callback(
            '/"amount"\s*:\s*\{[^{}]*\}/',
            static fn (array $matches): string => (string) preg_replace(
                '/"value"\s*:\s*(-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}])/',
                '"value":"$1"',
                $matches[0],
            ),
            $rawBody,
        );

        try {
            $decoded = json_decode($preserved ?? $rawBody, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('OpenAI Costs API returned malformed JSON.', previous: $e);
        }

        if (! is_array($decoded)) {
            throw new \RuntimeException('OpenAI Costs API returned non-object JSON payload.');
        }

        return $decoded;
    }

    /**
     * Converts an exact decimal or scientific-notation string into a non-negative plain decimal numeric-string without floats.
     *
     * @return numeric-string
     */
    private static function parseExactDecimalString(mixed $raw): string
    {
        if (is_int($raw)) {
            $str = (string) $raw;
        } elseif (is_string($raw)) {
            $str = trim($raw);
        } else {
            throw new \RuntimeException('OpenAI Costs API amount.value must be a numeric value.');
        }

        if (preg_match('/^(\d+(?:\.\d+)?)(?:[eE]([+-]?\d+))?$/D', $str, $matches) !== 1) {
            throw new \RuntimeException("Invalid non-negative OpenAI Costs API amount.value: {$str}.");
        }

        $mantissa = $matches[1];
        if (! isset($matches[2])) {
            /** @var numeric-string $mantissa */
            return $mantissa;
        }

        $exponent = (int) $matches[2];
        if ($exponent < -30 || $exponent > 30) {
            throw new \RuntimeException("Out-of-range scientific exponent in OpenAI Costs API amount.value: {$str}.");
        }

        return self::expandScientific($mantissa, $exponent);
    }

    /**
     * Pure string-based decimal shift for scientific notation (zero float math).
     *
     * @return numeric-string
     */
    private static function expandScientific(string $mantissa, int $exponent): string
    {
        $parts = explode('.', $mantissa, 2);
        $intPart = $parts[0];
        $fracPart = $parts[1] ?? '';
        $digits = $intPart.$fracPart;
        $pointPos = strlen($intPart) + $exponent;

        if ($pointPos <= 0) {
            $result = '0.'.str_repeat('0', -$pointPos).$digits;
        } elseif ($pointPos >= strlen($digits)) {
            $result = ltrim($digits.str_repeat('0', $pointPos - strlen($digits)), '0');
            $result = $result === '' ? '0' : $result;
        } else {
            $left = ltrim(substr($digits, 0, $pointPos), '0');
            $left = $left === '' ? '0' : $left;
            $right = rtrim(substr($digits, $pointPos), '0');
            $result = $right === '' ? $left : $left.'.'.$right;
        }

        /** @var numeric-string $result */
        return $result;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    private static function exactAdd(string $left, string $right): string
    {
        $leftScale = str_contains($left, '.') ? strlen($left) - strpos($left, '.') - 1 : 0;
        $rightScale = str_contains($right, '.') ? strlen($right) - strpos($right, '.') - 1 : 0;

        return bcadd($left, $right, max($leftScale, $rightScale));
    }
}
