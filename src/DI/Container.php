<?php

declare(strict_types=1);

namespace Melodic\DI;

use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;

class Container implements ContainerInterface
{
    /** @var array<string, array{concrete: string|callable, singleton: bool, alias?: bool}> */
    private array $bindings = [];
    /** @var array<string, mixed> */
    private array $instances = [];
    /** @var array<string, bool> */
    private array $resolving = [];
    /** @var array<string, bool> Bound ids being built, to catch cycles that run through factories. */
    private array $building = [];
    /** @var array<class-string, ReflectionClass<object>> Reflection cache — resolve() runs per request for every unbound class. */
    private array $reflectors = [];

    public function get(string $id): mixed
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        if (isset($this->bindings[$id])) {
            $binding = $this->bindings[$id];

            // Re-entry through a hand-written alias — bind(Interface, Impl) plus
            // bind(Impl, fn($c) => $c->get(Interface)) — is not a cycle:
            // build() then auto-wires Impl directly.
            $concrete = $binding['concrete'];
            $viaAlias = is_string($concrete) && $concrete !== $id && isset($this->building[$concrete]);

            if (isset($this->building[$id]) && !$viaAlias) {
                throw new CircularDependencyException(
                    'Circular dependency detected: ' . implode(' -> ', [...array_keys($this->building), $id])
                );
            }

            $this->building[$id] = true;

            try {
                $instance = $this->build($concrete, $id);
            } finally {
                unset($this->building[$id]);
            }

            if ($binding['singleton']) {
                $this->instances[$id] = $instance;
            }

            return $instance;
        }

        return $this->resolve($id);
    }

    /**
     * Whether the container can attempt to resolve the id. This answers
     * "resolvable", not "registered": it returns true for any existing class
     * (auto-wiring may still fail later if that class has unresolvable
     * constructor parameters), in addition to explicit bindings/instances.
     */
    public function has(string $id): bool
    {
        return isset($this->bindings[$id]) || isset($this->instances[$id]) || class_exists($id);
    }

    /**
     * Whether the id was explicitly registered (bind/singleton/instance) —
     * unlike has(), which also answers true for any auto-wirable class.
     */
    public function isBound(string $id): bool
    {
        return isset($this->bindings[$id]) || isset($this->instances[$id]);
    }

    public function bind(string $abstract, string|callable $concrete): void
    {
        $this->bindings[$abstract] = [
            'concrete' => $concrete,
            'singleton' => false,
        ];

        unset($this->instances[$abstract]);
    }

    public function singleton(string $abstract, string|callable $concrete): void
    {
        $this->bindings[$abstract] = [
            'concrete' => $concrete,
            'singleton' => true,
        ];

        // Drop any previously cached instance so re-registering a singleton
        // actually takes effect (matches bind()'s behavior).
        unset($this->instances[$abstract]);

        // singleton(Interface, Concrete) also aliases the concrete class to the
        // shared binding — otherwise a direct Concrete type-hint would quietly
        // auto-wire a *second* instance behind the singleton's back. An explicit
        // pre-existing binding for the concrete class is never overridden.
        if (is_string($concrete) && $concrete !== $abstract && !isset($this->bindings[$concrete])) {
            $this->bindings[$concrete] = [
                'concrete' => fn(ContainerInterface $c) => $c->get($abstract),
                'singleton' => false,
                'alias' => true,
            ];

            unset($this->instances[$concrete]);
        }
    }

    public function instance(string $abstract, object $instance): void
    {
        $this->instances[$abstract] = $instance;
    }

    private function build(string|callable $concrete, string $id): mixed
    {
        // class_exists first: a class may share its name with a function.
        if (!is_string($concrete) || (!class_exists($concrete) && is_callable($concrete))) {
            return $concrete($this);
        }

        // bind(Interface, Impl) goes through Impl's own registration when it
        // has one (a factory, a shared instance). The automatic alias that
        // singleton() creates points back here, so it does not count.
        if ($concrete !== $id
            && $this->isBound($concrete)
            && !isset($this->building[$concrete])
            && !($this->bindings[$concrete]['alias'] ?? false)
        ) {
            return $this->get($concrete);
        }

        return $this->resolve($concrete);
    }

    private function resolve(string $class): object
    {
        if (isset($this->resolving[$class])) {
            $chain = array_keys($this->resolving);
            $chain[] = $class;
            throw new CircularDependencyException(
                "Circular dependency detected: " . implode(' -> ', $chain)
            );
        }

        if (!class_exists($class)) {
            throw new NotFoundException(
                "Unable to resolve '{$class}': class does not exist and no binding was registered."
            );
        }

        $this->resolving[$class] = true;

        try {
            $reflector = $this->reflectors[$class] ??= new ReflectionClass($class);

            if (!$reflector->isInstantiable()) {
                throw new ContainerException(
                    "Unable to resolve '{$class}': class is not instantiable."
                );
            }

            $constructor = $reflector->getConstructor();

            if ($constructor === null) {
                return new $class();
            }

            $parameters = $constructor->getParameters();
            $dependencies = array_map(
                fn(ReflectionParameter $param) => $this->resolveParameter($param, $class),
                $parameters
            );

            return $reflector->newInstanceArgs($dependencies);
        } finally {
            unset($this->resolving[$class]);
        }
    }

    private function resolveParameter(ReflectionParameter $param, string $forClass): mixed
    {
        $type = $param->getType();

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $typeName = $type->getName();

            try {
                return $this->get($typeName);
            } catch (CircularDependencyException $e) {
                // A cycle is a structural bug — silently substituting the
                // default value would mask it.
                throw $e;
            } catch (ContainerException $e) {
                // Genuinely unresolvable (unbound/unknown) → the declared
                // default is the intended fallback. Exceptions from user code
                // (factories, constructors) are not ContainerExceptions and
                // propagate instead of silently becoming the default.
                if ($param->isDefaultValueAvailable()) {
                    return $param->getDefaultValue();
                }

                throw $e;
            }
        }

        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }

        throw new ContainerException(
            "Unable to resolve parameter '\${$param->getName()}' "
            . "in class '{$forClass}': no type hint and no default value."
        );
    }
}
