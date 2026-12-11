<?php

namespace App\Http\Middleware;

use App\Models\VirtualQueue;
use App\Support\Tenancy\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opening a queue of another organization of mine (e.g. from a bookmark)
 * switches there, so the navigation matches the page. Grants nothing: the
 * policies decide access, and select() ignores non-members.
 */
class SelectQueueOrganization
{
    public function __construct(private readonly Tenancy $tenancy) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $queue = $request->route('virtualQueue');

        if ($queue instanceof VirtualQueue && $request->user() !== null) {
            $this->tenancy->select($request->user(), $queue->organization);
        }

        return $next($request);
    }
}
