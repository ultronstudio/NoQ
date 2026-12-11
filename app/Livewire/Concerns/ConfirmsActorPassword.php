<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Operations that hand out access require the acting person's own password.
 */
trait ConfirmsActorPassword
{
    public string $currentPassword = '';

    protected function confirmActorPassword(): void
    {
        $key = 'noq:confirm-password:'.auth()->id();
        $password = $this->currentPassword;
        $this->reset('currentPassword');
        // Livewire keeps messages between requests; an old one must not outlive a correct password.
        $this->resetErrorBag('currentPassword');

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['currentPassword' => 'Příliš mnoho pokusů. Zkuste to za minutu.']);
        }

        if (! Hash::check($password, auth()->user()->password)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['currentPassword' => 'Zadejte správné heslo svého účtu.']);
        }

        RateLimiter::clear($key);
    }

    /**
     * Keeps one mailbox from being flooded by repeated "send again".
     */
    protected function assertMailNotFlooded(int $userId): bool
    {
        $key = 'noq:account-mail:'.$userId;

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $this->notifyError('E-mail byl před chvílí odeslán několikrát. Zkuste to za minutu.');

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }
}
