<?php

namespace App\Providers;

use App\Credentials\CredentialTypeRegistry;
use App\Credentials\Types\AiProvider;
use App\Credentials\Types\ApiToken;
use App\Credentials\Types\ChatWebhook;
use App\Credentials\Types\DelegatedAccessType;
use App\Credentials\Types\GenericOAuth;
use App\Credentials\Types\HttpBasic;
use App\Credentials\Types\McpOAuth;
use App\Credentials\Types\S3Storage;
use App\Credentials\Types\SearchApiKey;
use App\Credentials\Types\Smtp;
use App\Credentials\Types\WagRunApi;
use App\Enums\WorkspacePermission;
use App\Http\Controllers\Auth\AuthorizeAppController;
use App\Models\User;
use App\Models\Workspace;
use App\Services\WorkflowApi;
use App\Services\WorkflowFiles;
use App\Support\AddressAllowlist;
use App\Support\CurrentOrganization;
use App\Support\NetworkGuard;
use App\Support\OrganizationMemberships;
use App\Support\SharedAccountUserProvider;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(WorkflowFiles::class);
        $this->app->scoped(CurrentOrganization::class);
        $this->app->scoped(OrganizationMemberships::class);

        $this->app->singleton(CredentialTypeRegistry::class, function () {
            $registry = new CredentialTypeRegistry;

            $registry->register(new HttpBasic);
            $registry->register(new ApiToken);
            $registry->register(new AiProvider);
            $registry->register(new SearchApiKey);
            $registry->register(new Smtp);
            $registry->register(new ChatWebhook);
            $registry->register(new S3Storage);
            $registry->register(new GenericOAuth);
            $registry->register(new McpOAuth);
            $registry->register(new WagRunApi);
            $registry->register(new DelegatedAccessType);

            return $registry;
        });

    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();
        $this->configureDevCommands();
        $this->configurePassport();
        $this->configureUserProvider();
        $this->configureNetworkGuard();
        $this->configureOrganizationMemberships();
    }

    /**
     * A rolled back transaction may have undone a membership change that was
     * already looked up, so the memberships kept for this request are dropped.
     */
    protected function configureOrganizationMemberships(): void
    {
        Event::listen(TransactionRolledBack::class, fn () => app(OrganizationMemberships::class)->forget());
    }

    /**
     * `Http::guarded($workspace)`: refuse internal addresses the workspace's
     * allowlist doesn't permit, and pin each connection to the address
     * checked. Without a workspace, every internal address is refused.
     */
    protected function configureNetworkGuard(): void
    {
        Http::globalMiddleware(NetworkGuard::scopedMiddleware());

        PendingRequest::macro('guarded', function (?Workspace $workspace = null): PendingRequest {
            /** @var PendingRequest $this */
            return $this->withMiddleware(app(NetworkGuard::class)->middleware($workspace?->addressAllowlist() ?? new AddressAllowlist([])));
        });
    }

    /**
     * Credential lookups, such as a password reset's email, find shared
     * accounts only. It takes over the "eloquent" driver, rather than adding
     * its own, because Passport only works with providers of that name.
     */
    protected function configureUserProvider(): void
    {
        Auth::provider('eloquent', fn (Application $app, array $config) => new SharedAccountUserProvider($app->make('hash'), $config['model']));
    }

    /**
     * Personal access tokens for the REST API, with one scope per kind of
     * access, and the consent screen MCP clients such as Claude show when
     * they connect through OAuth.
     */
    protected function configurePassport(): void
    {
        Passport::tokensCan(WorkflowApi::scopes());
        Passport::authorizationView(fn (array $parameters): SymfonyResponse => app(AuthorizeAppController::class)->show(...$parameters)->toResponse(request()));
        Passport::personalAccessTokensExpireIn(now()->addYear());
    }

    /**
     * `composer run dev` (php artisan dev): workflow steps run on their own
     * "workflows" queue, and waits, schedule triggers and log cleanup need
     * the scheduler, so listen on both queues and run the scheduler too.
     */
    protected function configureDevCommands(): void
    {
        DevCommands::artisan('queue:listen --queue=workflows,default --tries=1 --timeout=0', 'queue');
        DevCommands::artisan('schedule:work', 'scheduler');
        DevCommands::artisan('reverb:start', 'reverb');
    }

    /**
     * Define the org-admin gate and one gate per workspace permission, so
     * routes can use `can:manage-secrets,workspace` and components can call
     * `$this->authorize('manage-secrets', $workspace)`.
     */
    protected function configureAuthorization(): void
    {
        Gate::define('org-admin', fn (User $user): bool => $user->isOrgAdmin());

        foreach (WorkspacePermission::cases() as $permission) {
            Gate::define(
                $permission->value,
                fn (User $user, Workspace $workspace): bool => $user->hasWorkspacePermission($workspace, $permission),
            );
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
