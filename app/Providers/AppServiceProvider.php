<?php

namespace App\Providers;

use App\Enums\Instance;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    private function configureGates(): void
    {
        Gate::define('platform', fn (User $user): bool => $user->is_super_admin);

        Gate::define('manage-current-organization', function (User $user): bool {
            $organization = app(Tenancy::class)->current();

            return $organization !== null && $user->administersOrganization($organization->id);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureInstance();
        $this->configureGates();

        Blade::directive(
            'logo',
            fn (string $expression): string => "<?php echo app(\\App\\Support\\Logo::class)->render({$expression}); ?>",
        );
    }

    private function configureInstance(): void
    {
        if (Instance::isPublicDeployment()) {
            config(['app.debug' => false]);

            if (str_starts_with(config()->string('app.url'), 'https://')) {
                URL::forceScheme('https');
            }
        }

        if (Instance::current() === Instance::Demo) {
            // The public demo never talks to the outside world.
            config(['mail.default' => 'array', 'broadcasting.default' => 'null']);
        }

        $proxies = config('noq.trusted_proxies');

        if (is_string($proxies) && $proxies !== '') {
            TrustProxies::at($proxies);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
