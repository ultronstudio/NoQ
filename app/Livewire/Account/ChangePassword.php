<?php

namespace App\Livewire\Account;

use App\Actions\Users\UserAdministration;
use App\Concerns\PasswordValidationRules;
use App\Exceptions\UserAdministrationException;
use App\Livewire\Concerns\Notifies;
use App\Support\DemoGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ChangePassword extends Component
{
    use Notifies, PasswordValidationRules;

    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function save(UserAdministration $users): void
    {
        $user = auth()->user();
        $wasForced = $user->must_change_password;
        $key = 'noq:confirm-password:'.$user->id;

        try {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw ValidationException::withMessages(['current_password' => 'Příliš mnoho pokusů. Zkuste to za minutu.']);
            }

            RateLimiter::hit($key, 60);

            $this->validate([
                'current_password' => $this->currentPasswordRules(),
                // bcrypt ignores everything past 72 bytes.
                'password' => [...$this->passwordRules(), 'max:72', 'different:current_password'],
            ]);

            try {
                $users->changeOwnPassword($user, $this->password);
            } catch (UserAdministrationException $e) {
                throw ValidationException::withMessages(['password' => $e->getMessage()]);
            }

            RateLimiter::clear($key);
        } finally {
            // Never send submitted passwords back in the Livewire snapshot.
            $this->reset('current_password', 'password', 'password_confirmation');
        }

        if ($wasForced) {
            $this->redirectRoute('dashboard');

            return;
        }

        $this->notifySuccess('Heslo bylo změněno.');
    }

    public function render(DemoGuard $demo): View
    {
        return view('livewire.account.change-password', [
            'mustChange' => auth()->user()->must_change_password,
            'isProtected' => $demo->protects(auth()->user()),
        ]);
    }
}
