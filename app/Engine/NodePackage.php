<?php

namespace App\Engine;

use App\Credentials\CredentialType;
use App\Credentials\CredentialTypeRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The service provider of a package of nodes. A package extends this and
 * lists what it adds; the app registers each under the package's name, so
 * it knows which package a node or credential type came from.
 *
 * A package that overrides boot() must call parent::boot().
 */
abstract class NodePackage extends ServiceProvider
{
    /**
     * The package's Composer name, such as "acme/wag-nodes". A Composer
     * package that offers several groups of nodes, each enabled on its own,
     * names each one under it, such as "acme/wag-nodes/tickets", and says
     * which Composer package it is part of in composerPackage().
     */
    abstract public function name(): string;

    /**
     * The Composer package this ships in, which decides whether it is
     * approved, its version, and whether it is in development.
     */
    public function composerPackage(): string
    {
        return $this->name();
    }

    /**
     * The name people see, such as "Acme helpdesk".
     */
    public function label(): string
    {
        return $this->name();
    }

    public function description(): string
    {
        return '';
    }

    /**
     * @return list<class-string<Node>>
     */
    public function nodes(): array
    {
        return [];
    }

    /**
     * @return list<CredentialType>
     */
    public function credentialTypes(): array
    {
        return [];
    }

    public function boot(): void
    {
        $nodes = $this->app->make(NodeRegistry::class);
        $credentialTypes = $this->app->make(CredentialTypeRegistry::class);

        $this->app->make(NodePackages::class)->add($this);

        foreach ($this->nodes() as $node) {
            $nodes->register($node, $this->name());
        }

        foreach ($this->credentialTypes() as $type) {
            $credentialTypes->register($type, $this->name());
        }
    }
}
