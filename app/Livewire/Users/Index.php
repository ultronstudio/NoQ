<?php

namespace App\Livewire\Users;

use App\Actions\Organizations\Memberships;
use App\Actions\Users\AccountLinks;
use App\Actions\Users\UserAdministration;
use App\Enums\AccountLinkPurpose;
use App\Enums\AccountMailStatus;
use App\Enums\AuditAction;
use App\Enums\OrganizationRole;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Platform-wide account directory: platform administrators only. Queue details
 * are shown only for the organization the administrator is working in.
 */
class Index extends Component
{
    use Notifies, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = 'all';

    #[Url]
    public string $type = 'all';

    public string $name = '';

    public string $email = '';

    /**
     * Protected properties are not part of the snapshot: a link to hand over
     * is rendered once, in the response that created it.
     *
     * @var array{email: string, status: AccountMailStatus, url: string|null}|null
     */
    protected ?array $created = null;

    /** Organization the new account joins; null for none. */
    public ?int $organizationId = null;

    #[Locked]
    public ?int $contextOrganizationId = null;

    public function mount(Tenancy $tenancy): void
    {
        $this->authorize('viewAny', User::class);

        $this->contextOrganizationId = $this->organizationId = $tenancy->current()?->id;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'type'], true)) {
            $this->resetPage();
        }
    }

    public function create(UserAdministration $users, AccountLinks $links, Memberships $memberships): void
    {
        $this->authorize('manage', User::class);

        $this->email = Str::lower(trim($this->email));

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ], [
            'name.required' => 'Zadejte jméno.',
            'email.required' => 'Zadejte e-mail.',
            'email.email' => 'Zadejte platný e-mail.',
            'email.unique' => 'Účet s tímto e-mailem už existuje.',
        ]);

        $organization = $this->organizationId === null ? null : Organization::query()->findOrFail($this->organizationId);

        $this->attempt(function () use ($users, $links, $memberships, $organization): void {
            if ($organization === null) {
                $user = $users->invite($this->name, $this->email);
                // A brand new account has no access yet, so its link may be shown when mail fails.
                $delivery = $links->send($user, AccountLinkPurpose::Invitation, handOverIfUndelivered: true);
            } else {
                [$user, $delivery] = $memberships->add($organization, $this->name, $this->email, OrganizationRole::Member, auth()->user());
            }

            AuditLog::record(auth()->user(), AuditAction::InvitationSent, $user->email, 'Vytvoření účtu.', null);

            $this->created = ['email' => $user->email, 'status' => $delivery->status, 'url' => $delivery->url];
            $this->reset('name', 'email');
        });
    }

    public function render(): View
    {
        $this->authorize('viewAny', User::class);

        $search = mb_strtolower(trim($this->search));
        $context = $this->contextOrganizationId;
        $inContext = fn ($query) => $query->whereHas('virtualQueue', fn ($queue) => $queue->inOrganization($context));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $users = User::query()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(email) LIKE ?', [$like])))
            ->when($this->status === 'active', fn (Builder $query) => $query->whereNull('deactivated_at')->where('activation_pending', false))
            ->when($this->status === 'pending', fn (Builder $query) => $query->whereNull('deactivated_at')->where('activation_pending', true))
            ->when($this->status === 'inactive', fn (Builder $query) => $query->whereNotNull('deactivated_at'))
            ->when($this->type === 'super_admin', fn (Builder $query) => $query->where('is_super_admin', true))
            ->when($this->type === 'owner', fn (Builder $query) => $query->whereHas('virtualQueues'))
            ->when($this->type === 'delegated', fn (Builder $query) => $query->whereHas('roleAssignments'))
            ->withCount(['virtualQueues' => fn ($query) => $query->inOrganization($context)])
            ->with([
                'memberships.organization',
                'roleAssignments' => fn ($query) => $inContext($query),
                'roleAssignments.virtualQueue', 'roleAssignments.servicePoint',
            ])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15);

        return view('livewire.users.index', [
            'users' => $users,
            'created' => $this->created,
            'organizations' => Organization::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
