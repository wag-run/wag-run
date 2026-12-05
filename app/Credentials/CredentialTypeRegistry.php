<?php

namespace App\Credentials;

use Closure;
use InvalidArgumentException;

class CredentialTypeRegistry
{
    /**
     * @var array<string, CredentialType>
     */
    protected array $types = [];

    /**
     * The package each type came from, for those that came from one.
     *
     * @var array<string, string>
     */
    protected array $packages = [];

    /**
     * Looks up types that come from data rather than a class of their own,
     * such as the ones TypeScript plugins declare.
     *
     * @var (Closure(string): ?CredentialType)|null
     */
    protected ?Closure $resolver = null;

    /**
     * @param  Closure(string): ?CredentialType  $resolver  returns the type for a key, or null when there is none
     */
    public function resolveWith(Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * @param  string|null  $package  the Composer name of the package the type belongs to
     */
    public function register(CredentialType $type, ?string $package = null): void
    {
        $this->types[$type->key()] = $type;

        if ($package === null) {
            unset($this->packages[$type->key()]);
        } else {
            $this->packages[$type->key()] = $package;
        }
    }

    /**
     * The package a credential type came from, or null for one of the app's own.
     */
    public function packageOf(string $key): ?string
    {
        return $this->packages[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->types[$key]) || ($this->resolver !== null && ($this->resolver)($key) !== null);
    }

    public function get(string $key): CredentialType
    {
        return $this->types[$key]
            ?? ($this->resolver !== null ? ($this->resolver)($key) : null)
            ?? throw new InvalidArgumentException("Unknown authentication type [{$key}].");
    }

    /**
     * @return array<string, CredentialType>
     */
    public function all(): array
    {
        return $this->types;
    }
}
