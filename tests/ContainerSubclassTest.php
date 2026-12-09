<?php

namespace Bayfront\Container\Tests;

use Bayfront\Container\Container;

/**
 * Runs every container test against a subclass, which uses the overridable methods internally.
 */
class ContainerSubclassTest extends ContainerTest
{

    protected function setUp(): void
    {
        $this->container = new class extends Container {
        };
    }

}
