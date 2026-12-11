<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlatformController extends Controller
{
    public function index(): View
    {
        return view('pages.platform.index');
    }

    public function organization(Organization $organization): View
    {
        return view('pages.platform.organization', ['organization' => $organization]);
    }

    public function audit(): View
    {
        return view('pages.platform.audit');
    }

    public function leaveSupport(Request $request, Tenancy $tenancy): RedirectResponse
    {
        $user = $request->user();
        $organization = Organization::query()->find($tenancy->supportOrganizationId($user));

        if ($organization !== null) {
            // Recorded while still inside, so the entry names the platform administrator.
            AuditLog::record($user, AuditAction::SupportAccessEnded, $organization->name, 'Ukončení podpory.', $organization->id);
            AuditLog::record($user, AuditAction::SupportAccessEnded, $organization->name, 'Ukončení podpory.', null);
        }

        $tenancy->leaveSupport();

        return redirect()->route('platform.index');
    }
}
