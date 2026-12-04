<?php

use App\Credentials\Types\OidcExchange;
use App\Models\Credential;
use App\Models\Organization;
use App\Models\PersonalConnection;
use App\Models\Workflow;
use App\Services\OidcTokenExchange;
use App\Services\PersonalConnections;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * The signed-in person's own connections: the credentials in their
 * workspaces that each person connects for themselves, whether they have
 * connected each, and which workflows can then act as them.
 */
new class extends Component {
    /**
     * The credentials this person can have a connection of their own to,
     * in the workspaces they belong to.
     *
     * @return Collection<int, Credential>
     */
    #[Computed]
    public function credentials(): Collection
    {
        $workspaces = Auth::user()->accessibleWorkspacesIn(Organization::current());

        return Credential::query()
            ->with('workspace')
            ->whereIn('workspace_id', $workspaces->modelKeys())
            ->where(fn ($query) => $query->where('per_person', true)->orWhere('type', OidcExchange::KEY))
            ->orderBy('description')
            ->get();
    }

    /**
     * This person's connections, keyed by credential ID.
     *
     * @return Collection<string, PersonalConnection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return PersonalConnection::query()
            ->where('user_id', Auth::id())
            ->whereIn('credential_id', $this->credentials->modelKeys())
            ->get()
            ->keyBy('credential_id');
    }

    /**
     * The workflows that use each credential, in the draft or the
     * published version, keyed by credential ID.
     *
     * @return array<string, list<string>>
     */
    #[Computed]
    public function workflowsByCredential(): array
    {
        $usage = [];
        $workflows = Workflow::query()
            ->with('publishedVersion')
            ->whereIn('workspace_id', $this->credentials->pluck('workspace_id')->unique()->all())
            ->orderBy('name')
            ->get();

        foreach ($workflows as $workflow) {
            foreach ($workflow->credentialIds() as $credentialId) {
                $usage[$credentialId][] = $workflow->name;
            }
        }

        return $usage;
    }

    /**
     * Why a Company sign-in credential can't act as this person yet, or
     * null when it can.
     */
    public function signInProblem(Credential $credential): ?string
    {
        return app(OidcTokenExchange::class)->unavailableBecause($credential, Auth::user());
    }

    public function disconnect(string $credentialId, PersonalConnections $connections): void
    {
        $credential = $this->credentials->firstWhere('id', $credentialId);
        abort_unless($credential, 404);

        $connections->disconnect($credential, Auth::user());
        unset($this->connections);

        Flux::toast(text: __('connections.disconnected', ['name' => $credential->description]));
    }

    public function render()
    {
        return $this->view()->title(__('connections.title'));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('connections.title') }}</flux:heading>

    <x-pages::settings.layout :heading="__('connections.heading')" :subheading="__('connections.subheading')">
        <div class="space-y-4">
            @if (session('oauth_status'))
                <flux:callout variant="success" icon="check-circle" :heading="session('oauth_status')" data-test="oauth-status" />
            @endif
            @if (session('oauth_error'))
                <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('oauth.could_not_connect')" :text="session('oauth_error')" data-test="oauth-error" />
            @endif

            @forelse ($this->credentials as $credential)
                @php
                    $exchanges = $credential->credentialType() instanceof OidcExchange;
                    $connection = $this->connections[$credential->id] ?? null;
                    $problem = $exchanges ? $this->signInProblem($credential) : null;
                    $usedBy = $this->workflowsByCredential[$credential->id] ?? [];
                @endphp
                <div class="space-y-2 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" wire:key="connection-{{ $credential->id }}" data-test="connection">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <flux:text class="font-medium text-zinc-800 wrap-anywhere dark:text-white">{{ $credential->description }}</flux:text>
                            <flux:text class="text-xs">{{ $credential->credentialType()->label() }} · {{ $credential->workspace->name }}</flux:text>
                        </div>
                        @if ($exchanges)
                            <flux:badge size="sm" :color="$problem ? 'amber' : 'green'">{{ $problem ? __('connections.needs_sign_in') : __('connections.uses_your_sign_in') }}</flux:badge>
                        @else
                            <flux:badge size="sm" :color="$connection ? 'green' : 'zinc'">{{ $connection ? __('oauth.connected_short') : __('oauth.not_connected_short') }}</flux:badge>
                        @endif
                    </div>

                    @if ($problem)
                        <flux:text class="text-xs">{{ $problem }}</flux:text>
                    @elseif ($connection && filled($connection->config['account'] ?? null))
                        <flux:text class="text-xs" data-test="connection-account">{{ __('connections.connected_as', ['account' => $connection->config['account']]) }}</flux:text>
                    @endif

                    <flux:text class="text-xs" data-test="connection-usage">
                        {{ $usedBy === [] ? __('connections.no_workflows_use_it') : __('connections.workflows_that_can_use_it', ['workflows' => implode(', ', $usedBy)]) }}
                    </flux:text>

                    @unless ($exchanges)
                        <div class="flex gap-2 pt-1">
                            <flux:button size="sm" :variant="$connection ? 'ghost' : 'primary'" icon="link" :href="route('connections.connect', $credential)" data-test="connect-own-account">
                                {{ $connection ? __('oauth.reconnect') : __('oauth.connect') }}
                            </flux:button>
                            @if ($connection)
                                <flux:button size="sm" variant="ghost" data-test="disconnect-own-account"
                                    x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('connections.disconnect_title', ['name' => $credential->description]), 'message' => __('connections.disconnect_message'), 'confirm' => __('settings.api_tokens.disconnect'), 'danger' => true]) }}).then((ok) => ok && $wire.disconnect({{ \Illuminate\Support\Js::from($credential->id) }}))">
                                    {{ __('settings.api_tokens.disconnect') }}
                                </flux:button>
                            @endif
                        </div>
                    @endunless
                </div>
            @empty
                <flux:text>{{ __('connections.none_yet') }}</flux:text>
            @endforelse
        </div>
    </x-pages::settings.layout>
</section>
