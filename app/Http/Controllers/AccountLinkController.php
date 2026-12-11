<?php

namespace App\Http\Controllers;

use App\Enums\AccountLinkPurpose;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives one-time links. The token is moved into the server-side session at
 * once and the browser is redirected to an address without it, so it does not
 * stay in the address bar, in the history or in any Livewire snapshot.
 *
 * Opening a link changes nothing, so mail scanners cannot use it up.
 */
class AccountLinkController extends Controller
{
    public static function sessionKey(AccountLinkPurpose $purpose, int $userId): string
    {
        return "noq.account_link.{$purpose->value}.{$userId}";
    }

    public function request(): Response
    {
        return $this->page('auth.forgot-password');
    }

    public function open(Request $request): RedirectResponse
    {
        $purpose = $this->purpose($request);
        $userId = (int) $request->route('userId');

        $request->session()->put(self::sessionKey($purpose, $userId), (string) $request->route('token'));

        return redirect()->route($purpose->formRoute(), ['userId' => $userId])
            ->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request): Response
    {
        return $this->page('auth.set-password', [
            'purpose' => $this->purpose($request),
            'userId' => (int) $request->route('userId'),
        ]);
    }

    private function purpose(Request $request): AccountLinkPurpose
    {
        return AccountLinkPurpose::from((string) ($request->route()?->defaults['purpose'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, array $data = []): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'no-store, private');
    }
}
