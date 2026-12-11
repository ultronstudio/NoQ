<?php

namespace App\Livewire\Organization;

use App\Actions\Organizations\Memberships;
use App\Enums\AccountMailStatus;
use App\Enums\OrganizationRole;
use App\Livewire\Concerns\Notifies;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * People of one organization and invitations into it: its admins only.
 */
class Members extends Component
{
    use Notifies, WithPagination;

    #[Locked]
    public ?int $organizationId = null;

    #[Url]
    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $role = 'member';

    /**
     * Protected, so a link to hand over is rendered once and never reaches the snapshot.
     *
     * @var array{email: string, status: AccountMailStatus|null, url: string|null}|null
     */
    protected ?array $added = null;

    public function mount(Tenancy $tenancy): void
    {
        $this->organizationId = $tenancy->current()?->id;
        $this->organization();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function add(Memberships $memberships): void
    {
        $organization = $this->organization();
        $this->email = Str::lower(trim($this->email));

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(OrganizationRole::class)],
        ], [
            'name.required' => 'Zadejte jméno.',
            'email.required' => 'Zadejte e-mail.',
        ]);

        // Invitations send mail and reveal whether an address has an account.
        $key = 'noq:invite:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, 20)) {
            $this->notifyError('Příliš mnoho pozvánek najednou. Zkuste to za chvíli.');

            return;
        }

        RateLimiter::hit($key, 600);

        $this->attempt(function () use ($memberships, $organization): void {
            [$user, $delivery] = $memberships->add($organization, $this->name, $this->email, OrganizationRole::from($this->role), auth()->user());

            $this->added = ['email' => $user->email, 'status' => $delivery?->status, 'url' => $delivery?->url];
            $this->reset('name', 'email', 'role');
        });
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
        $search = mb_strtolower(trim($this->search));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $members = User::query()
            ->memberOf($organization->id)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(email) LIKE ?', [$like])))
            ->with([
                'memberships' => fn ($query) => $query->where('organization_id', $organization->id),
                'roleAssignments' => fn ($query) => $query->whereHas('virtualQueue', fn ($queue) => $queue->where('organization_id', $organization->id)),
                'roleAssignments.virtualQueue', 'roleAssignments.servicePoint',
            ])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15);

        return view('livewire.organization.members', [
            'organization' => $organization,
            'members' => $members,
            'added' => $this->added,
        ]);
    }
}
