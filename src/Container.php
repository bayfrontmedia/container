<?php

declare(strict_types=1);

namespace Bayfront\Container;

use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;

use function array_key_exists;
use function count;

class Container implements ContainerInterface
{

    /** @var array<string, string> Alias => ID */
    protected array $aliases = [];

    /** @var array<string, mixed> ID => value */
    protected array $entries = [];

    /** @var array<string, ReflectionClass<object>> */
    private array $reflections = [];

    /** @var array<string, list<array{string, ?string, bool, bool, ReflectionParameter}>> Class => [name, class type, nullable, variadic, parameter] */
    private array $parameters = [];

    /** @var array<string, true> Entry IDs whose closures are currently being resolved */
    private array $resolvingEntries = [];

    /** @var array<string, true> Classes currently being made */
    private array $resolvingClasses = [];

    /**
     * Follow aliases until an existing entry ID is found.
     * Returns null if the ID cannot be resolved (missing target or alias loop).
     *
     * @param string $id
     * @return string|null
     */
    protected function resolveId(string $id): ?string
    {

        $hops = 0;

        while (!isset($this->entries[$id]) && !array_key_exists($id, $this->entries)) {

            if (!isset($this->aliases[$id]) || ++$hops > count($this->aliases)) {
                return null;
            }

            $id = $this->aliases[$id];

        }

        return $id;

    }

    /**
     * Returns an entry by its resolved ID, calling and saving the result of a closure on first use.
     *
     * @param string $id
     * @return mixed
     * @throws ContainerException
     */
    protected function getEntry(string $id): mixed
    {

        $entry = $this->entries[$id];

        if (!$entry instanceof Closure) {
            return $entry;
        }

        if (isset($this->resolvingEntries[$id])) {
            throw new ContainerException('Circular reference detected while resolving entry: ' . $id);
        }

        $this->resolvingEntries[$id] = true;

        try {
            return $this->entries[$id] = $entry($this);
        } finally {
            unset($this->resolvingEntries[$id]);
        }

    }

    /**
     * Returns a cached reflection of an instantiable class, or null if the class cannot be instantiated.
     *
     * @param string $class
     * @return ReflectionClass<object>|null
     */
    protected function reflect(string $class): ?ReflectionClass
    {

        if (isset($this->reflections[$class])) {
            return $this->reflections[$class];
        }

        if (!class_exists($class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        return $reflection->isInstantiable() ? $this->reflections[$class] = $reflection : null;

    }

    /**
     * Returns cached constructor parameter details for a class.
     *
     * @param ReflectionClass<object> $reflection
     * @return list<array{string, ?string, bool, bool, ReflectionParameter}>
     */
    protected function getParameters(ReflectionClass $reflection): array
    {

        return $this->parameters[$reflection->name] ??= array_map(static function (ReflectionParameter $parameter): array {

            $type = $parameter->getType();

            return [
                $parameter->getName(),
                $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null,
                $type !== null && $type->allowsNull(),
                $parameter->isVariadic(),
                $parameter
            ];
        }, $reflection->getConstructor()?->getParameters() ?? []);

    }

    /**
     * Resolve constructor arguments.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws ContainerException
     */
    protected function resolveArguments(ReflectionClass $reflection, array $params): array
    {

        $args = [];

        foreach ($this->getParameters($reflection) as [$name, $typeName, $nullable, $variadic, $parameter]) {

            if (array_key_exists($name, $params)) {
                $args[$name] = $params[$name];
                continue;
            }

            if ($variadic) {
                break; // Nothing to inject
            }

            if ($typeName !== null) {

                if (isset($this->entries[$typeName]) && !$this->entries[$typeName] instanceof Closure) {
                    $args[$name] = $this->entries[$typeName];
                    continue;
                }

                $id = $this->resolveId($typeName);

                if ($id !== null) {
                    $args[$name] = $this->getEntry($id);
                    continue;
                }

                $dependency = $this->reflect($typeName);

                if ($dependency !== null) {
                    $args[$name] = $this->make($dependency->getName());
                    continue;
                }

            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[$name] = $parameter->getDefaultValue();
                continue;
            }

            if ($nullable) {
                $args[$name] = null;
                continue;
            }

            throw new ContainerException('Unable to resolve parameter ($' . $name . ') for class: ' . $reflection->getName());

        }

        return $args;

    }

    /**
     * Set an entry into the container.
     * Closures are called on the first get(), and the result is saved.
     * To store a closure itself, wrap it in another closure.
     *
     * @param string $id
     * @param mixed $value
     * @param bool $overwrite If false, a ContainerException is thrown if an entry with the same ID already exists
     * @return void
     * @throws ContainerException
     */
    public function set(string $id, mixed $value, bool $overwrite = false): void
    {

        if ($overwrite === false && array_key_exists($id, $this->entries)) {
            throw new ContainerException('Unable to set entry: ID (' . $id . ') already exists');
        }

        $this->entries[$id] = $value;

    }

    /**
     * Returns an array of all entry IDs existing in the container.
     *
     * @return list<string>
     */
    public function getIds(): array
    {
        return array_keys($this->entries);
    }

    /**
     * Get an entry from the container by its ID or alias.
     *
     * @param string $id
     * @return mixed
     * @throws NotFoundException
     * @throws ContainerException
     */
    public function get(string $id): mixed
    {

        if (isset($this->entries[$id]) && !$this->entries[$id] instanceof Closure) {
            return $this->entries[$id];
        }

        $resolvedId = $this->resolveId($id);

        if ($resolvedId === null) {
            throw new NotFoundException($id);
        }

        return $this->getEntry($resolvedId);

    }

    /**
     * Makes and returns a new class instance, automatically injecting dependencies.
     * A new instance is returned on every call.
     *
     * Each constructor parameter is resolved using the first available of:
     * a value in $params, a container entry (or alias) matching its class type,
     * a new instance of its class (made recursively, without $params),
     * its default value, or null if its type is nullable.
     *
     * Exceptions thrown by constructors or container closures are not caught.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $params Constructor arguments, keyed by parameter name
     * @return T
     * @throws ContainerException If the class does not exist or is not instantiable,
     *     a parameter cannot be resolved, or a circular dependency is detected
     */
    public function make(string $class, array $params = []): object
    {

        if (isset($this->resolvingClasses[$class])) {
            throw new ContainerException('Circular dependency detected: ' . implode(' -> ', [...array_keys($this->resolvingClasses), $class]));
        }

        /** @var ReflectionClass<T>|null $reflection */
        $reflection = $this->reflect($class);

        if ($reflection === null) {
            throw new ContainerException('Unable to make class: class (' . $class . ') does not exist or is not instantiable');
        }

        if ($this->getParameters($reflection) === []) {

            try {
                return $reflection->newInstance();
            } catch (ReflectionException $e) {
                throw new ContainerException('Unable to make class: ' . $class . ' - ' . $e->getMessage(), 0, $e);
            }

        }

        $this->resolvingClasses[$class] = true;

        try {
            return $reflection->newInstanceArgs($this->resolveArguments($reflection, $params));
        } catch (ReflectionException $e) {
            throw new ContainerException('Unable to make class: ' . $class . ' - ' . $e->getMessage(), 0, $e);
        } finally {
            unset($this->resolvingClasses[$class]);
        }

    }

    /**
     * Can an entry be resolved using get() with this ID or alias?
     *
     * @param string $id ID or alias
     * @return bool
     */
    public function has(string $id): bool
    {
        return isset($this->entries[$id]) || $this->resolveId($id) !== null;
    }

    /**
     * Remove entry from container, if existing.
     * Aliases pointing to it are kept, but will not resolve until the entry is set again.
     *
     * @param string $id
     * @return void
     */
    public function remove(string $id): void
    {
        unset($this->entries[$id]);
    }

    /**
     * Set an alias for a given ID (or another alias).
     *
     * @param string $alias
     * @param string $id
     * @param bool $overwrite If false, a ContainerException is thrown if an alias with the same name already exists
     * @return void
     * @throws ContainerException
     */
    public function setAlias(string $alias, string $id, bool $overwrite = false): void
    {

        if ($overwrite === false && isset($this->aliases[$alias])) {
            throw new ContainerException('Unable to set alias: Alias (' . $alias . ') already exists');
        }

        $this->aliases[$alias] = $id;

    }

    /**
     * Returns an array of all existing aliases.
     *
     * @return array<string, string> (Alias => ID)
     */
    public function getAliases(): array
    {
        return $this->aliases;
    }

    /**
     * Does alias exist?
     *
     * @param string $alias
     * @return bool
     */
    public function hasAlias(string $alias): bool
    {
        return isset($this->aliases[$alias]);
    }

    /**
     * Remove alias.
     *
     * @param string $alias
     * @return void
     */
    public function removeAlias(string $alias): void
    {
        unset($this->aliases[$alias]);
    }

}
