<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Dev\CodeGalleryController;
use App\Http\Controllers\EventWebhookController;
use App\Http\Controllers\OAuthConnectionController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\SignInElsewhereController;
use App\Http\Controllers\SignInEmailController;
use App\Http\Controllers\SwitchOrganizationController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WorkflowExportController;
use App\Http\Controllers\WorkflowFileController;
use App\Http\Controllers\WorkflowInstallController;
use App\Http\Controllers\Workflows;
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
            Route::middleware('can:view-workflows,workspace')->group(function () {
                Route::get('workflows', [Workflows\WorkflowsController::class, 'index'])->name('workflows');
                Route::post('workflows', [Workflows\WorkflowsController::class, 'store'])->name('workflows.store');
                Route::post('workflows/import', [Workflows\WorkflowsController::class, 'import'])->name('workflows.import');
                Route::delete('workflows/{workflow}', [Workflows\WorkflowsController::class, 'destroy'])->name('workflows.destroy');
                Route::get('workflows/{workflow}', [Workflows\WorkflowEditorController::class, 'show'])->name('workflows.edit');
                Route::prefix('workflows/{workflow}')->name('workflows.edit.')->group(function () {
                    Route::post('focus', [Workflows\WorkflowEditorController::class, 'focus'])->name('focus');
                    Route::post('reload', [Workflows\WorkflowEditorController::class, 'reload'])->name('reload');
                    Route::post('sync', [Workflows\WorkflowEditorController::class, 'sync'])->name('sync');
                    Route::post('preview', [Workflows\WorkflowEditorController::class, 'preview'])->name('preview');
                    Route::post('preview-starting-value', [Workflows\WorkflowEditorController::class, 'previewStartingValue'])->name('preview-starting-value');
                    Route::controller(Workflows\CanvasController::class)->group(function () {
                        Route::post('connections', 'connect')->name('connect');
                        Route::patch('positions', 'move')->name('move');
                        Route::post('nodes', 'add')->name('add');
                        Route::post('remove', 'remove')->name('remove');
                        Route::post('copy', 'copy')->name('copy');
                        Route::post('cut', 'cut')->name('cut');
                        Route::post('paste', 'paste')->name('paste');
                        Route::post('duplicate', 'duplicate')->name('duplicate');
                        Route::post('undo', 'undo')->name('undo');
                        Route::post('redo', 'redo')->name('redo');
                    });
                    Route::prefix('nodes/{node}')->name('nodes.')->controller(Workflows\NodeSettingsController::class)->group(function () {
                        Route::put('/', 'update')->name('update');
                        Route::patch('id', 'rename')->name('id');
                        Route::post('rows', 'addRow')->name('rows.add');
                        Route::delete('rows', 'removeRow')->name('rows.remove');
                        Route::post('masking', 'addMaskPath')->name('masking.add');
                        Route::delete('masking', 'removeMaskPath')->name('masking.remove');
                        Route::post('dont-mask', 'dontMask')->name('dont-mask');
                        Route::post('check', 'check')->name('check');
                        Route::post('mcp-tools', 'mcpTools')->name('mcp-tools');
                        Route::post('ai-models', 'aiModels')->name('ai-models');
                        Route::post('connect-account', 'connectAccount')->name('connect-account');
                    });
                    Route::controller(Workflows\WorkflowSettingsController::class)->group(function () {
                        Route::put('settings', 'update')->name('settings');
                        Route::post('settings/reload', 'reload')->name('settings.reload');
                        Route::post('variables', 'storeVariable')->name('variables.store');
                        Route::put('variables/{name}', 'updateVariable')->name('variables.update');
                        Route::delete('variables/{name}', 'destroyVariable')->name('variables.destroy');
                    });
                    Route::controller(Workflows\PublishingController::class)->group(function () {
                        Route::post('publish', 'publish')->name('publish');
                        Route::post('discard', 'discard')->name('discard');
                        Route::post('rollback/{version}', 'rollback')->name('rollback');
                        Route::post('install/keep', 'keepInstall')->name('install.keep');
                        Route::post('install/cancel', 'cancelInstall')->name('install.cancel');
                    });
                    Route::post('run', [Workflows\RunController::class, 'run'])->name('run');
                    Route::post('test', [Workflows\RunController::class, 'test'])->name('test');
                });
            });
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
