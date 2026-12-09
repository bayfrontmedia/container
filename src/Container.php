<?php

namespace Bayfront\Container;

use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;

class Container implements ContainerInterface
{

    /** @var array<string, string> Alias => ID */
    protected array $aliases = [];

    /** @var array<string, mixed> ID => value */
    protected array $entries = [];

    /** @var array<string, ReflectionClass<object>|null> Class => reflection (null if not instantiable) */
    private array $reflections = [];

    /** @var array<string, list<array{string, ?string, bool, bool, ReflectionParameter}>> Class => [name, class type, nullable, variadic, parameter] */
    private array $parameters = [];

    /** @var array<string, true> Classes currently being made */
    private array $resolvingClasses = [];

    /**
     * Returns the ID of the entry which get() would return for a given ID or alias,
     * or null if none exists.
     *
     * An alias takes precedence over an entry with the same name.
     * An alias may point to another alias.
     *
     * @param string $id
     * @return string|null
     */
    protected function resolveId(string $id): ?string
    {

        $current = $id;
        $hops = 0;

        while (isset($this->aliases[$current]) && $hops++ < count($this->aliases)) {

            $current = $this->aliases[$current];

            if (isset($this->entries[$current])) {
                return $current;
            }

        }

        return isset($this->entries[$id]) ? $id : null;

    }

    /**
     * Returns a cached reflection of an instantiable class, or null if the class cannot be instantiated.
     *
     * @param string $class
     * @return ReflectionClass<object>|null
     */
    protected function reflect(string $class): ?ReflectionClass
    {

        if (array_key_exists($class, $this->reflections)) {
            return $this->reflections[$class];
        }

        if (!class_exists($class)) {
            return null; // Not cached, as the class may be defined later
        }

        $reflection = new ReflectionClass($class);

        return $this->reflections[$class] = $reflection->isInstantiable() ? $reflection : null;

    }

    /**
     * Returns cached constructor parameter details for a class.
     *
     * @param ReflectionClass<object> $reflection
     * @return list<array{string, ?string, bool, bool, ReflectionParameter}>
     */
    protected function getParameters(ReflectionClass $reflection): array
    {

        if (isset($this->parameters[$reflection->name])) {
            return $this->parameters[$reflection->name];
        }

        $parameters = [];

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {

            $type = $parameter->getType();

            $parameters[] = [
                $parameter->getName(),
                $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null,
                $type !== null && $type->allowsNull(),
                $parameter->isVariadic(),
                $parameter
            ];

        }

        return $this->parameters[$reflection->name] = $parameters;

    }

    /**
     * Resolve constructor arguments.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<mixed> $params
     * @return array<string, mixed>
     * @throws ContainerException
     * @throws NotFoundException
     */
    protected function resolveArguments(ReflectionClass $reflection, array $params): array
    {

        $args = [];

        foreach ($this->getParameters($reflection) as [$name, $typeName, $nullable, $variadic, $parameter]) {

            // If a value was given for this parameter

            if (isset($params[$name])) {
                $args[$name] = $params[$name];
                continue;
            }

            // A value was not given. Attempt to resolve it

            if ($typeName !== null) {

                // Entry (or alias) exists in the container

                $id = $this->resolveId($typeName);

                if ($id !== null) {
                    $args[$name] = $this->getEntry($id);
                    continue;
                }

                // Class is not in the container. Attempt to make it

                if ($this->reflect($typeName) !== null) {
                    $args[$name] = $this->make($typeName, $params);
                    continue;
                }

            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[$name] = $parameter->getDefaultValue();
                continue;
            }

            if ($variadic) {
                break; // Nothing to pass
            }

            if ($nullable) {
                $args[$name] = null;
                continue;
            }

            // A value was not given, it cannot be resolved, and a default value is not available

            throw new ContainerException('Unable to resolve parameter ($' . $name . ') for class: ' . $reflection->getName());

        }

        return $args;

    }

    /**
     * Set an entry into the container.
     * Anonymous functions (closures) are called on the first get().
     *
     * @param string $id
     * @param mixed $value
     * @param bool $overwrite (If false, a ContainerException is thrown if an entry with the same ID already exists)
     * @return void
     * @throws ContainerException
     */
    public function set(string $id, $value, bool $overwrite = false): void
    {

        if ($overwrite === false && $this->has($id)) {
            throw new ContainerException('Unable to set entry: ID (' . $id . ') already exists');
        }

        $this->entries[$id] = $value;

    }

    /**
     * Returns an array of all ID's existing in the container.
     *
     * @return list<string>
     */
    public function getIds(): array
    {
        return array_keys($this->entries);
    }

    /**
     * Returns an array of all ID's existing in the container.
     *
     * @return list<string>
     * @deprecated Use getIds() instead.
     */
    public function getEntries(): array
    {
        return $this->getIds();
    }

    /**
     * Returns an entry by ID.
     * ID must already be confirmed to exist.
     *
     * @param string $id
     * @return mixed
     */
    protected function getEntry(string $id): mixed
    {

        $entry = $this->entries[$id];

        if (!$entry instanceof Closure) { // Already resolved
            return $entry;
        }

        return $this->entries[$id] = $entry($this); // Resolve and save

    }

    /**
     * Get an entry from the container by its ID or alias.
     *
     * @param string $id
     * @return mixed
     * @throws NotFoundException
     */
    public function get(string $id): mixed
    {

        $resolvedId = $this->resolveId($id);

        if ($resolvedId === null) {
            throw new NotFoundException($id);
        }

        return $this->getEntry($resolvedId);

    }

    /**
     * Makes and returns a new class instance, automatically injecting dependencies which exist in the container.
     *
     * Each constructor parameter is resolved using the first available of:
     * a value in $params, a container entry (or alias) matching its class type,
     * a new instance of its class (made recursively), its default value, or null if its type is nullable.
     *
     * @param string $class
     * @param array<mixed> $params (Additional parameters to pass to the class constructor)
     * @return mixed
     * @throws ContainerException
     * @throws NotFoundException
     */
    public function make(string $class, array $params = []): mixed
    {

        if (isset($this->resolvingClasses[$class])) {
            throw new ContainerException('Unable to make class: circular dependency detected (' . implode(' -> ', [...array_keys($this->resolvingClasses), $class]) . ')');
        }

        $reflection = $this->reflect($class);

        if ($reflection === null) {

            if (!class_exists($class)) {
                throw new ContainerException('Unable to make class: class (' . $class . ') does not exist');
            }

            throw new ContainerException('Unable to make class: class (' . $class . ') is not instantiable');

        }

        $this->resolvingClasses[$class] = true;

        try {
            $args = $this->resolveArguments($reflection, $params);
        } finally {
            unset($this->resolvingClasses[$class]);
        }

        try {
            return $reflection->newInstanceArgs($args);
        } catch (ReflectionException $e) {
            throw new ContainerException('Unable to make class: ' . $class, 0, $e);
        }

    }

    /**
     * Does entry or alias exist in the container?
     * (ie: Can an entry be resolved using get() with this ID?)
     *
     * @param string $id (ID or alias)
     * @return bool
     */
    public function has(string $id): bool
    {
        return isset($this->aliases[$id]) || isset($this->entries[$id]);
    }

    /**
     * Remove entry from container, if existing.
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
     * @param bool $overwrite (If false, a ContainerException is thrown if an alias with the same name already exists)
     * @return void
     * @throws ContainerException
     */
    public function setAlias(string $alias, string $id, bool $overwrite = false): void
    {

        if ($overwrite === false && $this->hasAlias($alias)) {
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
