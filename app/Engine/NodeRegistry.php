<?php

namespace App\Engine;

use App\Enums\NodeKind;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * The node types this install offers. Built-in nodes and custom integrations
 * register the same way, from a service provider:
 *
 *     $this->app->make(NodeRegistry::class)->register(MyNode::class);
 *
 * A package of nodes extends {@see NodePackage}, which registers its nodes
 * under the package's name.
 */
class NodeRegistry
{
    /**
     * @var array<string, class-string<Node>>
     */
    protected array $types = [];

    /**
     * The package each node type came from, for those that came from one.
     *
     * @var array<string, string>
     */
    protected array $packages = [];

    public function __construct(protected Container $container) {}

    /**
     * @param  class-string<Node>  $class
     * @param  string|null  $package  the Composer name of the package the node belongs to
     */
    public function register(string $class, ?string $package = null): void
    {
        if (! is_subclass_of($class, Node::class)) {
            throw new InvalidArgumentException("[{$class}] must extend ".Node::class.'.');
        }

        $this->types[$class::type()] = $class;

        if ($package === null) {
            unset($this->packages[$class::type()]);
        } else {
            $this->packages[$class::type()] = $package;
        }
    }

    /**
     * The package a node type came from, or null for a node of the app's own.
     */
    public function packageOf(string $type): ?string
    {
        return $this->packages[$type] ?? null;
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    public function make(string $type): Node
    {
        $class = $this->types[$type] ?? throw new InvalidArgumentException("Unknown node type [{$type}].");

        return $this->container->make($class);
    }

    /**
     * @return array<string, Node>
     */
    public function all(): array
    {
        return array_map(fn (string $class) => $this->container->make($class), $this->types);
    }

    /**
     * @return array<string, Node>
     */
    public function ofKind(NodeKind $kind): array
    {
        return array_filter($this->all(), fn (Node $node) => $node->kind() === $kind);
    }
}
