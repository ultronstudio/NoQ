<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class FirstSetupController extends Controller
{
    public function show(): Response
    {
        $this->ensureAvailable();

        return response()
            ->view('auth.first-setup')
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureAvailable();

        $token = $request->input('setup_token');
        $email = $request->input('email');

        abort_unless(is_string($token) && hash_equals(config()->string('app.first_setup_token'), $token), 403);
        abort_unless(is_string($email) && hash_equals($this->approvedEmail(), Str::lower(trim($email))), 403);

        $validator = Validator::make([
            'name' => $request->input('name'),
            'email' => $this->approvedEmail(),
            'password' => $request->input('password'),
            'password_confirmation' => $request->input('password_confirmation'),
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);

        $password = $request->input('password');

        if (is_string($password) && strlen($password) > 72) {
            $validator->after(function ($validator): void {
                $validator->errors()->add('password', 'Heslo nesmí přesáhnout 72 bajtů.');
            });
        }

        if ($validator->fails()) {
            return redirect()->route('setup.show')
                ->withErrors($validator)
                ->withInput($request->only('name', 'email'));
        }

        /** @var array{name: string, email: string, password: string} $data */
        $data = $validator->validated();

        DB::transaction(function () use ($data): void {
            // Claim the singleton before creating the account, including on SQLite.
            $claimed = DB::table('installation_state')
                ->where('id', 1)
                ->whereNull('completed_at')
                ->update(['completed_at' => now()]);

            abort_unless($claimed === 1, 404);
            abort_if(User::query()->where('is_super_admin', true)->exists(), 404);

            $user = new User;
            $user->name = $data['name'];
            $user->email = $data['email'];
            $user->password = $data['password'];
            $user->is_super_admin = true;
            $user->save();
        }, 3);

        return redirect()->route('login');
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
}
