<?php

namespace Bayfront\Container\Tests;

use Bayfront\Container\Container;
use Bayfront\Container\ContainerException;
use Bayfront\Container\NotFoundException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use stdClass;

class ContainerTest extends TestCase
{

    protected Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    // set / get / has / remove

    public function testSetAndGet(): void
    {
        $this->container->set('a', 'value');
        $this->assertTrue($this->container->has('a'));
        $this->assertSame('value', $this->container->get('a'));
        $this->assertSame(['a'], $this->container->getIds());
    }

    public function testGetEntriesIsDeprecatedAliasOfGetIds(): void
    {
        $this->container->set('a', 1);
        $this->container->set('b', 2);
        $this->assertSame(['a', 'b'], $this->container->getEntries());
    }

    public function testSetThrowsOnDuplicateUnlessOverwrite(): void
    {
        $this->container->set('a', 1);
        $this->container->set('a', 2, true);
        $this->assertSame(2, $this->container->get('a'));

        $this->expectException(ContainerException::class);
        $this->container->set('a', 3);
    }

    public function testSetThrowsWhenAliasExists(): void
    {
        $this->container->setAlias('a', 'id');
        $this->expectException(ContainerException::class);
        $this->container->set('a', 1);
    }

    public function testNullEntriesDoNotExist(): void
    {
        $this->container->set('n', null);
        $this->assertFalse($this->container->has('n'));
        $this->container->set('n', 'other');
        $this->assertSame('other', $this->container->get('n'));
    }

    public function testGetMissingThrowsNotFound(): void
    {
        $this->assertFalse($this->container->has('missing'));
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Resource not found in container: missing');
        $this->container->get('missing');
    }

    public function testClosureIsResolvedOnceWithContainer(): void
    {
        $calls = 0;
        $this->container->set('svc', function (Container $c) use (&$calls) {
            $calls++;
            $this->assertSame($this->container, $c);
            return new stdClass();
        });

        $this->assertSame($this->container->get('svc'), $this->container->get('svc'));
        $this->assertSame(1, $calls);
    }

    public function testClosureCanBeStoredByWrapping(): void
    {
        $fn = fn() => 'inner';
        $this->container->set('fn', fn() => $fn);
        $this->assertSame($fn, $this->container->get('fn'));
    }

    public function testRemove(): void
    {
        $this->container->set('a', 1);
        $this->container->remove('a');
        $this->assertFalse($this->container->has('a'));
    }

    // Aliases

    public function testAliasResolves(): void
    {
        $this->container->set('id', 'value');
        $this->container->setAlias('alias', 'id');
        $this->assertTrue($this->container->hasAlias('alias'));
        $this->assertSame(['alias' => 'id'], $this->container->getAliases());
        $this->assertSame('value', $this->container->get('alias'));
    }

    public function testAliasChainResolves(): void
    {
        $this->container->set('id', 'value');
        $this->container->setAlias('b', 'id');
        $this->container->setAlias('a', 'b');
        $this->assertSame('value', $this->container->get('a'));
    }

    public function testAliasTakesPrecedenceOverEntry(): void
    {
        $this->container->set('target', 'aliased');
        $this->container->set('name', 'entry');
        $this->container->setAlias('name', 'target');
        $this->assertSame('aliased', $this->container->get('name'));
    }

    public function testEntryIsUsedWhenAliasTargetIsMissing(): void
    {
        $this->container->set('name', 'entry');
        $this->container->setAlias('name', 'missing');
        $this->assertSame('entry', $this->container->get('name'));
    }

    public function testDanglingAliasIsNotFound(): void
    {
        $this->container->setAlias('alias', 'missing');
        $this->assertTrue($this->container->has('alias'));
        $this->expectException(NotFoundException::class);
        $this->container->get('alias');
    }

    public function testAliasLoopIsNotFound(): void
    {
        $this->container->setAlias('a', 'b');
        $this->container->setAlias('b', 'a');
        $this->expectException(NotFoundException::class);
        $this->container->get('a');
    }

    public function testSetAliasThrowsOnDuplicateUnlessOverwrite(): void
    {
        $this->container->setAlias('alias', 'a');
        $this->container->setAlias('alias', 'b', true);
        $this->assertSame('b', $this->container->getAliases()['alias']);

        $this->expectException(ContainerException::class);
        $this->container->setAlias('alias', 'c');
    }

    public function testRemoveAlias(): void
    {
        $this->container->setAlias('alias', 'id');
        $this->container->removeAlias('alias');
        $this->assertFalse($this->container->hasAlias('alias'));
    }

    // make

    public function testMakeWithoutConstructor(): void
    {
        $this->assertInstanceOf(NoConstructor::class, $this->container->make(NoConstructor::class));
    }

    public function testMakeReturnsNewInstances(): void
    {
        $this->assertNotSame($this->container->make(NoConstructor::class), $this->container->make(NoConstructor::class));
    }

    public function testMakeInjectsContainerEntriesAndParams(): void
    {
        $dep = new NoConstructor();
        $this->container->set(NoConstructor::class, $dep);

        $obj = $this->container->make(WithDependency::class, ['name' => 'x']);

        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertSame($dep, $obj->dep);
        $this->assertSame('x', $obj->name);
    }

    public function testMakeResolvesClosureEntries(): void
    {
        $dep = new NoConstructor();
        $this->container->set(NoConstructor::class, fn() => $dep);

        $obj = $this->container->make(WithDependency::class, ['name' => 'x']);

        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertSame($dep, $obj->dep);
    }

    public function testMakeBindsInterfaceViaAlias(): void
    {
        $this->container->set(Implementation::class, new Implementation());
        $this->container->setAlias(SomeInterface::class, Implementation::class);

        $obj = $this->container->make(NeedsInterface::class);
        $this->assertInstanceOf(NeedsInterface::class, $obj);
        $this->assertInstanceOf(Implementation::class, $obj->dep);
    }

    public function testMakeBuildsUnregisteredClassesRecursively(): void
    {
        $obj = $this->container->make(WithDependency::class, ['name' => 'x']);
        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertInstanceOf(NoConstructor::class, $obj->dep);
    }

    public function testMakeMakesClassWhenTypeAliasIsDangling(): void
    {
        $this->container->setAlias(NoConstructor::class, 'missing');
        $obj = $this->container->make(WithDependency::class, ['name' => 'x']);
        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertInstanceOf(NoConstructor::class, $obj->dep);
    }

    public function testMakePassesParamsToNestedDependencies(): void
    {
        $obj = $this->container->make(Outer::class, ['name' => 'outer']);
        $this->assertInstanceOf(Outer::class, $obj);
        $this->assertSame('outer', $obj->name);
        $this->assertSame('outer', $obj->inner->name);
    }

    public function testMakeIgnoresNullParams(): void
    {
        $obj = $this->container->make(Defaults::class, ['value' => null]);
        $this->assertInstanceOf(Defaults::class, $obj);
        $this->assertSame('default', $obj->value);
    }

    public function testMakeUsesDefaultsAndNullForUnresolvableClasses(): void
    {
        $obj = $this->container->make(Optional::class);
        $this->assertInstanceOf(Optional::class, $obj);
        $this->assertNull($obj->withDefault);
        $this->assertNull($obj->nullable);
    }

    public function testMakeUsesNullForNullableBuiltinTypes(): void
    {
        $obj = $this->container->make(NullableBuiltin::class);
        $this->assertInstanceOf(NullableBuiltin::class, $obj);
        $this->assertNull($obj->value);
    }

    public function testMakeHandlesUnionTypeWithDefault(): void
    {
        $obj = $this->container->make(UnionType::class);
        $this->assertInstanceOf(UnionType::class, $obj);
        $this->assertSame(1, $obj->value);
    }

    public function testMakeHandlesVariadic(): void
    {
        $obj = $this->container->make(Variadic::class);
        $this->assertInstanceOf(Variadic::class, $obj);
        $this->assertSame([], $obj->items);
    }

    public function testUnresolvableParameterThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Unable to resolve parameter ($name) for class: ' . WithDependency::class);
        $this->container->make(WithDependency::class);
    }

    public function testMakeMissingClassThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->container->make('Does\\Not\\Exist');
    }

    public function testMakeInterfaceThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->container->make(SomeInterface::class);
    }

    public function testMakePrivateConstructorThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->container->make(PrivateConstructor::class);
    }

    public function testReflectionExceptionFromConstructorIsWrapped(): void
    {
        foreach ([ThrowsReflectionException::class, ThrowsReflectionExceptionWithDependency::class] as $class) {
            try {
                $this->container->make($class);
                $this->fail('ContainerException was not thrown');
            } catch (ContainerException $e) {
                $this->assertSame('Unable to make class: ' . $class, $e->getMessage());
                $this->assertInstanceOf(ReflectionException::class, $e->getPrevious());
            }
        }
    }

    public function testCircularDependencyThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('circular dependency detected (' . CircularA::class . ' -> ' . CircularB::class . ' -> ' . CircularA::class . ')');
        $this->container->make(CircularA::class);
    }

    public function testResolveDependenciesIsAvailableToSubclasses(): void
    {
        $container = new class extends Container {
            /**
             * @return array<string, mixed>
             */
            public function dependencies(): array
            {
                $constructor = (new ReflectionClass(WithDependency::class))->getConstructor();
                return $constructor === null ? [] : $this->resolveDependencies($constructor, ['name' => 'x']);
            }
        };

        $args = $container->dependencies();
        $this->assertInstanceOf(NoConstructor::class, $args['dep']);
        $this->assertSame('x', $args['name']);
    }

    public function testSubclassGetOverrideIsUsedByMake(): void
    {
        $dep = new NoConstructor();
        $container = new OverridingContainer();
        $container->provided[NoConstructor::class] = $dep;

        $obj = $container->make(WithDependency::class, ['name' => 'x']);
        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertSame($dep, $obj->dep);
    }

    public function testSubclassGetEntryOverrideIsUsedByGet(): void
    {
        $container = new OverridingContainer();
        $container->set('a', 'value');
        $container->setAlias('b', 'a');
        $this->assertSame('entry:value', $container->get('a'));
        $this->assertSame('entry:value', $container->get('b'));
    }

    public function testSubclassResolveDependenciesOverrideIsUsedByMake(): void
    {
        $container = new OverridingContainer();

        $obj = $container->make(WithDependency::class);
        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertSame('injected', $obj->name);

        $obj = $container->make(ZeroParameterConstructor::class);
        $this->assertInstanceOf(ZeroParameterConstructor::class, $obj);
        $this->assertSame(1, $container->resolveDependenciesCalls[ZeroParameterConstructor::class]);
    }

    public function testSubclassMakesUnregisteredClassesRecursively(): void
    {
        $container = new OverridingContainer();
        $obj = $container->make(Outer::class, ['name' => 'outer']);
        $this->assertInstanceOf(Outer::class, $obj);
        $this->assertSame('outer', $obj->inner->name);
    }

    public function testContainersDoNotShareEntriesWhenMaking(): void
    {
        $dep = new NoConstructor();
        $this->container->set(NoConstructor::class, $dep);
        $this->container->make(WithDependency::class, ['name' => 'x']);

        $obj = (new Container())->make(WithDependency::class, ['name' => 'x']);
        $this->assertInstanceOf(WithDependency::class, $obj);
        $this->assertNotSame($dep, $obj->dep);
    }

    public function testMakeCanBeRetriedAfterFailure(): void
    {
        try {
            $this->container->make(WithDependency::class);
        } catch (ContainerException) {
        }

        $this->assertInstanceOf(WithDependency::class, $this->container->make(WithDependency::class, ['name' => 'x']));
    }

}

// Fixtures

class NoConstructor
{
}

class WithDependency
{
    public function __construct(public NoConstructor $dep, public string $name)
    {
    }
}

interface SomeInterface
{
}

class Implementation implements SomeInterface
{
}

class NeedsInterface
{
    public function __construct(public SomeInterface $dep)
    {
    }
}

class Inner
{
    public function __construct(public string $name = 'default')
    {
    }
}

class Outer
{
    public function __construct(public Inner $inner, public string $name)
    {
    }
}

class Defaults
{
    public function __construct(public ?string $value = 'default')
    {
    }
}

class Optional
{
    public function __construct(public ?SomeInterface $nullable, public ?SomeInterface $withDefault = null)
    {
    }
}

class NullableBuiltin
{
    public function __construct(public ?string $value)
    {
    }
}

class UnionType
{
    public function __construct(public int|string $value = 1)
    {
    }
}

class Variadic
{
    /** @var array<mixed> */
    public array $items;

    public function __construct(mixed ...$items)
    {
        $this->items = $items;
    }
}

class PrivateConstructor
{
    private function __construct()
    {
    }
}

class CircularA
{
    public function __construct(public CircularB $b)
    {
    }
}

class CircularB
{
    public function __construct(public CircularA $a)
    {
    }
}

class ThrowsReflectionException
{
    /**
     * @throws ReflectionException
     */
    public function __construct()
    {
        throw new ReflectionException('From constructor');
    }
}

class ThrowsReflectionExceptionWithDependency
{
    /**
     * @throws ReflectionException
     */
    public function __construct(public NoConstructor $dep)
    {
        throw new ReflectionException('From constructor');
    }
}

class ZeroParameterConstructor
{
    public function __construct()
    {
    }
}

class OverridingContainer extends Container
{

    /** @var array<string, mixed> */
    public array $provided = [];

    /** @var array<string, int> */
    public array $resolveDependenciesCalls = [];

    public function has(string $id): bool
    {
        return isset($this->provided[$id]) || parent::has($id);
    }

    public function get(string $id): mixed
    {
        return array_key_exists($id, $this->provided) ? $this->provided[$id] : parent::get($id);
    }

    protected function getEntry(string $id): mixed
    {
        $entry = parent::getEntry($id);
        return is_string($entry) ? 'entry:' . $entry : $entry;
    }

    protected function resolveDependencies(ReflectionMethod $constructor, array $params = []): array
    {
        $class = $constructor->getDeclaringClass()->getName();
        $this->resolveDependenciesCalls[$class] = ($this->resolveDependenciesCalls[$class] ?? 0) + 1;

        if ($class === WithDependency::class && !isset($params['name'])) {
            $params['name'] = 'injected';
        }

        return parent::resolveDependencies($constructor, $params);
    }

}
