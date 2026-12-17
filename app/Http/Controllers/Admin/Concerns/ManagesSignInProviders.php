<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use App\Support\Audit;
use App\Support\OidcClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * What the Sign-in options page and a sign-in provider's own page share:
 * the provider form, and the checks that keep everyone in the organization
 * with a way to sign in.
 */
trait ManagesSignInProviders
{
    protected function peopleWithTwoFactor(): int
    {
        return Organization::current()->users()->whereNotNull('two_factor_confirmed_at')->count();
    }

    /**
     * Whether password sign-in may be turned off. It needs an enabled
     * provider that the admin has signed in with themselves, so they know it
     * works, and must leave nobody in the organization without a way in.
     *
     * @throws ValidationException with the reason under passwordSignIn
     */
    protected function ensureMayTurnPasswordsOff(Organization $organization): void
    {
        $enabledProviders = $organization->oidcProviders()->where('enabled', true);

        if (! $enabledProviders->exists()) {
            throw ValidationException::withMessages(['passwordSignIn' => __('admin.sign_in_providers.add_and_enable_a_sign')]);
        }

        if (! OidcIdentity::query()->where('user_id', auth()->id())->whereIn('oidc_provider_id', $enabledProviders->select('id'))->exists()) {
            throw ValidationException::withMessages(['passwordSignIn' => __('admin.sign_in_providers.sign_in_with_a_provider_yourself')]);
        }

        $stranded = $this->peopleWithoutAWayIn(passwordSignIn: false);

        if ($stranded->isNotEmpty()) {
            throw ValidationException::withMessages(['passwordSignIn' => $this->strandedMessage($stranded)]);
        }
    }

    /**
     * The organization's active people who would have no way to sign in with
     * these settings: those whose email none of its enabled providers, except
     * the one left out, accepts, and who can't use a password. A managed
     * account never can, and nobody can while password sign-in is off.
     *
     * @return Collection<int, User>
     */
    protected function peopleWithoutAWayIn(?OidcProvider $leavingOut = null, ?bool $passwordSignIn = null): Collection
    {
        $organization = Organization::current();
        $passwordSignIn ??= $organization->password_sign_in;

        $providers = $organization->oidcProviders()
            ->where('enabled', true)
            ->when($leavingOut, fn ($query) => $query->whereKeyNot($leavingOut->id))
            ->with('domains')
            ->get();

        return $organization->users()->wherePivotNull('deactivated_at')->orderBy('name')->get()
            ->filter(fn (User $user) => (! $passwordSignIn || $user->isManaged())
                && ! $providers->contains(fn (OidcProvider $provider) => $provider->acceptsEmail($user->email)))
            ->values()
            ->toBase();
    }

    /**
     * Why a change is refused: who it would leave with no way in, by name.
     *
     * @param  Collection<int, User>  $people
     */
    protected function strandedMessage(Collection $people): string
    {
        $names = $people->take(3)->pluck('name');

        if ($people->count() > 3) {
            $names->push(trans_choice('admin.sign_in_providers.count_others', $people->count() - 3, ['count' => $people->count() - 3]));
        }

        $names = $names->join(', ', $names->count() > 2 ? __('common.and_ending_a_list') : __('common.and'));

        return trans_choice('admin.sign_in_providers.this_would_leave_people_with', $people->count(), ['count' => $people->count(), 'names' => $names]);
    }

    protected function canCreateAccounts(?OidcProvider $provider): bool
    {
        return $provider !== null && $provider->domains()->verified()->exists();
    }

    /**
     * Why "Create accounts for new people" can't be turned on yet.
     */
    protected function createAccountsHint(?OidcProvider $provider): string
    {
        return match (true) {
            $provider === null => __('admin.sign_in_providers.save_the_provider_then_add'),
            config('app.self_hosted') => __('admin.sign_in_providers.add_an_email_domain_from'),
            default => __('admin.sign_in_providers.add_and_verify_an_email'),
        };
    }

    /**
     * Validate the provider form and save it: a new provider when $provider
     * is null, with the ID its redirect URI was shown with.
     *
     * @return array{OidcProvider, bool} the provider, and whether it was created
     *
     * @throws ValidationException
     */
    protected function saveProvider(Request $request, ?OidcProvider $provider): array
    {
        $organization = Organization::current();
        $editing = $provider !== null;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'issuer' => ['required', 'url:http,https', 'max:255', function (string $attribute, mixed $value, Closure $fail) {
                try {
                    OidcClient::assertSecureIssuer(rtrim((string) $value, '/'));
                } catch (RuntimeException $exception) {
                    $fail($exception->getMessage());
                }
            }],
            'clientId' => ['required', 'string', 'max:255'],
            'clientSecret' => [$editing ? 'nullable' : 'required', 'string', 'max:2000'],
            'scopes' => ['required', 'string', 'max:255'],
            'newProviderId' => ['nullable', 'uuid'],
        ]);

        $enabled = $request->boolean('enabled', $provider->enabled ?? true);
        $allowRegistration = $request->boolean('allowRegistration');

        if ($organization->oidcProviders()->where('name', $validated['name'])->when($editing, fn ($query) => $query->whereKeyNot($provider->id))->exists()) {
            throw ValidationException::withMessages(['name' => __('admin.sign_in_providers.another_provider_already_uses_this')]);
        }

        $alreadyCreatesAccounts = $editing && $provider->allow_registration;

        if ($allowRegistration && ! $alreadyCreatesAccounts && ! $this->canCreateAccounts($provider)) {
            throw ValidationException::withMessages(['allowRegistration' => $this->createAccountsHint($provider)]);
        }

        $turningOff = $editing && ! $enabled && $provider->enabled;
        $stranded = $turningOff ? $this->peopleWithoutAWayIn(leavingOut: $provider) : collect();

        if ($stranded->isNotEmpty()) {
            throw ValidationException::withMessages(['enabled' => $this->strandedMessage($stranded)]);
        }

        if (! $editing) {
            $newId = $validated['newProviderId'] ?? null;
            $provider = $organization->oidcProviders()->make()->forceFill([
                'id' => $newId && ! OidcProvider::query()->whereKey($newId)->exists() ? $newId : (new OidcProvider)->newUniqueId(),
            ]);
        }

        $provider->fill([
            'name' => $validated['name'],
            'issuer' => rtrim($validated['issuer'], '/'),
            'client_id' => $validated['clientId'],
            'scopes' => $validated['scopes'],
            'enabled' => $enabled,
            'allow_registration' => $allowRegistration,
            'trust_email' => $request->boolean('trustEmail'),
        ]);

        if (($validated['clientSecret'] ?? '') !== '') {
            $provider->client_secret = $validated['clientSecret'];
        }

        $creating = ! $provider->exists;
        $changed = array_values(array_diff(array_keys($provider->getDirty()), ['client_secret']));
        $secretChanged = $provider->isDirty('client_secret');

        // People's IDs are only unique within one issuer, so links made
        // through the old one could match someone else at the new one. Each
        // person links again by email on their next sign-in.
        $linksCleared = DB::transaction(function () use ($provider, $creating) {
            $issuerChanged = ! $creating && $provider->isDirty('issuer');
            $provider->save();

            return $issuerChanged ? $provider->identities()->delete() : 0;
        });

        Audit::record($creating ? 'oidc_provider.created' : 'oidc_provider.updated', $provider, metadata: $creating ? [] : array_filter([
            'changed' => $changed,
            'client_secret' => $secretChanged ? 'replaced' : null,
            'links_cleared' => $linksCleared ?: null,
        ]));

        return [$provider, $creating];
    }

    protected function findProvider(string $id): OidcProvider
    {
        return Organization::current()->oidcProviders()->findOrFail($id);
    }
}
