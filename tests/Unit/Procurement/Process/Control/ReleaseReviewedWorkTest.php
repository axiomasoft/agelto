<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\ReleaseReviewedWork;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use Illuminate\Auth\Access\AuthorizationException;

test('release-reviewed-work допускает только detail и screening, а release-reviewed-listing только listing', function (): void {
    foreach (StageCode::cases() as $stage) {
        expect(ReleaseReviewedWork::supports($stage, listingOnly: false))->toBe(in_array($stage, [StageCode::Detail, StageCode::Screening], true))
            ->and(ReleaseReviewedWork::supports($stage, listingOnly: true))->toBe($stage === StageCode::Listing);
    }
});

test('release-reviewed-work требует отдельного права и основания до обращения к работе', function (bool $authorized, string $reason, string $exception): void {
    $actor = Mockery::mock(User::class);
    $actor->shouldReceive('hasPermission')->once()->with(ProcessControlPermission::ReleaseReviewedWork)->andReturn($authorized);
    $work = new WorkId(new ProcessUuid('01900000-0000-7000-8000-000000000001'));
    $commands = app(ProcessOperatorCommands::class);
    expect(fn () => $commands->releaseReviewedWork($actor, $work, 1, $reason))->toThrow($exception);
})->with([
    [false, 'Проверено', AuthorizationException::class],
    [true, '  ', InvalidArgumentException::class],
]);
