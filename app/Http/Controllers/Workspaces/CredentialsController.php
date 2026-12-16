<?php

namespace App\Http\Controllers\Workspaces;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;
use App\Credentials\CredentialTypeRegistry;
use App\Credentials\OAuthCredentialType;
use App\Http\Controllers\Controller;
use App\Models\Credential;
use App\Models\Workspace;
use App\Services\OAuthConnections;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * A workspace's credentials. Secret fields never go to the page: those who
 * manage them fetch one on demand through reveal(), which audits it.
 */
class CredentialsController extends Controller
{
    public function __construct(private CredentialTypeRegistry $registry) {}

    public function index(Request $request, Workspace $workspace): Response
    {
        $canManage = $request->user()->can('manage-credentials', $workspace);
        $credentials = $workspace->credentials()->orderBy('description')->get();

        $workflowsByCredential = [];
        foreach ($workspace->workflows()->with('publishedVersion')->orderBy('name')->get() as $workflow) {
            foreach ($workflow->credentialIds() as $credentialId) {
                $workflowsByCredential[$credentialId][] = [
                    'id' => $workflow->id,
                    'name' => $workflow->name,
                    'url' => route('workspaces.workflows.edit', [$workspace, $workflow]),
                ];
            }
        }

        $types = $this->creatableTypes();
        foreach ($credentials as $credential) {
            $types[$credential->type] ??= $credential->credentialType();
        }

        return Inertia::render('workspaces/credentials', [
            'title' => __('common.credentials').' · '.$workspace->name,
            'canManage' => $canManage,
            'oauthStatus' => session('oauth_status'),
            'oauthError' => session('oauth_error'),
            'credentials' => $credentials->map(fn (Credential $credential): array => $this->credentialProps($workspace, $credential, $canManage, $workflowsByCredential[$credential->id] ?? []))->values(),
            'types' => collect($types)->map(fn (CredentialType $type): array => $this->typeProps($type))->all(),
            'creatableTypes' => array_keys($this->creatableTypes()),
            'storeUrl' => route('workspaces.credentials.store', $workspace),
            'connectUrl' => route('workspaces.credentials.connect-new', $workspace),
        ]);
    }

    public function store(Request $request, Workspace $workspace): SymfonyResponse
    {
        Gate::authorize('manage-credentials', $workspace);

        return $this->save($request, $workspace, null);
    }

    public function update(Request $request, Workspace $workspace, string $credential): SymfonyResponse
    {
        Gate::authorize('manage-credentials', $workspace);

        return $this->save($request, $workspace, $workspace->credentials()->findOrFail($credential));
    }

    /**
     * Connect a new account of a type whose app is set up in the
     * environment, such as GitHub: off to the provider, and back to this
     * page with the new setting listed.
     */
    public function connectNew(Request $request, Workspace $workspace, OAuthConnections $connections): SymfonyResponse
    {
        Gate::authorize('manage-credentials', $workspace);

        $type = $this->selectedType((string) $request->input('type'));
        abort_unless($type instanceof OAuthCredentialType && $type->connectsWithoutDetails() && $type->isConfigured(), 404);

        return Inertia::location($connections->beginForWorkspace($type, $workspace, $request->user()));
    }

    /**
     * Return one secret field of a setting to the browser, and audit the reveal.
     */
    public function reveal(Workspace $workspace, string $credential, string $field): JsonResponse
    {
        Gate::authorize('reveal-secrets', $workspace);

        $credential = $workspace->credentials()->findOrFail($credential);

        abort_unless(in_array($field, $credential->credentialType()->secretFieldNames(), true), 404);

        Audit::record('credential.revealed', $credential, $workspace, ['field' => $field]);

        return response()->json(['value' => $credential->config[$field] ?? null]);
    }

    public function destroy(Workspace $workspace, string $credential): RedirectResponse
    {
        Gate::authorize('manage-credentials', $workspace);

        $credential = $workspace->credentials()->findOrFail($credential);
        $credential->delete();

        Audit::record('credential.deleted', $credential, $workspace);
        Inertia::flash('toast', ['text' => __('workspaces.credentials.credential_deleted')]);

        return back();
    }

    private function save(Request $request, Workspace $workspace, ?Credential $existing): SymfonyResponse
    {
        $creatable = array_keys(array_filter($this->creatableTypes(), fn (CredentialType $type) => ! ($type instanceof OAuthCredentialType && $type->connectsWithoutDetails())));

        $request->validate([
            'type' => ['required', Rule::in($existing ? [$existing->type] : $creatable)],
            'description' => ['required', 'string', 'max:255',
                Rule::unique('credentials', 'description')->where('workspace_id', $workspace->id)->ignore($existing?->id)],
        ], ['description.unique' => __('workspaces.credentials.another_setting_has_this_description')]);

        $type = $this->registry->get($request->input('type'));
        $keepingSecrets = $existing && $existing->type === $type->key();

        $rules = $type->rules();
        if ($keepingSecrets) {
            foreach ($type->fields() as $field) {
                if ($field->secret) {
                    $rules["config.{$field->name}"] = ['nullable', ...array_slice($field->rules(), 1)];
                }
            }
        }
        if ($rules !== []) {
            $request->validate($rules, [], collect($type->fields())->mapWithKeys(fn (CredentialField $field) => ["config.{$field->name}" => $field->label])->all());
        }

        $input = (array) $request->input('config', []);
        $config = $keepingSecrets ? $type->keptOnSave($existing->config) : [];
        foreach ($type->fields() as $field) {
            $value = $input[$field->name] ?? null;
            $config[$field->name] = $field->secret && blank($value) && $keepingSecrets
                ? ($existing->config[$field->name] ?? null)
                : (filled($value) ? $value : null);
        }

        $credential = $existing ?? new Credential;
        $credential->workspace_id = $workspace->id;
        $credential->fill([
            'type' => $type->key(),
            'description' => trim((string) $request->input('description')),
            'config' => $config,
        ])->save();

        Audit::record($existing ? 'credential.updated' : 'credential.created', $credential, $workspace, ['type' => $type->key()]);

        if ($type instanceof OAuthCredentialType && ! OAuthCredentialType::isConnected($credential)) {
            return Inertia::location(route('workspaces.credentials.connect', [$workspace, $credential]));
        }

        Inertia::flash('toast', ['text' => __('workspaces.credentials.credential_saved'), 'variant' => 'success']);

        return back();
    }

    /**
     * @return array<string, CredentialType>
     */
    private function creatableTypes(): array
    {
        return array_filter($this->registry->all(), fn (CredentialType $type) => $type->creatable());
    }

    private function selectedType(string $key): CredentialType
    {
        return $this->registry->has($key) ? $this->registry->get($key) : $this->registry->get('api_token');
    }

    /**
     * What the form needs to know about a type: its fields and, for OAuth
     * types, how connecting works.
     *
     * @return array<string, mixed>
     */
    private function typeProps(CredentialType $type): array
    {
        $isOAuth = $type instanceof OAuthCredentialType;

        return [
            'key' => $type->key(),
            'label' => $type->label(),
            'description' => $type->description(),
            'fields' => array_map(fn (CredentialField $field): array => [
                'name' => $field->name,
                'label' => $field->label,
                'type' => $field->type,
                'secret' => $field->secret,
                'multiline' => $field->multiline,
                'help' => $field->help,
                'options' => collect($field->options)->map(fn (string $label, string $value): array => ['value' => (string) $value, 'label' => $label])->values()->all(),
            ], $type->fields()),
            'defaults' => $type->defaults(),
            'isOAuth' => $isOAuth,
            'connectsWithoutDetails' => $isOAuth && $type->connectsWithoutDetails(),
            'isConfigured' => $isOAuth && $type->isConfigured(),
            'environmentKeys' => $isOAuth ? implode(' and ', $type->environmentKeys()) : null,
            'callbackUrl' => $isOAuth && $type->fields() !== [] ? $type->callbackUrl() : null,
        ];
    }

    /**
     * A credential as its row shows it. Secret fields are only named, never
     * sent; the edit form starts from the non-secret values.
     *
     * @param  list<array{id: string, name: string, url: string}>  $usedBy
     * @return array<string, mixed>
     */
    private function credentialProps(Workspace $workspace, Credential $credential, bool $canManage, array $usedBy): array
    {
        $type = $credential->credentialType();
        $isOAuth = $type instanceof OAuthCredentialType;

        $fields = [];
        foreach ($type->fields() as $field) {
            $value = $credential->config[$field->name] ?? null;

            if (! $field->required && blank($value)) {
                continue;
            }

            $fields[] = [
                'name' => $field->name,
                'label' => $field->label,
                'secret' => $field->secret,
                'value' => match (true) {
                    $field->secret => null,
                    $field->type === 'select' => $field->options[$value ?? ''] ?? '—',
                    default => $value ?? '—',
                },
                'isSelect' => $field->type === 'select',
                'revealUrl' => $field->secret ? route('workspaces.credentials.reveal', [$workspace, $credential->id, $field->name]) : null,
            ];
        }

        return [
            'id' => $credential->id,
            'description' => $credential->description,
            'type' => $credential->type,
            'typeLabel' => $type->label(),
            'fields' => $fields,
            'isOAuth' => $isOAuth,
            'connected' => $isOAuth && OAuthCredentialType::isConnected($credential),
            'account' => $isOAuth ? ($credential->config['account'] ?? null) : null,
            'usedBy' => $usedBy,
            'connectUrl' => $isOAuth ? route('workspaces.credentials.connect', [$workspace, $credential]) : null,
            'updateUrl' => route('workspaces.credentials.update', [$workspace, $credential->id]),
            'destroyUrl' => route('workspaces.credentials.destroy', [$workspace, $credential->id]),
            'editConfig' => $canManage
                ? collect($type->defaults())
                    ->mapWithKeys(fn ($default, $name) => [$name => in_array($name, $type->secretFieldNames(), true) ? '' : ($credential->config[$name] ?? $default)])
                    ->all()
                : null,
        ];
    }
}
