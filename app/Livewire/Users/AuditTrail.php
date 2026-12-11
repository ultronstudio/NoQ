<?php

namespace App\Livewire\Users;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Destructive actions of one organization with their reasons: its admins only.
 */
class AuditTrail extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $organizationId = null;

    public function mount(Tenancy $tenancy): void
    {
        $this->organizationId = $tenancy->current()?->id;
        $this->organization();
    }

    private function organization(): Organization
    {
        $organization = Organization::query()->find($this->organizationId);
        abort_if($organization === null, 403);
        $this->authorize('manage', $organization);

        return $organization;
    }

    public function render(): View
    {
        $organization = $this->organization();

        return view('livewire.users.audit-trail', [
            'records' => AuditLog::query()->where('organization_id', $organization->id)->orderByDesc('id')->paginate(25),
            'timezone' => $organization->timezone,
        ]);
    }
}
