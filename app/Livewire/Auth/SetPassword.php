<?php

namespace App\Livewire\Auth;

use App\Actions\Users\AccountLinks;
use App\Concerns\PasswordValidationRules;
use App\Enums\AccountLinkPurpose;
use App\Http\Controllers\AccountLinkController;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Choosing a password through an invitation or reset link. Who it is for comes
 * from the locked user id and the token held in the session, never from input.
 */
class SetPassword extends Component
{
    use PasswordValidationRules;

    #[Locked]
    public int $userId;

    #[Locked]
    public string $purpose;

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(int $userId, string $purpose): void
    {
        $this->userId = $userId;
        $this->purpose = AccountLinkPurpose::from($purpose)->value;
    }

    public function save(AccountLinks $links): void
    {
        $purpose = AccountLinkPurpose::from($this->purpose);
        $key = AccountLinkController::sessionKey($purpose, $this->userId);

        try {
            $limit = 'noq:set-password:'.request()->ip();

            if (RateLimiter::tooManyAttempts($limit, 10)) {
                throw ValidationException::withMessages(['password' => 'Příliš mnoho pokusů. Zkuste to za minutu.']);
            }

            RateLimiter::hit($limit, 60);

            $this->validate(
                ['password' => [...$this->passwordRules(), 'max:72']],
                ['password.required' => 'Zadejte nové heslo.', 'password.confirmed' => 'Potvrzení hesla se neshoduje.'],
            );

            // bcrypt ignores everything past 72 bytes, and Czech letters take two.
            if (strlen($this->password) > 72) {
                throw ValidationException::withMessages(['password' => 'Heslo nesmí přesáhnout 72 bajtů.']);
            }

            $user = $links->use($this->userId, $purpose, (string) session($key), $this->password);
        } finally {
            // Never send submitted passwords back in the Livewire snapshot.
            $this->reset('password', 'password_confirmation');
        }

        session()->forget($key);

        if ($user === null) {
            return;
        }

        session()->flash('status', $purpose === AccountLinkPurpose::Invitation
            ? 'Účet je aktivovaný. Přihlaste se svým novým heslem.'
            : 'Heslo bylo změněno. Přihlaste se.');

        $this->redirectRoute('login');
    }

    public function render(AccountLinks $links): View
    {
        $purpose = AccountLinkPurpose::from($this->purpose);
        $token = (string) session(AccountLinkController::sessionKey($purpose, $this->userId));

        return view('livewire.auth.set-password', [
            'user' => $token === '' ? null : $links->isValid($this->userId, $purpose, $token),
            'invitation' => $purpose === AccountLinkPurpose::Invitation,
        ]);
    }
}
