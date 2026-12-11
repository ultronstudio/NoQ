<?php

namespace App\Livewire\Auth;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ConfirmPassword extends Component
{
    public string $password = '';

    public function confirm(): RedirectResponse
    {
        $this->validate([
            'password' => ['required', 'string'],
        ]);

        $password = $this->password;
        $this->reset('password');

        $key = 'noq:confirm-password:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'password' => 'Příliš mnoho pokusů. Zkuste to za minutu.',
            ]);
        }

        if (! Hash::check($password, auth()->user()->password)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                'password' => 'Zadané heslo není správné.',
            ]);
        }

        session()->put('auth.password_confirmed_at', time());

        return redirect()->intended(route('dashboard'));
    }

    public function render(): View
    {
        return view('livewire.auth.confirm-password');
    }
}
