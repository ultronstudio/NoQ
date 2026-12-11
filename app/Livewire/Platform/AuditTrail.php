<?php

namespace App\Livewire\Platform;

use App\Models\AuditLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Events of the platform itself. An organization's own records are read inside
 * the organization.
 */
class AuditTrail extends Component
{
    use WithPagination;

    public function boot(): void
    {
        Gate::authorize('platform');
    }

    public function render(): View
    {
        return view('livewire.users.audit-trail', [
            'records' => AuditLog::query()->where('is_platform', true)->orderByDesc('id')->paginate(25),
            'timezone' => config()->string('noq.default_timezone'),
        ]);
    }
}
