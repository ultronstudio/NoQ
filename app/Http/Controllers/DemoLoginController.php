<?php

namespace App\Http\Controllers;

use App\Enums\Instance;
use App\Models\User;
use App\Support\Demo\DemoAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * One-click sign-in as one of the public demo accounts. Only those fixed
 * accounts, and only on the demo instance.
 */
class DemoLoginController extends Controller
{
    public function store(Request $request, string $role): RedirectResponse
    {
        abort_unless(Instance::configured() === Instance::Demo && isset(DemoAccounts::ALL[$role]), 404);

        $user = User::query()
            ->where('email', DemoAccounts::ALL[$role]['email'])
            ->whereNull('deactivated_at')
            ->where('activation_pending', false)
            ->first();

        abort_if($user === null, 503, 'Demonstrační data zatím nejsou připravená.');

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
