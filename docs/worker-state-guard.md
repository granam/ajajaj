# The worker-state guard

Production runs FrankenPHP in worker mode, so state left on a resident service or in a static
property is read by the next request, another customer's. `StatelessResidentServicesPass` fails
the container build over such state. Why it exists is in
[worker-mode.md](implementation/worker-mode.md). This page is how to decide what it looks at.

`Ajajaj\Worker\AjajajStateGuardBundle` switches it on, listed for every environment in
`config/bundles.php`. A shop with a Kernel of its own adds the same line.

## Checked by default

- anything under `Ajajaj\`, wherever it is installed;
- any other class whose file is outside Composer's `vendor/`, whatever its namespace.

So a shop's own services are checked with nothing to set up. A library's classes are not, and
neither are the properties a library class declares under a shop's class. PHP reports where a
file really is, so a package symlinked into `vendor/` from outside it, as a Composer path
repository does, counts as the project's own.

The guard sees the classes the container registers as services, and their parents. No rule makes
it look at any other.

## Making a property pass

| In the code | Covers |
|---|---|
| `readonly` property or class | the best choice: PHP enforces it |
| `ResetInterface` on a shared service | the whole service, which the kernel resets between requests |
| `#[SafeToKeepBetweenRequests]` on a property | that one property, declared safe to leave unreset |
| `#[StatelessService(because: '…')]` on a class | the whole class, for state derived from the build |

`#[SafeToKeepBetweenRequests]` is taken at its word: whatever the property still holds from one request
must be safe for the next one to read.

```php
use Ajajaj\Worker\SafeToKeepBetweenRequests;

class TariffTable
{
    /** @var array<string, int>|null read from the compiled container only */
    #[SafeToKeepBetweenRequests]
    private ?array $tariffs = null;
}
```

## Rules in configuration

`ajajaj_state_guard` brings code into the guard or takes it out, for what the defaults get wrong
and for code you cannot edit. Each side takes four lists:

| List | An entry |
|---|---|
| `directories` | absolute, under `%kernel.project_dir%`, or relative to the project directory |
| `namespaces` | `Acme\Loyalty`, with or without the trailing `\` |
| `classes` | `Acme\Loyalty\PointsCache` |
| `properties` | `Acme\Loyalty\PointsCache::$balances` |

YAML, in `config/packages/ajajaj_state_guard.yaml`:

```yaml
ajajaj_state_guard:
    include:
        namespaces: ['Acme\Loyalty']          # a plugin installed under vendor/
    exclude:
        properties: ['Acme\Loyalty\PointsCache::$rates']
```

PHP, in `config/packages/ajajaj_state_guard.php`:

```php
<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'ajajaj_state_guard' => [
        'include' => ['namespaces' => ['Acme\Loyalty']],
        'exclude' => ['properties' => ['Acme\Loyalty\PointsCache::$rates']],
    ],
]);
```

A closure calling `$container->extension('ajajaj_state_guard', [...])` works as well.

**XML works, but avoid it.** Symfony 7.4 deprecates XML configuration and 8.0 removes it. The
kernel also loads only `*.php` and `*.yaml` from `config/packages/`, so **an XML file put there is
ignored without a word**; it applies only when a YAML or PHP file imports it. The elements are
singular: `<guard:include><guard:namespace>…</guard:namespace></guard:include>`, in the namespace
`http://example.org/schema/dic/ajajaj_state_guard`.

### Which rule wins

1. A property rule. For an inherited property, the rule naming the class nearest to the service,
   on the way up to the class that declares it.
2. A class rule.
3. Namespace and directory rules: the longer namespace and the deeper directory win. When a
   namespace rule and a directory rule disagree about a class, neither is more specific. If that
   class has state to check, the build stops and asks for a class rule.
4. The default above.

Without a property rule, **an inherited property is checked only when both the service's class and
the declaring class are in**. Excluding a base class removes what it declares from every child.
Including a plugin does not bring in what its library parents declare.

Rules only decide what is looked at. `readonly`, `reset()` and both attributes work the same on
included code.

A property that comes from a trait counts as the using class's own. So a library trait used in
your class is checked, and a property rule on your class takes it out. For the same reason a rule
cannot name a trait or an interface.

### What stops the build

- the same entry under both `include` and `exclude`;
- a namespace rule and a directory rule that disagree about a class with state to check;
- a rule that would do nothing: no such directory, class or property, or one that reaches no
  registered class and no parent of one. Otherwise an `include` that is misspelled, or names a
  class that is no service, would leave code unchecked in silence.

The last one applies to every environment that loads the rule. A rule for code only some have, a
development tool or `tests/`, belongs under `when@dev` or `when@test`: the production image
installs without development packages.

## What it does not see

- a `static` variable inside a function;
- the static properties of an abstract class nothing extends, because the pass skips abstract
  definitions, and Symfony registers excluded files, which must not be loaded, as abstract too;
- what an object holds that a `readonly` property points at.
