<?php

declare(strict_types=1);

namespace Konventix\Identity\Fortify;

use Illuminate\Support\Facades\Validator;
use Konventix\Identity\Concerns\PasswordValidationRules;
use Konventix\Identity\Events\UserCredentialsChanged;
use Konventix\Identity\Models\User;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => $input['password'],
        ])->save();

        event(new UserCredentialsChanged((string) $user->getKey(), UserCredentialsChanged::PASSWORD_RESET, now()->toIso8601String()));
    }
}
