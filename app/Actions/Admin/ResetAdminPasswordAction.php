<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Repositories\Admin\AdministratorRepository;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ResetAdminPasswordAction
{
    public function __construct(private AdministratorRepository $admins = new AdministratorRepository) {}

    public function run(string $email, string $password): void
    {
        $email = strtolower(trim($email));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Укажите корректный email администратора.');
        }

        if (trim($password) === '') {
            throw new InvalidArgumentException('Пароль не может быть пустым.');
        }

        if (mb_strlen(trim($password)) < 8) {
            throw new InvalidArgumentException('Пароль должен содержать не менее 8 символов.');
        }

        DB::transaction(callback: function () use ($email, $password): void {
            $users = $this->admins->lockByEmail($email);

            if ($users->count() !== 1) {
                throw new InvalidArgumentException('Администратор не найден или email неоднозначен.');
            }

            $user = $users->sole();
            $this->admins->resetPassword($user, $password);
        });
    }
}
