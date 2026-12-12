<?php

declare(strict_types=1);

namespace App\Repositories\Admin;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final readonly class AdministratorRepository
{
    /** @return Collection<int, User> */
    public function lockByEmail(string $email): Collection
    {
        return User::query()
            ->whereRaw(sql: 'lower(email) = ?', bindings: [$email])
            ->lockForUpdate()
            ->get();
    }

    public function create(string $email, string $password): User
    {
        return User::query()->create(attributes: [
            'email' => $email,
            'name' => 'Administrator',
            'password' => $password,
            'email_verified_at' => now(),
        ]);
    }

    public function resetPassword(User $user, string $password): void
    {
        $user->forceFill([
            'password' => $password,
            'remember_token' => Str::random(60),
        ])->save();

        $rawTable = config('session.table', 'sessions');
        $sessionTable = is_string($rawTable) ? $rawTable : 'sessions';
        if ($sessionTable !== '' && Schema::hasTable($sessionTable)) {
            DB::table($sessionTable)->where('user_id', $user->id)->delete();
        }
    }

    public function actor(string $identifier): ?User
    {
        return ctype_digit($identifier)
            ? User::query()->find((int) $identifier)
            : User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($identifier)])->first();
    }

    public function byId(string $actorId): ?User
    {
        return User::query()->find($actorId);
    }

    public function name(int $id): mixed
    {
        return User::query()->whereKey($id)->value('name');
    }
}
