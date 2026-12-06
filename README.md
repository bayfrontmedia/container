## Container

An easy to use PSR-11 compatible dependency injection container.

- [License](#license)
- [Author](#author)
- [Requirements](#requirements)
- [Installation](#installation)
- [Tests](#tests)
- [Usage](#usage)

## License

This project is open source and available under the [MIT License](LICENSE).

## Author

<img src="https://cdn1.onbayfront.com/bfm/brand/bfm-logo.svg" alt="Bayfront Media" width="250" />

- [Bayfront Media homepage](https://www.bayfrontmedia.com?utm_source=github&amp;utm_medium=direct)
- [Bayfront Media GitHub](https://github.com/bayfrontmedia)

## Requirements

* PHP `^8.4`

## Installation

```
composer require bayfrontmedia/container
```

## Tests

```shell
composer install
composer test
composer analyse
```

## Usage

### Start using the container

```php
use Bayfront\Container\Container;

$container = new Container();
```

> **Security note:** IDs, aliases and class names passed to the container should come from your own code, 
> never from user input. `make()` will instantiate any class it is given.

### Public methods

- [set](#set)
- [make](#make)
- [getIds](#getids)
- [get](#get)
- [has](#has)
- [remove](#remove)
- [setAlias](#setalias)
- [getAliases](#getaliases)
- [hasAlias](#hasalias)
- [removeAlias](#removealias)

## set

**Description:**

Set an entry into the container.

Anonymous functions (closures) are called the first time the entry is used (by `get()`, or when injected by `make()`), 
and the result is saved.

**Parameters:**

- `$id` (string)
- `$value` (mixed)
- `$overwrite = false` (bool): If false, a `ContainerException` is thrown if an entry with the same ID already exists.
Otherwise, it is overwritten.

**Returns:**

- (void)

**Throws:**

- `Bayfront\Container\ContainerException`

**Example:**

Any type of value can be set in the container.

Services with dependencies can be set using an anonymous function (a `\Closure`)
which returns an instance of the class. 

The first time a service is requested from the container using `get()` (or injected by `make()`), 
the anonymous function is called and the result is saved. 
On subsequent calls, the same ID always returns the same result.

The anonymous function is always passed the container instance as its first argument. 
This allows you to reference other items from the container, if needed. 
If you do not need access to the container, the parameter may be omitted from the function signature.

```php
// Set a service with no dependencies

$container->set('Fully\Namespaced\ClassName', function () {
    return new ClassName();
});

// Set a service with dependencies

$container->set('Fully\Namespaced\ClassName', function (ContainerInterface $container) {
    $dependency = $container->get('Fully\Namespaced\Dependency');
    return new ClassName($dependency);
});

// Any type of value can be set, then used as a parameter

$container->set('classname_config', [
    // Config array
]);

$container->set('Fully\Namespaced\ClassName', function (ContainerInterface $container) {
    $config = $container->get('classname_config');
    return new ClassName($config);
});

// Preexisting class instances can be set without using an anonymous function

$class = new ClassName();
$container->set('ClassName', $class);

// To store a closure itself (rather than its result), wrap it in another closure

$container->set('callback', fn() => function () {
    // ...
});
```


## make

**Description:**

Makes and returns a new class instance, automatically injecting dependencies.
A new instance is returned on every call.

Each constructor parameter is resolved in this order:

1. A value given in `$params`, keyed by parameter name (`null` is allowed)
2. A container entry (or alias) matching the parameter's class or interface type
3. A new instance of the parameter's class, made recursively (`$params` are not passed on)
4. The parameter's default value
5. `null`, if the parameter's type is nullable

Exceptions thrown by constructors or container closures are not caught.

**Parameters:**

- `$class` (string): Fully namespaced class name
- `$params = []` (array): Constructor arguments, keyed by parameter name.

**Returns:**

- (object)

**Throws:**

- `Bayfront\Container\ContainerException`: If the class does not exist or cannot be instantiated,
  a parameter cannot be resolved, or a circular dependency is detected

**Example:**

```php

class ClassName {

    public function __construct(protected AnotherService $service, protected array $config)
    {
    }

}

$instance = $container->make('Fully\Namespaced\ClassName', [
    'config' => []
]);
```

For services which are used more than once, it is much faster to make the instance once and save it in the container:

```php
$container->set('Fully\Namespaced\ClassName', function (Container $container) {
    return $container->make('Fully\Namespaced\ClassName', [
        'config' => []
    ]);
});

$instance = $container->get('Fully\Namespaced\ClassName'); // Made on first use, then reused
```

This also speeds up making other classes which depend on it,
as dependencies which exist in the container are injected without being made again.

## getIds

**Description:**

Returns an array of all entry IDs existing in the container.

**Parameters:**

- None.

**Returns:**

- (array): List of entry IDs

**Example:**

```php
$ids = $container->getIds();
```

## get

**Description:**

Get an entry from the container by its ID or alias.

**Parameters:**

- `$id` (string)

**Returns:**

- (mixed)

**Throws:**

- `Bayfront\Container\NotFoundException`: If the ID or alias does not exist
- `Bayfront\Container\ContainerException`: If a closure references itself while being resolved

**Example:**

```php
$service = $container->get('Fully\Namespaced\ClassName');
```

## has

**Description:**

Can an entry be resolved using `get()` with this ID or alias?

An alias whose target does not exist returns `false`.

**Parameters:**

- `$id` (string): ID or alias

**Returns:**

- (bool)

**Example:**

```php
if ($container->has('Fully\Namespaced\ClassName')) {
    // Do something
}
```

## remove

**Description:**

Remove entry from container, if existing.

Aliases pointing to the entry are kept, but will not resolve until the entry is set again.

**Parameters:**

- `$id` (string)

**Returns:**

- (void)

**Example:**

```php
$container->remove('Fully\Namespaced\ClassName');
```

## setAlias

**Description:**

Set an alias for a given ID.

The ID may also be another alias.

**Parameters:**

- `$alias` (string)
- `$id` (string)
- `$overwrite = false` (bool): If false, a `ContainerException` is thrown if an alias with the same name already exists.
Otherwise, it will be overwritten.

**Returns:**

- (void)

**Throws:**

- `Bayfront\Container\ContainerException`

**Example:**

```php
$container->setAlias('alias', 'Fully\Namespaced\ClassName');
```

One benefit of aliases is that they allow you to retrieve entries from the container in a concise, 
easy to remember manner. In addition, aliases allow you to bind an interface to an implementation.

For example:

```php
$container->set('Fully\Namespaced\Implementation', new Implementation());
$container->setAlias('Fully\Namespaced\Interface', 'Fully\Namespaced\Implementation');
```

Now, whenever a class requires `Fully\Namespaced\Interface`,
the `Fully\Namespaced\Implementation` entry will be injected.

## getAliases

**Description:**

Returns an array of all existing aliases.

**Parameters:**

- None.

**Returns:**

- (array): Alias => ID

**Example:**

```php
$aliases = $container->getAliases();
```

## hasAlias

**Description:**

Does alias exist?

**Parameters:**

- `$alias` (string)

**Returns:**

- (bool)

**Example:**

```php
if ($container->hasAlias('alias')) {
    // Do something
}
```

## removeAlias

**Description:**

Remove alias.

**Parameters:**

- `$alias` (string)

**Returns:**

- (void)

**Example:**

```php
$container->removeAlias('alias');
```
