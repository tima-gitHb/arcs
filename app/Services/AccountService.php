<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\WelcomeAccount;
use DomainException;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * What the Manager does to staff accounts (SR-22, SR-35, SR-36, M20 / BUG-038).
 * A refused action throws a DomainException whose message can be shown to the Manager.
 */
class AccountService
{
    /**
     * Create an account with a temporary password (SR-38) and send the welcome email.
     * The plain password is returned once for the Manager to see; it is never stored in plain text.
     * airport_code is the station (B13a): an airports.code, or null for none yet.
     *
     * @param  array{name: string, email: string, role: string, airport_code?: string|null}  $data
     * @return array{0: User, 1: string}
     */
    public function create(array $data): array
    {
        $temporaryPassword = $this->temporaryPassword();

        $user = User::create($data + [
            'password' => $temporaryPassword,
            'must_change_password' => true,
        ]);

        $user->notify(new WelcomeAccount($temporaryPassword));

        return [$user, $temporaryPassword];
    }

    /**
     * Activate or deactivate an account (SR-22). A manager cannot deactivate themselves.
     */
    public function setActive(User $user, bool $active, User $by): void
    {
        if (! $active && $user->is($by)) {
            throw new DomainException('You cannot deactivate your own account.');
        }

        $user->update(['active' => $active]);
    }

    /**
     * Clear the lock and the failed-login counter (SR-35). Only the Manager can do this;
     * a password reset never unlocks. 'locked' and 'failed_logins' are not fillable, so forceFill.
     */
    public function unlock(User $user): void
    {
        $user->forceFill(['locked' => false, 'failed_logins' => 0])->save();
    }

    /**
     * Issue a new temporary password, email it, and force a change on next login (BUG-038).
     * Locked or deactivated accounts are refused (SR-37). Uses the password-broker throttle
     * so two resets within 60 seconds are refused.
     */
    public function sendResetLink(User $user): string
    {
        if ($user->locked || ! $user->active) {
            throw new DomainException('Unlock or activate the account first.');
        }

        return $this->issueTemporaryPassword($user);
    }

    /**
     * Send the welcome email again with a fresh temporary password (M18 / M20 / BUG-038).
     * Locked or deactivated accounts are refused first (SR-37). An account that has already
     * logged in uses "Send reset link" instead. The broker throttle still applies.
     */
    public function resendWelcome(User $user): string
    {
        if ($user->locked || ! $user->active) {
            throw new DomainException('Unlock or activate the account first.');
        }

        if ($user->last_login_at !== null) {
            throw new DomainException('This account has already logged in. Use Send reset link instead.');
        }

        return $this->issueTemporaryPassword($user);
    }

    /**
     * Hash a new temporary password, flag must-change, email it, and return the plain value once.
     */
    private function issueTemporaryPassword(User $user): string
    {
        $temporaryPassword = $this->temporaryPassword();

        $status = Password::sendResetLink(['email' => $user->email], function (User $user) use ($temporaryPassword) {
            $user->forceFill([
                'password' => $temporaryPassword,
                'must_change_password' => true,
            ])->save();

            $user->notify(new WelcomeAccount($temporaryPassword));
        });

        if ($status !== Password::RESET_LINK_SENT) {
            throw new DomainException(trans($status));
        }

        return $temporaryPassword;
    }

    /**
     * A one-time password that meets SR-38: at least 8 characters, letters and numbers.
     */
    private function temporaryPassword(): string
    {
        return Str::password(10, letters: true, numbers: true, symbols: false, spaces: false);
    }
}
