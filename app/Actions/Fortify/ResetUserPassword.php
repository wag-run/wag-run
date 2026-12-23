<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\ApiTokens;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(protected ApiTokens $tokens) {}

    /**
     * Validate and reset the user's forgotten password. Whoever else was
     * signed in is signed out: other browsers by the session check in the web
     * middleware, and API tokens and connected apps here. The link went to
     * the account's email, so the address counts as verified too.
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
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $this->tokens->revokeAll($user);
    }
}
