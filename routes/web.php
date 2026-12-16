<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Dev\CodeGalleryController;
use App\Http\Controllers\EventWebhookController;
use App\Http\Controllers\Executions\ExecutionController;
use App\Http\Controllers\Executions\ExecutionsController;
use App\Http\Controllers\Forms\FormController;
use App\Http\Controllers\Inbox\AssignmentController;
use App\Http\Controllers\Inbox\InboxController;
use App\Http\Controllers\Inbox\RespondController;
use App\Http\Controllers\Invitations\InvitationController;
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
use App\Http\Controllers\Workspaces;
use App\Http\Middleware\RememberCurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/dashboard')->name('home');

Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('auth')->name('invitations.show.accept');
Route::post('invitations/{token}/register', [InvitationController::class, 'register'])->name('invitations.show.register');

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

Route::get('forms/{key}', [FormController::class, 'show'])->name('forms.show');
Route::post('forms/{key}', [FormController::class, 'submit'])->name('forms.submit');

Route::get('approvals/{assignment}/{decision}', [RespondController::class, 'showApproval'])
    ->whereIn('decision', ['approve', 'reject'])
    ->middleware('throttle:30,1')
    ->name('approvals.respond');
Route::post('approvals/{assignment}/{decision}', [RespondController::class, 'answer'])
    ->whereIn('decision', ['approve', 'reject'])
    ->middleware('throttle:30,1')
    ->name('approvals.respond.answer');

Route::get('tasks/{assignment}', [RespondController::class, 'showTask'])
    ->middleware('throttle:30,1')
    ->name('tasks.respond');
Route::post('tasks/{assignment}', [RespondController::class, 'submit'])
    ->middleware('throttle:30,1')
    ->name('tasks.respond.submit');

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
    Route::get('inbox', [InboxController::class, 'index'])->name('inbox');
    Route::post('inbox/read', [InboxController::class, 'markAllRead'])->name('inbox.mark-all-read');
    Route::post('inbox/{notification}/open', [InboxController::class, 'open'])->name('inbox.open');
    Route::get('workflows/install/{token}', [Workflows\WorkflowInstallPageController::class, 'show'])
        ->middleware('throttle:30,1')->name('workflow-installs.show');
    Route::post('workflows/install/{token}', [Workflows\WorkflowInstallPageController::class, 'store'])
        ->middleware('throttle:30,1')->name('workflow-installs.show.install');
    Route::get('notifications', fn () => redirect()->route('inbox'))->name('notifications');

    Route::prefix('w/{workspace}')
        ->name('workspaces.')
        ->middleware(RememberCurrentWorkspace::class)
        ->scopeBindings()
        ->group(function () {
            Route::get('/', Workspaces\OverviewController::class)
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
            Route::get('runs', [ExecutionsController::class, 'index'])
                ->middleware('can:view-executions,workspace')->name('executions');
            Route::get('runs/{execution}', [ExecutionController::class, 'show'])
                ->middleware('can:view-executions,workspace')->name('executions.show')
                ->missing(fn (Request $request) => redirect()
                    ->route('workspaces.executions', $request->route('workspace'))
                    ->with('run_removed', true));
            Route::post('runs/{execution}/cancel', [ExecutionsController::class, 'cancel'])
                ->middleware('can:view-executions,workspace')->name('executions.cancel');
            Route::post('runs/{execution}/rerun', [ExecutionController::class, 'rerun'])
                ->middleware('can:view-executions,workspace')->name('executions.rerun');
            Route::get('runs/{execution}/files/{file}', [WorkflowFileController::class, 'download'])
                ->middleware('can:view-executions,workspace')->name('executions.files.download');
            Route::get('inbox', fn () => redirect()->route('inbox'))->name('inbox');
            Route::get('inbox/{assignment}', [AssignmentController::class, 'show'])
                ->middleware('can:view-own-assignments,workspace')->name('inbox.show');
            Route::post('inbox/{assignment}/approve', [AssignmentController::class, 'approve'])
                ->middleware('can:view-own-assignments,workspace')->name('inbox.approve');
            Route::post('inbox/{assignment}/reject', [AssignmentController::class, 'reject'])
                ->middleware('can:view-own-assignments,workspace')->name('inbox.reject');
            Route::post('inbox/{assignment}/submit', [AssignmentController::class, 'submit'])
                ->middleware('can:view-own-assignments,workspace')->name('inbox.submit');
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
