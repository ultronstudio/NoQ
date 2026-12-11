<?php

namespace App\Livewire\Auth;

use App\Support\InstallationState;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Login extends Component
{
    public string $email = '';

    public string $password = '';

    public bool $remember = false;

    public function mount(): void
    {
        $this->ensureInstalled();
    }

    public function hydrate(): void
    {
        $this->ensureInstalled();
    }

    public function login(): RedirectResponse
    {
        $this->ensureInstalled();

        $this->email = mb_strtolower(trim($this->email));

        $this->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $key = Str::lower($this->email).'|'.request()->ip();
        $password = $this->password;
        // Never send the submitted password back in the Livewire snapshot.
        $this->reset('password');

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                'email' => "Příliš mnoho pokusů. Zkuste to znovu za {$seconds} s.",
            ]);
        }

        if (! Auth::attempt([
            'email' => $this->email,
            'password' => $password,
            'deactivated_at' => null,
            'activation_pending' => false,
            'password_reset_required' => false,
        ], $this->remember)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                'email' => 'Zadané přihlašovací údaje nejsou správné.',
            ]);
        }

        RateLimiter::clear($key);

        session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    private function ensureInstalled(): void
    {
        abort_unless(app(InstallationState::class)->isCompleted(), 503, 'Nastavení aplikace zatím nebylo dokončeno.');
    }

    public function render(): View
    {
        return view('livewire.auth.login');
    }
}
