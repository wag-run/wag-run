<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Dev\CodeGalleryController;
use App\Http\Controllers\EventWebhookController;
use App\Http\Controllers\OAuthConnectionController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\Prototype;
use App\Http\Controllers\SignInElsewhereController;
use App\Http\Controllers\SignInEmailController;
use App\Http\Controllers\SwitchOrganizationController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WorkflowExportController;
use App\Http\Controllers\WorkflowFileController;
use App\Http\Controllers\WorkflowInstallController;
use App\Http\Middleware\RememberCurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/dashboard')->name('home');

Route::livewire('invitations/{token}', 'pages::invitations.show')->name('invitations.show');

Route::any('hooks/{key}', WebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.receive');

Route::post('integrations/events/{key}', EventWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('integrations.events');

Route::post('workflows/install', WorkflowInstallController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:20,1')
    ->name('workflow-installs.store');

Route::livewire('forms/{key}', 'pages::forms.show')->name('forms.show');

Route::livewire('approvals/{assignment}/{decision}', 'pages::inbox.respond')
    ->whereIn('decision', ['approve', 'reject'])
    ->middleware('throttle:30,1')
    ->name('approvals.respond');

Route::livewire('tasks/{assignment}', 'pages::inbox.respond')
    ->middleware('throttle:30,1')
    ->name('tasks.respond');

Route::middleware('guest')->group(function () {
    Route::post('login/email', [SignInEmailController::class, 'store'])->name('login.email');
    Route::delete('login/email', [SignInEmailController::class, 'destroy'])->name('login.email.destroy');
    Route::post('login/organization', [SignInEmailController::class, 'chooseOrganization'])->name('login.organization');
});

Route::middleware(['guest', 'throttle:30,1'])->prefix('auth/oidc/{provider}')->name('oidc.')->group(function () {
    Route::get('redirect', [OidcController::class, 'redirect'])->name('redirect');
    Route::get('callback', [OidcController::class, 'callback'])->name('callback');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('organizations/{organization}/switch', SwitchOrganizationController::class)->name('organizations.switch');
    Route::post('organizations/{organization}/sign-in', SignInElsewhereController::class)->name('organizations.sign-in');
    Route::get('integrations/oauth/{type}/callback', [OAuthConnectionController::class, 'callback'])
        ->middleware('throttle:30,1')->name('integrations.oauth.callback');
    Route::livewire('inbox', 'pages::inbox.index')->name('inbox');
    Route::livewire('workflows/install/{token}', 'pages::workflows.install')
        ->middleware('throttle:30,1')->name('workflow-installs.show');
    Route::get('notifications', fn () => redirect()->route('inbox'))->name('notifications');

    Route::prefix('w/{workspace}')
        ->name('workspaces.')
        ->middleware(RememberCurrentWorkspace::class)
        ->scopeBindings()
        ->group(function () {
            Route::livewire('/', 'pages::workspaces.overview')
                ->middleware('can:view-own-assignments,workspace')->name('show');
            Route::livewire('workflows', 'pages::workflows.index')
                ->middleware('can:view-workflows,workspace')->name('workflows');
            Route::livewire('workflows/{workflow}', 'pages::workflows.edit')
                ->middleware('can:view-workflows,workspace')->name('workflows.edit');
            Route::get('workflows/{workflow}/export', WorkflowExportController::class)
                ->middleware('can:view-workflows,workspace')->name('workflows.export');
            Route::livewire('runs', 'pages::executions.index')
                ->middleware('can:view-executions,workspace')->name('executions');
            Route::livewire('runs/{execution}', 'pages::executions.show')
                ->middleware('can:view-executions,workspace')->name('executions.show')
                ->missing(fn (Request $request) => redirect()
                    ->route('workspaces.executions', $request->route('workspace'))
                    ->with('run_removed', true));
            Route::get('runs/{execution}/files/{file}', [WorkflowFileController::class, 'download'])
                ->middleware('can:view-executions,workspace')->name('executions.files.download');
            Route::get('inbox', fn () => redirect()->route('inbox'))->name('inbox');
            Route::livewire('inbox/{assignment}', 'pages::inbox.show')
                ->middleware('can:view-own-assignments,workspace')->name('inbox.show');
            Route::livewire('data-store', 'pages::workspaces.data-store')
                ->middleware('can:view-data-store,workspace')->name('data-store');
            Route::livewire('secrets', 'pages::workspaces.secrets')
                ->middleware('can:view-secrets,workspace')->name('secrets');
            Route::livewire('credentials', 'pages::workspaces.credentials')
                ->middleware('can:view-credentials,workspace')->name('credentials');
            Route::get('credentials/{credential}/connect', [OAuthConnectionController::class, 'connect'])
                ->middleware('can:manage-credentials,workspace')->name('credentials.connect');
            Route::livewire('members', 'pages::workspaces.members')
                ->middleware('can:view-members,workspace')->name('members');
            Route::livewire('settings', 'pages::workspaces.settings')
                ->middleware('can:manage-settings,workspace')->name('settings');
            Route::livewire('audit', 'pages::workspaces.audit')
                ->middleware('can:view-audit-log,workspace')->name('audit');

            // Prototype: the workflows list and canvas on Inertia, React and React Flow.
            Route::prefix('react/workflows')
                ->name('react.workflows')
                ->middleware('can:view-workflows,workspace')
                ->group(function () {
                    Route::get('/', [Prototype\WorkflowController::class, 'index']);
                    Route::post('/', [Prototype\WorkflowController::class, 'store'])->name('.store');
                    Route::delete('{workflow}', [Prototype\WorkflowController::class, 'destroy'])->name('.destroy');
                    Route::get('{workflow}', [Prototype\WorkflowEditorController::class, 'show'])->name('.edit');
                    Route::post('{workflow}/connect', [Prototype\WorkflowEditorController::class, 'connect'])->name('.connect');
                    Route::patch('{workflow}/positions', [Prototype\WorkflowEditorController::class, 'move'])->name('.move');
                    Route::post('{workflow}/nodes', [Prototype\WorkflowEditorController::class, 'add'])->name('.add');
                    Route::post('{workflow}/remove', [Prototype\WorkflowEditorController::class, 'remove'])->name('.remove');
                    Route::patch('{workflow}/rename', [Prototype\WorkflowEditorController::class, 'rename'])->name('.rename');
                    Route::post('{workflow}/undo', [Prototype\WorkflowEditorController::class, 'undo'])->name('.undo');
                    Route::post('{workflow}/redo', [Prototype\WorkflowEditorController::class, 'redo'])->name('.redo');
                    Route::post('{workflow}/publish', [Prototype\WorkflowEditorController::class, 'publish'])->name('.publish');
                });
        });

    Route::prefix('admin')
        ->name('admin.')
        ->middleware('can:org-admin')
        ->group(function () {
            Route::get('workspaces', [Admin\WorkspacesController::class, 'index'])->name('workspaces');
            Route::post('workspaces', [Admin\WorkspacesController::class, 'store'])->name('workspaces.store');
            Route::put('workspaces/{workspace}', [Admin\WorkspacesController::class, 'update'])->name('workspaces.update');
            Route::delete('workspaces/{workspace}', [Admin\WorkspacesController::class, 'destroy'])->name('workspaces.destroy');

            Route::get('users', [Admin\UsersController::class, 'index'])->name('users');
            Route::post('users/invitations', [Admin\UsersController::class, 'invite'])->name('users.invite');
            Route::delete('users/invitations/{invitation}', [Admin\UsersController::class, 'revoke'])->name('users.invitations.destroy');
            Route::post('users/{user}/promote', [Admin\UsersController::class, 'promote'])->name('users.promote');
            Route::post('users/{user}/demote', [Admin\UsersController::class, 'demote'])->name('users.demote');
            Route::post('users/{user}/deactivate', [Admin\UsersController::class, 'deactivate'])->name('users.deactivate');
            Route::post('users/{user}/reactivate', [Admin\UsersController::class, 'reactivate'])->name('users.reactivate');
            Route::post('users/{user}/reset-two-factor', [Admin\UsersController::class, 'resetTwoFactor'])->name('users.reset-two-factor');
            Route::post('users/{user}/reset-link', [Admin\UsersController::class, 'resetLink'])->name('users.reset-link');
            Route::delete('users/{user}', [Admin\UsersController::class, 'destroy'])->name('users.destroy');

            Route::get('settings', [Admin\SettingsController::class, 'edit'])->name('settings');
            Route::put('settings', [Admin\SettingsController::class, 'update'])->name('settings.update');

            Route::get('sign-in-providers', [Admin\SignInProvidersController::class, 'index'])->name('sign-in-providers');
            Route::post('sign-in-providers', [Admin\SignInProvidersController::class, 'store'])->name('sign-in-providers.store');
            Route::put('sign-in-providers/sign-in-methods', [Admin\SignInProvidersController::class, 'saveSignInMethods'])->name('sign-in-providers.sign-in-methods');
            Route::get('sign-in-providers/{provider}', [Admin\SignInProviderController::class, 'show'])->name('sign-in-provider');
            Route::put('sign-in-providers/{provider}', [Admin\SignInProviderController::class, 'update'])->name('sign-in-provider.update');
            Route::delete('sign-in-providers/{provider}', [Admin\SignInProviderController::class, 'destroy'])->name('sign-in-provider.destroy');
            Route::patch('sign-in-providers/{provider}/enabled', [Admin\SignInProviderController::class, 'setEnabled'])->name('sign-in-provider.enabled');
            Route::post('sign-in-providers/{provider}/test', [Admin\SignInProviderController::class, 'test'])->name('sign-in-provider.test');
            Route::post('sign-in-providers/{provider}/domains', [Admin\SignInProviderController::class, 'addDomain'])->name('sign-in-provider.domains.store');
            Route::post('sign-in-providers/{provider}/domains/{domain}/check', [Admin\SignInProviderController::class, 'checkDomain'])->name('sign-in-provider.domains.check');
            Route::delete('sign-in-providers/{provider}/domains/{domain}', [Admin\SignInProviderController::class, 'deleteDomain'])->name('sign-in-provider.domains.destroy');
            Route::post('sign-in-providers/{provider}/delegated-access', [Admin\DelegatedAccessController::class, 'store'])->name('delegated-access.store');
            Route::get('sign-in-providers/{provider}/delegated-access', fn (string $provider) => redirect('/admin/sign-in-providers/'.$provider.'#delegated-access'))->name('delegated-access');
            Route::post('sign-in-providers/{provider}/delegated-access/try', [Admin\DelegatedAccessController::class, 'tryAsMe'])->name('delegated-access.try');
            Route::put('sign-in-providers/{provider}/delegated-access/{entry}', [Admin\DelegatedAccessController::class, 'update'])->name('delegated-access.update');
            Route::delete('sign-in-providers/{provider}/delegated-access/{entry}', [Admin\DelegatedAccessController::class, 'destroy'])->name('delegated-access.destroy');

            Route::get('email', [Admin\EmailController::class, 'edit'])->name('email');
            Route::put('email', [Admin\EmailController::class, 'update'])->name('email.update');
            Route::post('email/test', [Admin\EmailController::class, 'test'])->name('email.test');

            Route::get('masking', [Admin\MaskingController::class, 'edit'])->name('masking');
            Route::post('masking', [Admin\MaskingController::class, 'store'])->name('masking.store');
            Route::delete('masking/{index}', [Admin\MaskingController::class, 'destroy'])->whereNumber('index')->name('masking.destroy');

            Route::get('custom-nodes', [Admin\CustomNodesController::class, 'index'])->name('custom-nodes');
            Route::post('custom-nodes/read', [Admin\CustomNodesController::class, 'read'])->name('custom-nodes.read');
            Route::post('custom-nodes', [Admin\CustomNodesController::class, 'store'])->name('custom-nodes.store');
            Route::put('custom-nodes/{import}', [Admin\CustomNodesController::class, 'update'])->whereNumber('import')->name('custom-nodes.update');
            Route::delete('custom-nodes/{import}', [Admin\CustomNodesController::class, 'destroy'])->whereNumber('import')->name('custom-nodes.destroy');
            Route::get('audit', function (Request $request) {
                $workspaces = $request->user()->accessibleWorkspaces();
                $workspace = $workspaces->firstWhere('id', $request->user()->current_workspace_id) ?? $workspaces->first();

                return $workspace
                    ? redirect()->route('workspaces.audit', [$workspace, 'scope' => 'organization'])
                    : redirect()->route('admin.workspaces');
            })->name('audit');
        });
});

require __DIR__.'/settings.php';

/*
 * TEMPORARY, local only: galleries for comparing Flux with its React
 * replacements during the move to React. Remove once it's done.
 * /dev/flux and /dev/ui: every Flux component the app uses, and the kit.
 * /dev/code and /dev/code-flux: the code widgets, React and Blade.
 */
if (app()->isLocal()) {
    Route::view('dev/flux', 'dev.flux-gallery');

    Route::get('dev/ui', function () {
        Inertia::setRootView('dev.ui-gallery-root');

        return Inertia::render('dev/ui-gallery');
    });

    Route::get('dev/code', [CodeGalleryController::class, 'show']);
    Route::post('dev/code/preview', [CodeGalleryController::class, 'preview']);
    Route::livewire('dev/code-flux', 'pages::dev.code-flux');
}
