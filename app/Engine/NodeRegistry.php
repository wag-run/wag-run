<?php

namespace App\Engine;

use App\Enums\NodeKind;
use Closure;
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

    /**
     * Types that come from data rather than a class of their own, such as
     * imported API actions and triggers, by the prefix their types start with.
     *
     * @var array<string, Closure(string): ?Node>
     */
    protected array $resolvers = [];

    public function __construct(protected Container $container) {}

    /**
     * Look up types that start with $prefix with $resolver, which returns
     * the node for a type, or null when there is none.
     *
     * @param  Closure(string): ?Node  $resolver
     */
    public function resolveWith(string $prefix, Closure $resolver): void
    {
        $this->resolvers[$prefix] = $resolver;
    }

    protected function resolve(string $type): ?Node
    {
        foreach ($this->resolvers as $prefix => $resolver) {
            if (str_starts_with($type, $prefix)) {
                return $resolver($type);
            }
        }

        return null;
    }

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
        return isset($this->types[$type]) || $this->resolve($type) !== null;
    }

    public function make(string $type): Node
    {
        if (isset($this->types[$type])) {
            return $this->container->make($this->types[$type]);
        }

        return $this->resolve($type) ?? throw new InvalidArgumentException("Unknown node type [{$type}].");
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
