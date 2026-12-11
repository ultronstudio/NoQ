<?php

namespace App\Livewire\Auth;

use App\Actions\Users\AccountLinks;
use App\Support\Mail\MailDelivery;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

use function Illuminate\Support\defer;

/**
 * Self-service password reset. Whatever the address, the answer is the same
 * and the work happens after the response, so neither the text nor the timing
 * tells whether an account exists.
 */
class ForgotPassword extends Component
{
    public string $email = '';

    public bool $sent = false;

    public function send(): void
    {
        $this->email = Str::lower(trim($this->email));

        $this->validate(
            ['email' => ['required', 'email', 'max:255']],
            ['email.required' => 'Zadejte e-mailovou adresu.'],
        );

        $addressKey = 'noq:forgot:ip:'.request()->ip();

        if (RateLimiter::tooManyAttempts($addressKey, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Příliš mnoho pokusů. Zkuste to znovu za '.RateLimiter::availableIn($addressKey).' s.',
            ]);
        }

        RateLimiter::hit($addressKey, 60);

        // Limits mail to one mailbox. Silent, and counted for unknown addresses too.
        $mailboxKey = 'noq:forgot:email:'.hash('sha256', $this->email);

        if (! RateLimiter::tooManyAttempts($mailboxKey, 3)) {
            RateLimiter::hit($mailboxKey, 900);

            $email = $this->email;
            defer(fn () => app(AccountLinks::class)->requestReset($email));
        }

        $this->sent = true;
    }

    public function render(): View
    {
        return view('livewire.auth.forgot-password', ['mailAvailable' => MailDelivery::available()]);
    }
}
