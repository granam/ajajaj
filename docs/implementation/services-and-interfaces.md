# Interfaces and service IDs

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing how a service is declared, named or aliased.**

### Interface first, always

**Anything a caller reaches by type is defined as a PHP interface first, then a class implementing
it.** That covers services, connectors, adapters, data sources, repositories, and anything a plugin
might replace or decorate.

```php
interface ImageStorage
{
    public function store(ImageSource $source, ImagePath $path): StoredImage;
}

class S3ImageStorage implements ImageStorage { /* … */ }
```

Type-hint the interface everywhere; never the implementation. The reason is specific to this project
rather than general good taste: the whole core is designed to be extended and re-pointed — a data
source swapped from Doctrine to OpenSearch, image storage swapped from local disk to S3, a price
resolver replaced by one reading a supplier API. A concrete class in a constructor signature is a
seam that cannot be used.

Value objects, entities, enums, exceptions and DTOs are exempt — they hold state or identity, not
behaviour that anyone would want to substitute.

**So are kernel and Doctrine event listeners, and this is a correction rather than an oversight.**
The rule used to name them, and not one of the six in `src/` has ever implemented an interface. A
listener is not reached by type: the dispatcher holds it by service id, and replacing one means
repointing its tag — which an interface neither helps nor records. Writing one would produce a
type nothing type-hints, which is the dead weight the service-ID section warns about. The same goes
for a decorator, reached through `decorates:`.

**Pipeline hooks are the opposite case and do keep their interface**, because `PipelineHook` is what
`_instanceof` tags and what the ordering graph names — there the interface *is* the registration.

### Service IDs are snake_case with dots

**Every Symfony service is registered with a `snake_case.dot.notation` ID**, and referenced by that
ID from non-PHP config. That half is universal — 45 of 45. Add an FQCN → dotted `alias:` so
type-hint autowiring still works:

```yaml
ajajaj.catalogue.image_storage:
    class: Ajajaj\Catalogue\Image\S3ImageStorage
Ajajaj\Catalogue\Image\ImageStorage:
    alias: ajajaj.catalogue.image_storage
```

**The alias names whatever a caller would type-hint, which is not always an interface.** Of the 45
services, 19 are aliased on an interface, 24 on their own class, and 2 carry no alias — and the
split is not laxity, it follows from how each is reached:

- **On the interface**, whenever the service is a *seam* something may re-point: `ProductSource`,
  `ProjectionWriter`, `PriceResolver`, `IdempotencyStore`. This is the case the rule above is
  written for, and the alias is what makes the swap one line.
- **On its own class** where substitution is not by type at all. A listener is replaced by
  repointing its tag, a state provider or processor is resolved by API Platform from a tagged
  locator, and a declaration class (`CatalogueQueryParameters`, `CataloguePermissions`) *does*
  implement an interface — but that interface is a tag marker gathered by `!tagged_iterator`, so
  aliasing it would name one member of a set nobody wants one member of. The alias still earns its
  place: a test or a decorator fetches the thing by type.
- **No alias** when nothing should autowire it. `ajajaj.api.idempotency.valkey` is a `\Redis`
  reached through a service locator by id, and aliasing a vendor class would offer the raw
  connection to the whole application — the opposite of the isolation the locator buys. A decorator
  (`ajajaj.api.problem_schema_open_api_factory`) is the other case: it is reached through
  `decorates:` and never by type.

The question to ask is therefore *"how would a caller name this?"*, not *"does it have an
interface?"* — an alias nobody could type-hint is dead weight, and one on a vendor class is a leak.

Naming: **`ajajaj.<module>.<thing>`**, following the twelve modules in
[docs/modules-and-roadmap.md](../modules-and-roadmap.md) — `ajajaj.catalogue.*`,
`ajajaj.pricing.*`, `ajajaj.search.*`.

**Never `app.*`.** That prefix belongs to the shop built *on* this core, not to the core: `App\` is
Symfony's default namespace, so every downstream project will have its own `app.*` services. Sharing
the prefix makes core and shop indistinguishable in `debug:container` and lets a shop silently
override a core service by accidental name collision. Sylius takes the same approach — 2,800+ service
IDs, all prefixed `sylius.`, none `app.`.

Why dotted IDs at all: an IDE class rename silently breaks an FQCN written as a string in YAML, and
this project will reference services from YAML, from listener ordering constraints, and from plugin
manifests.
