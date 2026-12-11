<?php

namespace App\Livewire\Platform;

use App\Actions\Organizations\OrganizationAdministration;
use App\Enums\OrganizationStatus;
use App\Enums\QueueSessionStatus;
use App\Livewire\Concerns\Notifies;
use App\Models\Organization;
use App\Models\QueueSession;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The platform at a glance and founding organizations. Only totals and counts:
 * looking inside an organization means entering it, visibly.
 */
class Overview extends Component
{
    use Notifies, WithPagination;

    public string $name = '';

    public function boot(): void
    {
        Gate::authorize('platform');
    }

    public function create(OrganizationAdministration $administration): void
    {
        $this->validate(
            ['name' => ['required', 'string', 'max:120']],
            ['name.required' => 'Zadejte název organizace.'],
        );

        $this->attempt(function () use ($administration): void {
            $organization = $administration->create(['name' => trim($this->name)], auth()->user());
            $this->redirectRoute('platform.organization', $organization);
        });
    }

    public function render(): View
    {
        $organizations = Organization::query()
            ->withCount(['memberships', 'virtualQueues'])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(20);

        $ids = $organizations->getCollection()->modelKeys();

        // Named columns: database servers disagree on what a bare count(*) is called.
        $byOrganization = fn ($query) => $query
            ->whereIn('virtual_queues.organization_id', $ids)
            ->groupBy('virtual_queues.organization_id')
            ->selectRaw('virtual_queues.organization_id AS organization, COUNT(*) AS total')
            ->toBase()
            ->pluck('total', 'organization');

        return view('livewire.platform.overview', [
            'organizations' => $organizations,
            'servicePoints' => $byOrganization(ServicePoint::query()
                ->join('virtual_queues', 'virtual_queues.id', '=', 'service_points.virtual_queue_id')
                ->whereNull('service_points.archived_at')),
            'activeRuns' => $byOrganization(QueueSession::query()
                ->join('virtual_queues', 'virtual_queues.id', '=', 'queue_sessions.virtual_queue_id')
                ->where('queue_sessions.status', '!=', QueueSessionStatus::Closed)),
            'totals' => [
                'Organizace' => Organization::query()->count(),
                'Aktivní organizace' => Organization::query()->where('status', OrganizationStatus::Active)->count(),
                'Uživatelé' => User::query()->count(),
                'Fronty' => VirtualQueue::query()->count(),
                'Obslužná místa' => ServicePoint::query()->whereNull('archived_at')->count(),
            ],
        ]);
    }
}
