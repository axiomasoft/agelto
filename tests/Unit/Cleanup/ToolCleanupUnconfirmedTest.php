<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Prepare\ToolCleanupReason;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Services\Cleanup\CleanupFailureReport;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Illuminate\Support\Facades\Log;

test('живой процесс запрещает очистку даже с верным подтверждением и без маркера', function (): void {
    $receipt = ['stopped' => true, 'token' => 'proof'];
    expect(ToolCleanupReason::detect(true, true, $receipt, 'proof', false))->toBe(ToolCleanupReason::ProcessAlive)
        ->and(ToolCleanupReason::detect(true, false, null, 'proof', true))->toBe(ToolCleanupReason::ProcessAlive)
        ->and(ToolCleanupReason::detect(false, true, $receipt, 'proof', false))->toBeNull();
});

test('после запуска неподтверждённая остановка сохраняет рабочий каталог и причину в журнале', function (string $body, ToolCleanupReason $reason): void {
    $root = PipelineTemporaryFile::createDirectory('cleanup_proof_');
    $previous = config('documents.temporary_directory');
    $path = getenv('PATH');
    try {
        config(['documents.temporary_directory' => $root]);
        // Подмена только для дочернего процесса. argv[2] — путь к подтверждению.
        file_put_contents($root.'/python3', '#!'.PHP_BINARY."\n<?php\n".$body);
        chmod($root.'/python3', 0700);
        putenv('PATH='.$root);
        $tools = new BoundedToolProcess;
        try {
            $tools->inWorkspace('zip_list_', fn (string $dir) => $tools->run(
                ['/bin/true'], $dir, null, Monotonic::seconds() + 5,
            ));
            $this->fail('Ожидался отказ в очистке');
        } catch (ToolCleanupUnconfirmed $error) {
            $blob = ProcessUuid::random();
            Log::spy();
            CleanupFailureReport::record('documents.blobs', $error, $blob);
            Log::shouldHaveReceived('error')->once()->withArgs(
                fn (string $event, array $data) => $event === 'cleanup.handler_failed'
                    && $data['reason'] === $reason->value && $data['blob_id'] === $blob->value
                    && $data['marker_age_ms'] >= 0 && array_key_exists('supervisor_pid', $data)
                    && ! str_contains(json_encode($data, JSON_UNESCAPED_SLASHES), $root),
            );
            expect($error->reason)->toBe($reason);
        }
        $directories = glob($root.'/zip_list_*');
        expect($directories)->toHaveCount(1)
            ->and(glob($root.'/tool_ctl_*'))->toHaveCount(1)
            ->and(PrepareWorkspace::directoryHasActiveTools($directories[0]))->toBeTrue();
        touch($directories[0], 1);
        PipelineTemporaryFile::purgeOlderThan(60);
        expect(file_get_contents(glob($directories[0].'/tool-*.active')[0]))->toBe('unconfirmed');
    } finally {
        putenv($path === false ? 'PATH' : 'PATH='.$path);
        config(['documents.temporary_directory' => $previous]);
        PipelineTemporaryFile::deleteDirectory($root);
    }
})->with([
    'выход 127 после запуска' => ['exit(127);', ToolCleanupReason::ConfirmationMissing],
    'битый JSON' => ['file_put_contents($argv[2], "{");', ToolCleanupReason::ConfirmationInvalid],
    'чужой токен' => ['file_put_contents($argv[2], json_encode(["stopped"=>true,"token"=>"wrong"]));', ToolCleanupReason::ConfirmationInvalid],
    'группа не остановлена' => ['file_put_contents($argv[2], json_encode(["stopped"=>false,"token"=>getenv("_AGELTO_SUPERVISOR_TOKEN")]));', ToolCleanupReason::ConfirmationInvalid],
    'маркер остался' => ['file_put_contents($argv[2], json_encode(["stopped"=>true,"token"=>getenv("_AGELTO_SUPERVISOR_TOKEN")]));', ToolCleanupReason::MarkerActive],
]);
