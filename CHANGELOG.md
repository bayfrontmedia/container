# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities

## [3.1.0] - 2026.12.09

### Added

- Added `getIds` method.
- Alias chains (an alias may point to another alias).
- Circular dependency detection in `make()`.
- Nullable constructor parameters are resolved as `null` when no other value is available.
- Added PHPUnit tests, PHPStan analysis and a GitHub Actions workflow.

### Changed

- `make()` falls back to a parameter's default value when its class cannot be instantiated.
- Performance improvements: `get()` is faster, and `make()` caches constructor details per class 
  (shared by all containers), making repeated calls around 30-45% faster. 
  The first `make()` of each class in a process is slower (around 0.2µs per class).
- `make()` makes a class which is not in the container when its alias cannot be resolved, 
  instead of throwing a `NotFoundException`.
- `NotFoundException` accepts any `Throwable` as its previous exception.

### Deprecated

- Deprecated `getEntries` method in favor of `getIds`.

### Fixed

- Union, intersection and variadic parameters no longer cause errors.
- Making an interface, abstract class or a class with a non-public constructor throws a `ContainerException`.
- Fixed `README.md` interface binding example.

### Security

- Exception messages no longer include exported class definitions.

## [3.0.2] - 2026.08.04

### Changed

- Miscellaneous code and performance improvements.

## [3.0.1] - 2024.12.23

### Added

- Tested up to PHP v8.4.
- Updated GitHub issue templates.

## [3.0.0] - 2023.01.21

### Changed

- Refactored code to only support PHP 8.

## [2.0.1] - 2023.01.21

### Fixed

- Fixed `getAliases` bug

## [2.0.0] - 2023.01.21

### Added

- Complete rewrite, now supporting PHP 8.0 and above.

## [1.1.3] - 2020.09.08

### Changed

- Changed return type declaration from `object` to `mixed` from `get`, `set`, and `create` methods,
as this does not allow specific class name type hinting/return type declarations
where these methods are used.

## [1.1.2] - 2020.08.29

### Fixed

- Fixed a bug where some thrown exceptions were not properly chained.

## [1.1.1] - 2020.08.18

### Changed

- Updated `README.md` documentation

## [1.1.0] - 2020.08.04

### Added

- Added `put()` method

## [1.0.0] - 2020.08.01

### Added

- Initial release.