<?php

namespace App\Livewire\Users;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Destructive actions with their reasons: super admin only.
 */
class AuditTrail extends Component
{
    use WithPagination;

    public function mount(): void
    {
        $this->authorize('viewAny', User::class);
    }

    public function render(): View
    {
        $this->authorize('viewAny', User::class);

        return view('livewire.users.audit-trail', [
            'records' => AuditLog::query()->orderByDesc('id')->paginate(25),
        ]);
    }
}
