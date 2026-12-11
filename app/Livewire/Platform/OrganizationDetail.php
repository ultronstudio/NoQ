<?php

namespace App\Livewire\Platform;

use App\Actions\Organizations\ChangeOrganizationStatus;
use App\Actions\Organizations\Memberships;
use App\Actions\Organizations\OrganizationAdministration;
use App\Enums\AccountMailStatus;
use App\Enums\AuditAction;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Livewire\Concerns\EditsOrganizationProfile;
use App\Livewire\Concerns\Notifies;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\DemoGuard;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One organization from the platform's side: settings, pilot period, status,
 * its administrators and entering it.
 */
class OrganizationDetail extends Component
{
    use EditsOrganizationProfile, Notifies;

    #[Locked]
    public int $organizationId;

    public string $slug = '';

    /** Last day of the pilot (Y-m-d), empty for no limit. */
    public string $pilotEndsOn = '';

    public string $adminName = '';

    public string $adminEmail = '';

    /**
     * @var array{email: string, status: AccountMailStatus|null, url: string|null}|null
     */
    protected ?array $added = null;

    public function boot(): void
    {
        Gate::authorize('platform');
    }

    public function mount(Organization $organization): void
    {
        $this->organizationId = $organization->id;
        $this->fillProfile($organization);
        $this->slug = $organization->slug;
        $this->pilotEndsOn = $organization->pilot_ends_at?->setTimezone($organization->timezone)->format('Y-m-d') ?? '';
    }

    public function save(OrganizationAdministration $administration, ChangeOrganizationStatus $status): void
    {
        $organization = $this->organization();
        $this->slug = Str::lower(trim($this->slug));

        $this->validate([
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('organizations', 'slug')->ignore($organization->id)],
            'pilotEndsOn' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'slug.required' => 'Zadejte zkratku.',
            'slug.regex' => 'Zkratka smí obsahovat jen malá písmena bez diakritiky, číslice a pomlčky.',
            'slug.unique' => 'Tuto zkratku už používá jiná organizace.',
        ]);

        $attributes = $this->validatedProfile() + [
            'slug' => $this->slug,
            // The pilot runs to the end of that day where the organization is.
            'pilot_ends_at' => $this->pilotEndsOn === ''
                ? null
                : Carbon::createFromFormat('!Y-m-d', $this->pilotEndsOn, $this->timezone)?->endOfDay()->utc(),
        ];

        $this->attempt(function () use ($organization, $attributes, $administration, $status): void {
            $administration->update($organization, $attributes, auth()->user(), byPlatform: true);
            $this->storeLogo($organization, $administration);
            // A date already in the past stops the organization at once.
            $status->endExpiredPilot($organization);
        }, 'Organizace byla uložena.');
    }

    public function removeLogo(OrganizationAdministration $administration): void
    {
        $organization = $this->organization();

        $this->attempt(fn () => $administration->removeLogo($organization, auth()->user()), 'Logo bylo odstraněno.');
    }

    public function activate(ChangeOrganizationStatus $status): void
    {
        $organization = $this->organization();

        $this->attempt(fn () => $status($organization, OrganizationStatus::Active, auth()->user(), 'Obnovení provozu.'), 'Organizace je aktivní.');
    }

    public function suspend(string $reason, ChangeOrganizationStatus $status): void
    {
        $this->changeStatus(OrganizationStatus::Suspended, $reason, $status, 'Organizace byla pozastavena.');
    }

    public function archive(string $reason, ChangeOrganizationStatus $status): void
    {
        $this->changeStatus(OrganizationStatus::Archived, $reason, $status, 'Organizace byla archivována.');
    }

    /**
     * Adds an administrator: a new person, an existing account, or a member who is promoted.
     */
    public function addAdmin(Memberships $memberships): void
    {
        $organization = $this->organization();
        $this->adminEmail = Str::lower(trim($this->adminEmail));

        $this->validate(
            ['adminName' => ['nullable', 'string', 'max:255'], 'adminEmail' => ['required', 'email', 'max:255']],
            ['adminEmail.required' => 'Zadejte e-mail správce.'],
        );

        $member = User::query()->memberOf($organization->id)->where('email', $this->adminEmail)->first();

        if ($member === null && trim($this->adminName) === '' && ! User::query()->where('email', $this->adminEmail)->exists()) {
            $this->addError('adminName', 'Zadejte jméno nového správce.');

            return;
        }

        $this->attempt(function () use ($memberships, $organization, $member): void {
            if ($member !== null) {
                $memberships->changeRole($organization, $member, OrganizationRole::Admin, auth()->user());
                $this->added = ['email' => $member->email, 'status' => null, 'url' => null];
            } else {
                [$user, $delivery] = $memberships->add($organization, $this->adminName, $this->adminEmail, OrganizationRole::Admin, auth()->user());
                $this->added = ['email' => $user->email, 'status' => $delivery?->status, 'url' => $delivery?->url];
            }

            $this->reset('adminName', 'adminEmail');
        });
    }

    public function demoteAdmin(int $userId, Memberships $memberships): void
    {
        $organization = $this->organization();
        $user = User::query()->memberOf($organization->id)->findOrFail($userId);

        $this->attempt(fn () => $memberships->changeRole($organization, $user, OrganizationRole::Member, auth()->user()), 'Správce je nyní běžný člen.');
    }

    /**
     * Not impersonation: the administrator stays themself, a banner says where
     * they are, and entering and leaving are recorded in the organization's log.
     */
    public function enter(string $reason, Tenancy $tenancy): void
    {
        $organization = $this->organization();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $tenancy->enterSupport(auth()->user(), $organization);

        AuditLog::record(auth()->user(), AuditAction::SupportAccessStarted, $organization->name, $reason, null);
        AuditLog::record(auth()->user(), AuditAction::SupportAccessStarted, $organization->name, $reason, $organization->id);

        $this->redirectRoute('dashboard');
    }

    private function changeStatus(OrganizationStatus $to, string $reason, ChangeOrganizationStatus $status, string $message): void
    {
        $organization = $this->organization();

        if (($reason = $this->requiredReason($reason)) === null) {
            return;
        }

        $this->attempt(fn () => $status($organization, $to, auth()->user(), $reason), $message);
    }

    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->organizationId);
    }

    public function render(DemoGuard $demo): View
    {
        $organization = $this->organization();

        return view('livewire.platform.organization-detail', [
            'organization' => $organization,
            'isProtected' => $demo->protectsOrganization($organization),
            'hasLogo' => $organization->logo()->exists(),
            'timezones' => timezone_identifiers_list(),
            'admins' => Membership::query()->where('organization_id', $organization->id)
                ->where('role', OrganizationRole::Admin)->with('user')->orderBy('id')->get(),
            'counts' => [
                'Členové' => $organization->memberships()->count(),
                'Fronty' => $organization->virtualQueues()->count(),
            ],
            'added' => $this->added,
        ]);
    }
}
