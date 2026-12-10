<?php

namespace App\Livewire\Users;

use App\Actions\Users\UserAdministration;
use App\Livewire\Concerns\Notifies;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Global account directory: super admin only.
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
     * Protected properties are not part of the snapshot: the temporary
     * password is rendered once, in the response that created it.
     *
     * @var array{email: string, password: string}|null
     */
    protected ?array $created = null;

    public function mount(): void
    {
        $this->authorize('viewAny', User::class);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'type'], true)) {
            $this->resetPage();
        }
    }

    public function create(UserAdministration $users): void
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

        $this->attempt(function () use ($users): void {
            [$user, $password] = $users->create($this->name, $this->email);

            $this->created = ['email' => $user->email, 'password' => $password];
            $this->reset('name', 'email');
        });
    }

    public function render(): View
    {
        $this->authorize('viewAny', User::class);

        $search = mb_strtolower(trim($this->search));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $users = User::query()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(email) LIKE ?', [$like])))
            ->when($this->status === 'active', fn (Builder $query) => $query->whereNull('deactivated_at'))
            ->when($this->status === 'inactive', fn (Builder $query) => $query->whereNotNull('deactivated_at'))
            ->when($this->type === 'super_admin', fn (Builder $query) => $query->where('is_super_admin', true))
            ->when($this->type === 'owner', fn (Builder $query) => $query->whereHas('virtualQueues'))
            ->when($this->type === 'delegated', fn (Builder $query) => $query->whereHas('roleAssignments'))
            ->withCount('virtualQueues')
            ->with(['roleAssignments.virtualQueue', 'roleAssignments.servicePoint'])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15);

        return view('livewire.users.index', ['users' => $users, 'created' => $this->created]);
    }
}
