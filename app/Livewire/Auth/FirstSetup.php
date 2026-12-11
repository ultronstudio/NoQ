<?php

namespace App\Livewire\Auth;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class FirstSetup extends Component
{
    public string $name = '';

    public string $email = '';

    public string $setupToken = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(): void
    {
        $this->ensureAvailable();
    }

    public function hydrate(): void
    {
        $this->ensureAvailable();
    }

    public function complete(): void
    {
        $this->ensureAvailable();

        try {
            $key = 'noq:first-setup:'.request()->ip();

            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw ValidationException::withMessages([
                    'setupToken' => 'Příliš mnoho pokusů. Zkuste to znovu za '.RateLimiter::availableIn($key).' s.',
                ]);
            }

            RateLimiter::hit($key, 60);

            $this->email = Str::lower(trim($this->email));
            $this->name = trim($this->name);

            if (! hash_equals(config()->string('app.first_setup_token'), $this->setupToken)
                || ! hash_equals($this->approvedEmail(), $this->email)) {
                throw ValidationException::withMessages([
                    'setupToken' => 'Zadaný e-mail nebo instalační klíč není správný.',
                ]);
            }

            if (User::query()->whereRaw('LOWER(email) = ?', [$this->email])->exists()) {
                throw ValidationException::withMessages([
                    'email' => 'Účet s tímto e-mailem už existuje.',
                ]);
            }

            $this->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', 'max:72', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
            ], [
                'name.required' => 'Zadejte jméno.',
                'name.string' => 'Jméno musí být text.',
                'name.max' => 'Jméno může mít nejvýše :max znaků.',
                'email.required' => 'Zadejte e-mailovou adresu.',
                'email.email' => 'Zadejte platnou e-mailovou adresu.',
                'email.max' => 'E-mailová adresa může mít nejvýše :max znaků.',
                'email.unique' => 'Účet s tímto e-mailem už existuje.',
                'password.required' => 'Zadejte heslo.',
                'password.string' => 'Heslo musí být text.',
                'password.max' => 'Heslo může mít nejvýše :max znaků.',
                'password.confirmed' => 'Potvrzení hesla se neshoduje.',
                'password.min' => 'Heslo musí mít alespoň :min znaků.',
                'password.letters' => 'Heslo musí obsahovat alespoň jedno písmeno.',
                'password.mixed' => 'Heslo musí obsahovat malé i velké písmeno.',
                'password.numbers' => 'Heslo musí obsahovat alespoň jednu číslici.',
                'password.symbols' => 'Heslo musí obsahovat alespoň jeden speciální znak.',
            ]);

            if (strlen($this->password) > 72) {
                throw ValidationException::withMessages([
                    'password' => 'Heslo nesmí přesáhnout 72 bajtů.',
                ]);
            }

            DB::transaction(function (): void {
                // Claim the singleton before creating the account, including on SQLite.
                $claimed = DB::table('installation_state')
                    ->where('id', 1)
                    ->whereNull('completed_at')
                    ->update(['completed_at' => now()]);

                abort_unless($claimed === 1, 404);
                abort_if(User::query()->where('is_super_admin', true)->exists(), 404);

                $user = new User;
                $user->name = $this->name;
                $user->email = $this->email;
                $user->password = $this->password;
                $user->is_super_admin = true;
                $user->save();

                $organization = Organization::query()->orderBy('id')->first()
                    ?? Organization::create(['name' => 'Výchozí organizace', 'slug' => 'default']);
                Membership::create([
                    'organization_id' => $organization->id,
                    'user_id' => $user->id,
                    'role' => OrganizationRole::Admin,
                ]);
            }, 3);

            RateLimiter::clear($key);

            $this->redirectRoute('login');
        } finally {
            // Do not return submitted secrets in the resulting Livewire snapshot.
            $this->reset('setupToken', 'password', 'password_confirmation');
        }
    }

    private function approvedEmail(): string
    {
        return Str::lower(trim(config()->string('app.first_setup_email')));
    }

    private function ensureAvailable(): void
    {
        abort_unless(
            filter_var($this->approvedEmail(), FILTER_VALIDATE_EMAIL) !== false
            && strlen(config()->string('app.first_setup_token')) >= 32
            && ! auth()->check()
            && DB::table('installation_state')->where('id', 1)->whereNull('completed_at')->exists()
            && ! User::query()->where('is_super_admin', true)->exists(),
            404,
        );
    }

    public function render(): View
    {
        return view('livewire.auth.first-setup');
    }
}
