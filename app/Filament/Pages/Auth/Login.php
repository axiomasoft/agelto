<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use Filament\Actions\Action;
use Filament\Auth\Pages\Login as BaseLogin;

/**
 * Packman 0.1.4 registers Action::configureUsing() after AzGuard and denies every action on a page
 * without a resource. The guest login page has no resource, so the "Sign in" button disappeared and
 * nobody could sign in through the browser (Playwright auth setup timed out). Signing in is public by
 * definition, so the two authenticate actions opt out of that default check here.
 */
class Login extends BaseLogin
{
    protected function getAuthenticateFormAction(): Action
    {
        return parent::getAuthenticateFormAction()->authorize(true);
    }

    protected function getMultiFactorAuthenticateFormAction(): Action
    {
        return parent::getMultiFactorAuthenticateFormAction()->authorize(true);
    }
}
