<?php

namespace App\Http\Middleware;

use App\Support\InstallationState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInstallationCompletedForLogin
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('login.store')) {
            abort_unless(app(InstallationState::class)->isCompleted(), 503, 'Nastavení aplikace zatím nebylo dokončeno.');
        }

        return $next($request);
    }
}
