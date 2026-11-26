# The worker-state guard

Production runs FrankenPHP in worker mode, so state left on a resident service or in a static
property is read by the next request, another customer's. `WorkerStateGuardPass` fails
the container build over such state. Why it exists is in
[worker-mode.md](implementation/worker-mode.md). This page is how to decide what it looks at and
what it takes as safe.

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
| `ResetInterface` on a shared service tagged `kernel.reset`, as `autoconfigure` tags it | the whole service, which the kernel resets between requests, statics included, so `reset()` has to clear them too |
| `#[SafeToKeepBetweenRequests]` on a property | that one property |
| `#[SafeToKeepBetweenRequests]` on a class | all of the class, inherited properties and ones added later included |

The kernel calls `reset()` only on a service that was built, so a static written without one stays.
Decorating a service by its id moves its tag to the decorator, and decorating that one moves it on.
The guard accepts the tag on the shared decorator left holding it. The kernel resets that one, so
every decorator from there down has to pass `reset()` on, which the guard cannot see. **With two
decorators on the same id, the inner one is refused if it keeps state**, even when the outer one
does reset it: its tag moves out and Symfony records nothing about it. Mark or exclude its state.

The attribute says that you decided any following request can safely reuse what is kept. It is
taken at its word, so whatever is still there must be safe for another customer's request to read.
It keeps and clears nothing itself. It takes an optional `because: '…'`, which nothing requires.

```php
use Ajajaj\Worker\SafeToKeepBetweenRequests;

class TariffTable
{
    /** @var array<string, int>|null read from the compiled container only */
    #[SafeToKeepBetweenRequests]
    private ?array $tariffs = null;
}
```

## A class that extends a safe one

A flag on a class is not inherited in silence. **A class the guard checks that extends a class
flagged safe, directly or further up, must be flagged too**, even one that adds nothing. Until it
is, the build fails and names it.

| Its flag | What is checked |
|---|---|
| `#[SafeToKeepBetweenRequests]` | nothing: all it has is kept, as on any class flagged safe |
| `#[NotSafeToKeepBetweenRequests]` | its own properties, and the inherited `public` and `protected` ones, which it can change |

**What a safe class keeps in `private` properties, its own or inherited, stays safe** under every
class below it, none of which has access to them.

A class flagged not safe ends the question. The classes below it need no flag and are checked as it
is. Flag one safe to keep all it has again.

```php
#[NotSafeToKeepBetweenRequests]
class ShopPipeline extends OrderedPipeline
{
    private ?string $customerGroup = null;   // checked; the private hook order of the parent is not
}
```

The flag is either attribute on the class, or a [rule in configuration](#rules-in-configuration),
which can flag a whole directory, or code you cannot edit. All this concerns flags on classes. A
mark on a single property goes with that property into every child class, a not safe one included.

## Rules in configuration

`ajajaj_state_guard` brings code into the guard (`include`) or takes it out (`exclude`), for what
the defaults get wrong and for code you cannot edit. It also flags classes, under
`safe_to_keep_between_requests` and `not_safe_to_keep_between_requests`. Each of the four takes
these lists, the two flags without `properties`:

| List | An entry |
|---|---|
| `directories` | absolute, under `%kernel.project_dir%`, or relative to the project directory |
| `namespaces` | `Acme\Loyalty`, with or without the trailing `\` |
| `classes` | `Acme\Loyalty\PointsCache` |
| `properties` | `Acme\Loyalty\PointsCache::$balances` |

A flag from configuration is the same flag as the attribute: such a class keeps everything, if
flagged safe, and the classes below it must be flagged. **A directory or namespace flagged safe
flags every class in it**, ones added later included, so none of their state is checked.

YAML, in `config/packages/ajajaj_state_guard.yaml`:

```yaml
ajajaj_state_guard:
    include:
        namespaces: ['Acme\Loyalty']          # a plugin installed under vendor/
    exclude:
        properties: ['Acme\Loyalty\PointsCache::$rates']
    not_safe_to_keep_between_requests:
        directories: ['src/Checkout']         # as if each class there had the attribute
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

For what the guard looks at:

1. A property rule. For an inherited property, the rule naming the class nearest to the service,
   on the way up to the class that declares it. A `private` property is hidden by a class below
   it that has its own property of that name: a rule naming that class, or one below it, means
   the new one.
2. A class rule.
3. Namespace and directory rules: the longer namespace and the deeper directory win. When a
   namespace rule and a directory rule disagree about a class, neither is more specific. Where
   the answer decides whether a property is checked, or whether a flag is asked for, the build
   stops and asks for a class rule.
4. The default above.

Without a property rule, **an inherited property is checked only when both the service's class and
the declaring class are in**. Excluding a base class removes what it declares from every child.
Including a plugin does not bring in what its library parents declare.

For which flag a class has:

1. A class rule and the attribute on the class. They must agree.
2. Namespace and directory rules, chosen as above. So the attribute takes one class out of a
   directory flagged the other way.

`include` and `exclude` only decide what is looked at. `readonly`, `reset()` and the flags work the
same on included code. A class the guard does not look at is not asked for a flag.

A property that comes from a trait counts as the using class's own. So a library trait used in
your class is checked, and a property rule on your class takes it out. For the same reason a rule
cannot name a trait or an interface.

### What stops the build

- a class that has to be flagged and is not;
- a class with both attributes, or a class rule that contradicts its attribute;
- the same entry under both `include` and `exclude`, or under both flags;
- a namespace rule and a directory rule that disagree about a class's flag, or about whether to
  look at a class where the answer matters (see above);
- a rule that would do nothing: no such directory, class or property, or one that reaches no
  registered class and no parent of one. Otherwise an `include` that is misspelled, or names a
  class that is no service, would leave code unchecked in silence.

The last one applies to every environment that loads the rule. A rule for code only some have, a
development tool or `tests/`, belongs under `when@dev` or `when@test`: the production image
installs without development packages.

## What it does not see

- a `static` variable inside a function;
- the instance properties of a non-shared service that a shared one holds, which live as long;
- the static properties of an abstract class nothing extends, because the pass skips abstract
  definitions, and Symfony registers excluded files, which must not be loaded, as abstract too;
- what an object holds that a `readonly` property points at;
- what a class passes to a parent's method that a safe parent then keeps in a `private` property.
