<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class OrganizationController extends Controller
{
    public function switch(Request $request, Organization $organization, Tenancy $tenancy): RedirectResponse
    {
        abort_unless($tenancy->select($request->user(), $organization), 404);

        return redirect()->route('dashboard');
    }

    public function members(): View
    {
        return view('pages.organization.members');
    }

    public function member(User $user, Tenancy $tenancy): View
    {
        // Accounts outside the current organization do not exist here.
        abort_unless($user->memberships()->where('organization_id', $tenancy->current()?->id)->exists(), 404);

        return view('pages.organization.member', ['user' => $user]);
    }

    public function settings(): View
    {
        return view('pages.organization.settings');
    }

    /**
     * Public: it is shown on the organization's public queue pages.
     */
    public function logo(Organization $organization): Response
    {
        $logo = $organization->logo;
        abort_if($logo === null, 404);

        return response(base64_decode($logo->data), 200, [
            'Content-Type' => $logo->mime,
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
