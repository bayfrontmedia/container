<?php

declare(strict_types=1);

namespace Bayfront\Container\Tests;

use Bayfront\Container\Container;
use Bayfront\Container\ContainerException;
use Bayfront\Container\NotFoundException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ContainerTest extends TestCase
{

    private Container $container;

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

    public function testNullEntriesExist(): void
    {
        $this->container->set('n', null);
        $this->assertTrue($this->container->has('n'));
        $this->assertNull($this->container->get('n'));

        $this->expectException(ContainerException::class);
        $this->container->set('n', 'other');
    }

    public function testSetThrowsOnDuplicateUnlessOverwrite(): void
    {
        $this->container->set('a', 1);
        $this->container->set('a', 2, true);
        $this->assertSame(2, $this->container->get('a'));

        $this->expectException(ContainerException::class);
        $this->container->set('a', 3);
    }

    public function testGetMissingThrowsNotFound(): void
    {
        $this->assertFalse($this->container->has('missing'));
        $this->expectException(NotFoundException::class);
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

    public function testCircularClosureThrows(): void
    {
        $this->container->set('a', fn(Container $c) => $c->get('b'));
        $this->container->set('b', fn(Container $c) => $c->get('a'));

        $this->expectException(ContainerException::class);
        $this->container->get('a');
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

    public function testDanglingAliasIsNotFound(): void
    {
        $this->container->setAlias('alias', 'missing');
        $this->assertFalse($this->container->has('alias'));
        $this->expectException(NotFoundException::class);
        $this->container->get('alias');
    }

    public function testAliasToRemovedEntryIsNotFound(): void
    {
        $this->container->set('id', 1);
        $this->container->setAlias('alias', 'id');
        $this->container->remove('id');
        $this->assertFalse($this->container->has('alias'));
    }

    public function testAliasLoopIsNotFound(): void
    {
        $this->container->setAlias('a', 'b');
        $this->container->setAlias('b', 'a');
        $this->assertFalse($this->container->has('a'));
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

    public function testMakeInjectsContainerEntriesAndParams(): void
    {
        $dep = new NoConstructor();
        $this->container->set(NoConstructor::class, $dep);

        $obj = $this->container->make(WithDependency::class, ['name' => 'x']);

        $this->assertSame($dep, $obj->dep);
        $this->assertSame('x', $obj->name);
    }

    public function testMakeBindsInterfaceViaAlias(): void
    {
        $this->container->set(Implementation::class, new Implementation());
        $this->container->setAlias(SomeInterface::class, Implementation::class);

        $obj = $this->container->make(NeedsInterface::class);
        $this->assertInstanceOf(Implementation::class, $obj->dep);
    }

    public function testMakeBuildsUnregisteredClassesRecursively(): void
    {
        $obj = $this->container->make(WithDependency::class, ['name' => 'x']);
        $this->assertInstanceOf(NoConstructor::class, $obj->dep);
    }

    public function testMakeDoesNotPassParamsToNestedDependencies(): void
    {
        $obj = $this->container->make(Outer::class, ['name' => 'outer']);
        $this->assertSame('outer', $obj->name);
        $this->assertSame('default', $obj->inner->name);
    }

    public function testMakeAcceptsExplicitNull(): void
    {
        $obj = $this->container->make(Defaults::class, ['value' => null]);
        $this->assertNull($obj->value);
    }

    public function testMakeUsesDefaultsAndNullForUnresolvableClasses(): void
    {
        $obj = $this->container->make(Optional::class);
        $this->assertNull($obj->withDefault);
        $this->assertNull($obj->nullable);
    }

    public function testMakeDoesNotShareDefaultObjects(): void
    {
        $this->assertNotSame(
            $this->container->make(DefaultObject::class)->dep,
            $this->container->make(DefaultObject::class)->dep
        );
    }

    public function testMakeHandlesUnionTypeWithDefault(): void
    {
        $this->assertSame(1, $this->container->make(UnionType::class)->value);
    }

    public function testMakeHandlesVariadic(): void
    {
        $this->assertSame([], $this->container->make(Variadic::class)->items);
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
        $this->container->make('Does\\Not\\Exist'); // @phpstan-ignore argument.type
    }

    public function testMakeInterfaceThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->container->make(SomeInterface::class);
    }

    public function testCircularDependencyThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected: ' . CircularA::class . ' -> ' . CircularB::class . ' -> ' . CircularA::class);
        $this->container->make(CircularA::class);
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

class DefaultObject
{
    public function __construct(public stdClass $dep = new stdClass())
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
