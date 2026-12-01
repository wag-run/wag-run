<?php

namespace App\Credentials;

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
        return isset($this->types[$key]);
    }

    public function get(string $key): CredentialType
    {
        return $this->types[$key] ?? throw new InvalidArgumentException("Unknown authentication type [{$key}].");
    }

    /**
     * @return array<string, CredentialType>
     */
    public function all(): array
    {
        return $this->types;
    }
}
