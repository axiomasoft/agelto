<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Workbook\WorkbookInspection;
use App\Services\Procurement\Intelligence\Workbook\WorkbookStrings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * @phpstan-import-type Result from WorkbookInspection
 * @phpstan-import-type Fact from WorkbookInspection
 */
final readonly class WorkbookChecks
{
    public function __construct(private CurrentDocumentIr $reader) {}

    /** @return array{complete:bool,blocks:int,next:int,checked:int,issues:int} */
    public function run(int $actor, int $procurement, int $version, string $scope, int $budget): array
    {
        $sha = InspectionAccess::owner($actor, $procurement, $version);
        $plan = $this->reader->workbookPlan($version, $sha);
        $blocks = $plan['index']['blocks'];
        $table = $this->table($scope);
        $key = $this->key($version, $plan['receipt'], $scope);
        $strings = $scope === 'amount' && $plan['strings']
            ? WorkbookStrings::read($this->reader->workbookXml($version, $sha, 'xl/sharedStrings.xml')) : [];
        $this->reader->consumeWorkbook($version, $sha, $key['consumer'],
            function (int $n, string $bytes) use ($key, $blocks, $strings, $procurement, $version, $sha, $table, $scope): void {
                if (InspectionAccess::current($procurement, $version) !== $sha || InspectionAccess::paused($version)) {
                    throw new RuntimeException('Workbook check unavailable.');
                }
                $state = $n === 0 ? WorkbookInspection::initial() : $this->open($table, $key, $n - 1, $blocks[$n - 1][3] ?? throw new RuntimeException('Missing checkpoint.'))['state'];
                $end = $blocks[$n][0] !== ($blocks[$n + 1][0] ?? null);
                $result = WorkbookInspection::inspect($bytes, $scope, $strings, $state, $end);
                if ($blocks[$n][0] !== $result['sheet']) {
                    throw new RuntimeException('Invalid workbook page.');
                }
                $sealed = Crypt::encryptString(json_encode([$key, $n, $blocks[$n][3], $result], JSON_THROW_ON_ERROR));
                DB::table($table)->insert($key + ['ordinal' => $n, 'source_sheet' => $result['sheet'],
                    'first_cell' => $result['first'], 'last_cell' => $result['last'], 'checked' => count($result['facts']),
                    'issues' => $result['issues'], 'sealed' => $sealed]);
            }, $budget, $plan['receipt'], static fn (): bool => InspectionAccess::owner($actor, $procurement, $version) === $sha);
        $next = DB::table('prc_workbook_cursors')->where($key)->value('next_block');
        if (! is_int($next) || $next > count($blocks)) {
            throw new RuntimeException('Invalid workbook cursor.');
        }
        $checks = DB::table($table)->where($key)->where('ordinal', '<', $next);
        if ($checks->count() !== $next) {
            throw new RuntimeException('Incomplete workbook history.');
        }

        return ['complete' => $next === count($blocks), 'blocks' => count($blocks), 'next' => $next,
            'checked' => (int) $checks->sum('checked'), 'issues' => (int) $checks->sum('issues')];
    }

    /** Private read after authorization. Never return unfinished observations or checkpoint state.
     *
     * @return list<Fact>
     */
    public function facts(int $actor, int $procurement, int $version, string $scope, int $ordinal): array
    {
        $sha = InspectionAccess::owner($actor, $procurement, $version);
        $plan = $this->reader->workbookPlan($version, $sha);
        $blocks = $plan['index']['blocks'];
        $key = $this->key($version, $plan['receipt'], $scope);
        if (! isset($blocks[$ordinal]) || DB::table('prc_workbook_cursors')->where($key)->value('next_block') !== count($blocks)) {
            throw new RuntimeException('Unfinished workbook checks.');
        }

        return $this->open($this->table($scope), $key, $ordinal, $blocks[$ordinal][3])['facts'];
    }

    /** @return array{document_version_id:int,receipt_hash:string,consumer:string} */
    private function key(int $version, string $receipt, string $scope): array
    {
        return ['document_version_id' => $version, 'receipt_hash' => $receipt, 'consumer' => "workbook.$scope/v1"];
    }

    private function table(string $scope): string
    {
        return match ($scope) {
            'amount' => 'prc_workbook_amount_checks',
            'formula' => 'prc_workbook_formula_checks',
            default => throw new RuntimeException('Unknown workbook check.'),
        };
    }

    /** @param array<string,string|int> $key
     * @return Result
     */
    private function open(string $table, array $key, int $n, string $digest): array
    {
        $row = DB::table($table)->where($key)->where('ordinal', $n)->sole();
        if (! is_string($row->sealed)) {
            throw new RuntimeException('Invalid workbook evidence.');
        }
        /** @var array{array<string,string|int>,int,string,Result} $payload */
        $payload = json_decode(Crypt::decryptString($row->sealed), true, 12, JSON_THROW_ON_ERROR);
        $result = $payload[3];
        if ($payload[0] !== $key || $payload[1] !== $n || $payload[2] !== $digest
            || $result['sheet'] !== $row->source_sheet || $result['first'] !== $row->first_cell || $result['last'] !== $row->last_cell
            || $result['issues'] !== $row->issues || count($result['facts']) !== $row->checked) {
            throw new RuntimeException('Invalid workbook evidence.');
        }

        return $result;
    }
}
