<?php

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
use App\Http\Controllers\Workspaces;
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
            Route::get('/', Workspaces\OverviewController::class)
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
            Route::middleware('can:view-data-store,workspace')->controller(Workspaces\DataStoreController::class)->group(function () {
                Route::get('data-store', 'index')->name('data-store');
                Route::post('data-store', 'store')->name('data-store.store');
                Route::put('data-store/{entry}', 'update')->name('data-store.update');
                Route::patch('data-store/{entry}/read-only', 'toggleReadOnly')->name('data-store.read-only');
                Route::delete('data-store/{entry}', 'destroy')->name('data-store.destroy');
                Route::post('data-store/{entry}/items', 'storeItem')->name('data-store.items.store');
                Route::put('data-store/{entry}/items/{item}', 'updateItem')->name('data-store.items.update');
                Route::delete('data-store/{entry}/items/{item}', 'destroyItem')->name('data-store.items.destroy');
            });
            Route::middleware('can:view-secrets,workspace')->controller(Workspaces\SecretsController::class)->group(function () {
                Route::get('secrets', 'index')->name('secrets');
                Route::post('secrets', 'store')->name('secrets.store');
                Route::put('secrets/{secret}', 'update')->name('secrets.update');
                Route::delete('secrets/{secret}', 'destroy')->name('secrets.destroy');
                Route::post('secrets/{secret}/reveal', 'reveal')->name('secrets.reveal');
            });
            Route::middleware('can:view-credentials,workspace')->controller(Workspaces\CredentialsController::class)->group(function () {
                Route::get('credentials', 'index')->name('credentials');
                Route::post('credentials', 'store')->name('credentials.store');
                Route::post('credentials/connect', 'connectNew')->name('credentials.connect-new');
                Route::put('credentials/{credential}', 'update')->name('credentials.update');
                Route::delete('credentials/{credential}', 'destroy')->name('credentials.destroy');
                Route::post('credentials/{credential}/reveal/{field}', 'reveal')->name('credentials.reveal');
            });
            Route::get('credentials/{credential}/connect', [OAuthConnectionController::class, 'connect'])
                ->middleware('can:manage-credentials,workspace')->name('credentials.connect');
            Route::middleware('can:view-members,workspace')->controller(Workspaces\MembersController::class)->group(function () {
                Route::get('members', 'index')->name('members');
                Route::post('members', 'store')->name('members.store');
                Route::patch('members/{member}', 'update')->name('members.update');
                Route::delete('members/{member}', 'destroy')->name('members.destroy');
                Route::delete('invitations/{invitation}', 'revokeInvitation')->name('members.invitations.destroy');
            });
            Route::get('settings', [Workspaces\SettingsController::class, 'edit'])
                ->middleware('can:manage-settings,workspace')->name('settings');
            Route::put('settings', [Workspaces\SettingsController::class, 'update'])
                ->middleware('can:manage-settings,workspace')->name('settings.update');
            Route::get('audit', Workspaces\AuditController::class)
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
            Route::livewire('workspaces', 'pages::admin.workspaces')->name('workspaces');
            Route::livewire('users', 'pages::admin.users')->name('users');
            Route::livewire('settings', 'pages::admin.settings')->name('settings');
            Route::livewire('sign-in-providers', 'pages::admin.sign-in-providers')->name('sign-in-providers');
            Route::livewire('sign-in-providers/{provider}', 'pages::admin.sign-in-provider')->name('sign-in-provider');
            Route::redirect('sign-in-providers/{provider}/delegated-access', '/admin/sign-in-providers/{provider}#delegated-access')->name('delegated-access');
            Route::livewire('email', 'pages::admin.email')->name('email');
            Route::livewire('masking', 'pages::admin.masking')->name('masking');
            Route::livewire('custom-nodes', 'pages::admin.custom-nodes')->name('custom-nodes');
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
