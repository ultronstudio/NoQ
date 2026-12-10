<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account with a temporary password can reach only the password form.
 * Pages are the only source of Livewire snapshots, so guarding page loads
 * is enough to keep the other components out of reach.
 */
class RequirePasswordChange
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && $request->isMethod('GET')
            && ! $request->routeIs('account.password')) {
            return redirect()->route('account.password');
        }

        return $next($request);
    }
}
