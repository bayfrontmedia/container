<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\Container;

use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

class Container implements ContainerInterface
{

    /** @var array<string, string> Alias => ID */
    protected array $aliases = [];

    /** @var array<string, mixed> ID => value */
    protected array $entries = [];

    /**
     * Constructor parameter details of instantiable classes, shared by all containers,
     * or false if the class is not instantiable.
     *
     * @var array<string, list<array{string, ?string, ReflectionParameter}>|false>
     *     Class => [name, class type, parameter]
     */
    private static array $classes = [];

    /** @var array<string, ReflectionMethod|null> Instantiable class => constructor */
    private static array $constructors = [];

    /** @var array<string, true> Classes currently being made */
    private array $resolvingClasses = [];

    /**
     * Returns the ID of the entry which get() would return for a given alias,
     * or null if none exists.
     *
     * An alias takes precedence over an entry with the same name.
     * An alias may point to another alias.
     *
     * @param string $id
     * @return string|null
     */
    private function resolveAlias(string $id): ?string
    {

        $current = $id;
        $hops = count($this->aliases);

        while (isset($this->aliases[$current]) && $hops-- > 0) {

            $current = $this->aliases[$current];

            if (isset($this->entries[$current])) {
                return $current;
            }

        }

        return isset($this->entries[$id]) ? $id : null;

    }

    /**
     * Returns the details of constructor parameters.
     *
     * @param ReflectionParameter[] $parameters
     * @return list<array{string, ?string, ReflectionParameter}>
     */
    private static function describeParameters(array $parameters): array
    {

        $details = [];

        foreach ($parameters as $parameter) {

            $type = $parameter->getType();

            $details[] = [
                $parameter->name,
                $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null,
                $parameter
            ];

        }

        return $details;

    }

    /**
     * Returns the constructor parameter details of an instantiable class,
     * or null if the class does not exist or is not instantiable.
     *
     * @param string $class
     * @return list<array{string, ?string, ReflectionParameter}>|null
     */
    private static function describeClass(string $class): ?array
    {

        if (isset(self::$classes[$class])) {
            return self::$classes[$class] === false ? null : self::$classes[$class];
        }

        if (!class_exists($class)) {
            return null; // Not cached, as the class may be defined later
        }

        $reflection = new ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            self::$classes[$class] = false;
            return null;
        }

        $constructor = $reflection->getConstructor();
        self::$constructors[$class] = $constructor;

        return self::$classes[$class] = self::describeParameters($constructor?->getParameters() ?? []);

    }

    /**
     * Resolve arguments for the given constructor parameter details.
     *
     * @param string $class
     * @param list<array{string, ?string, ReflectionParameter}> $parameters
     * @param array<mixed> $params
     * @return array<string, mixed>
     * @throws ContainerException
     * @throws NotFoundException
     */
    private function resolveArguments(string $class, array $parameters, array $params): array
    {

        $args = [];

        foreach ($parameters as [$name, $typeName, $parameter]) {

            // If a value was given for this parameter

            if (isset($params[$name])) {
                $args[$name] = $params[$name];
                continue;
            }

            // A value was not given. Attempt to resolve it

            if ($typeName !== null) {

                // Entry (or alias) exists in the container

                if (static::class !== self::class) {

                    // Subclasses may override has() and get()

                    if ($this->has($typeName) && (!isset($this->aliases[$typeName]) || $this->resolveAlias($typeName) !== null)) {
                        $args[$name] = $this->get($typeName);
                        continue;
                    }

                } else if (!isset($this->aliases[$typeName])) {

                    if (isset($this->entries[$typeName])) {
                        $entry = $this->entries[$typeName];
                        $args[$name] = $entry instanceof Closure ? $this->getEntry($typeName) : $entry;
                        continue;
                    }

                } else if (null !== $id = $this->resolveAlias($typeName)) {
                    $args[$name] = $this->getEntry($id);
                    continue;
                }

                // Class is not in the container. Attempt to make it

                if (self::describeClass($typeName) !== null) {
                    $args[$name] = $this->make($typeName, $params);
                    continue;
                }

            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[$name] = $parameter->getDefaultValue();
                continue;
            }

            if ($parameter->isVariadic()) {
                break; // Nothing to pass
            }

            if ($parameter->allowsNull() && $parameter->hasType()) {
                $args[$name] = null;
                continue;
            }

            // A value was not given, it cannot be resolved, and a default value is not available

            throw new ContainerException('Unable to resolve parameter ($' . $name . ') for class: ' . $class);

        }

        return $args;

    }

    /**
     * Resolve dependencies.
     *
     * @param ReflectionMethod $constructor
     * @param array<mixed> $params
     * @return array<string, mixed>
     * @throws ContainerException
     * @throws NotFoundException
     */
    protected function resolveDependencies(ReflectionMethod $constructor, array $params = []): array
    {
        return $this->resolveArguments($constructor->getDeclaringClass()->getName(), self::describeParameters($constructor->getParameters()), $params);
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
    public function set(string $id, mixed $value, bool $overwrite = false): void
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

        if (!isset($this->aliases[$id])) {

            if (!isset($this->entries[$id])) {
                throw new NotFoundException($id);
            }

            $entry = $this->entries[$id];

            return $entry instanceof Closure || static::class !== self::class ? $this->getEntry($id) : $entry;

        }

        // Alias

        $target = $this->aliases[$id];

        if (!isset($this->entries[$target])) {

            $target = $this->resolveAlias($id);

            if ($target === null) {
                throw new NotFoundException($id);
            }

        }

        $entry = $this->entries[$target];

        return $entry instanceof Closure || static::class !== self::class ? $this->getEntry($target) : $entry;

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
     * @noinspection PhpRedundantCatchClauseInspection
     */
    public function make(string $class, array $params = []): mixed
    {

        $parameters = self::$classes[$class] ?? self::describeClass($class);

        if ($parameters && static::class !== self::class && isset(self::$constructors[$class])) {
            return $this->makeWithConstructor($class, self::$constructors[$class], $params);
        }

        if (!$parameters) {

            if ($parameters === []) { // No constructor parameters

                if (static::class !== self::class && isset(self::$constructors[$class])) {
                    return $this->makeWithConstructor($class, self::$constructors[$class], $params);
                }

                /*
                 * A ReflectionException thrown by the constructor is wrapped in a ContainerException,
                 * as it was when instantiating via ReflectionClass::newInstanceArgs().
                 */

                try {
                    return new $class();
                } catch (ReflectionException $e) {
                    throw new ContainerException('Unable to make class: ' . $class, 0, $e);
                }

            }

            if (!class_exists($class)) {
                throw new ContainerException('Unable to make class: class (' . $class . ') does not exist');
            }

            throw new ContainerException('Unable to make class: class (' . $class . ') is not instantiable');

        }

        if (isset($this->resolvingClasses[$class])) {
            throw new ContainerException('Unable to make class: circular dependency detected (' . implode(' -> ', [...array_keys($this->resolvingClasses), $class]) . ')');
        }

        $this->resolvingClasses[$class] = true;

        try {
            $args = $this->resolveArguments($class, $parameters, $params);
        } finally {
            unset($this->resolvingClasses[$class]);
        }

        // A ReflectionException thrown by the constructor is wrapped in a ContainerException (see above)

        try {
            return new $class(...$args);
        } catch (ReflectionException $e) {
            throw new ContainerException('Unable to make class: ' . $class, 0, $e);
        }

    }

    /**
     * Makes a class instance using resolveDependencies(), which subclasses may override.
     *
     * @param string $class
     * @param ReflectionMethod $constructor
     * @param array<mixed> $params
     * @return object
     * @throws ContainerException
     * @throws NotFoundException
     * @noinspection PhpRedundantCatchClauseInspection
     */
    private function makeWithConstructor(string $class, ReflectionMethod $constructor, array $params): object
    {

        if (isset($this->resolvingClasses[$class])) {
            throw new ContainerException('Unable to make class: circular dependency detected (' . implode(' -> ', [...array_keys($this->resolvingClasses), $class]) . ')');
        }

        $this->resolvingClasses[$class] = true;

        try {
            $args = $this->resolveDependencies($constructor, $params);
        } finally {
            unset($this->resolvingClasses[$class]);
        }

        // A ReflectionException thrown by the constructor is wrapped in a ContainerException (see make())

        try {
            return new $class(...$args);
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
