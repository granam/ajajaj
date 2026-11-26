# Permissions

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the permission vocabulary or a declaration of permissions.**

## Permissions: a generated vocabulary, declared by the module that owns it

**A permission is `module.resource:operation`** — `catalogue.product:write` — and the set of
them is the union of what every module declared. [docs/auth.md](../auth.md) argues the
model from a survey of seven cores; this is what the code does with it.

**Generated from resource × verb, never hand-written per resource.** `CrudPermissions::for()`
produces all of a resource's permissions at once, so `read`, `write` and `delete` cannot drift
apart in spelling, and a verb added later reaches every resource without anyone revisiting
them one by one. Vendure shows the cost of the alternative: it has both `ReadCatalog` and
`ReadProduct`, so every resolver must remember to accept either, and forgetting one silently
over- or under-restricts.

**`Permission` is a class, not an enum, and that is forced rather than preferred.** An enum's
cases must be literals, so a *generated* vocabulary cannot be one. The cost is that
permissions are not singletons and `===` is meaningless on them; `equals()` and `satisfies()`
are the vocabulary, and neither invites the comparison that would silently be wrong.

**Wildcards are ordinary permissions with no branch in the checker.** `*:*` is super-admin,
`catalogue.product:*` everything to products, `*:read` a reporting account — each satisfying a
requirement because its components match, not because it is special-cased. Medusa's shape, and
the reason to copy it: a "is this the super user" branch is a second place the rule lives, and
two places drift. Here a wildcard is a row a merchant can grant, revoke and read like any other.

**Satisfaction is asymmetric, and this is the half worth getting right.** `$held->satisfies($required)`
lets a wildcard *held* widen what its holder may do, and never lets a narrow permission answer
a wildcard *requirement* — otherwise `catalogue.product:read` would satisfy a demand to do
everything. Written in that order so the direction reads out of the call site.

**A module declares its own permissions**, through `DeclaresPermissions`, and implementing the
interface is the whole registration — `_instanceof` tags it. The same shape as
`DeclaresQueryParameters`, `DocumentsProblemType` and `DeclaresCodeSequences`, and the failure
it prevents is the sharpest of the four: an untagged declaration leaves every name it meant to
publish undeclared, so an endpoint requiring one refuses it as unknown, and the investigation
goes to the endpoint rather than to the missing tag.

**The catalogue declares through that same interface** rather than core keeping constants and
offering declaration only to plugins. A mechanism core exempts itself from is one nobody
exercises — the day a plugin's declaration stopped reaching the vocabulary, nothing in core
would have been using the path that broke.

**Two modules claiming one name fail the container build**, from `PermissionRegistryPass`, not
the request. Resolved by renaming, deliberately: last-wins would make a permission's meaning
depend on service registration order, and first-wins would ignore a plugin's declaration while
still accepting the name — so the plugin's own checks would pass against another module's
permission. Both turn a visible build failure into a wrong answer at runtime, and here a wrong
answer is an authorization decision. The `module.` prefix is what keeps genuine collisions
rare enough for refusal to be reasonable.

The pass gets its guards from `CompileTimeDeclarationPass`, as the other registry passes do, and
**every guard throws rather than skipping**: a tagged service a pass cannot construct must fail
the build, because skipping it drops it from the collision check while leaving it tagged and live
— the duplicate then reaches runtime, which is what the pass exists to prevent, arrived at
silently. `QueryParameterRegistryPass` refuses fewer kinds of definition: of the ways one can
differ from `new $class()`, it checks only configured arguments.

**Collisions are detected by instance, not by class name.** Two anonymous classes from one
`new class` expression share a class name, so comparing names would let a real collision
between two such declarations pass. Identity answers the question actually being asked — did
this name come from somewhere else? — while still letting one module name a permission twice,
which is one claim made twice rather than two modules disagreeing.

**The vocabulary is closed.** A wildcard *prefix* — "this plugin may declare anything under
`wishlist.`" — was considered and refused: a vocabulary that accepts names it cannot enumerate
has stopped being able to publish itself, and publishing it is the point, since a permission is
a contract with whoever grants it. It is also never validated against what anything *requires*:
a vocabulary that shrank must not make an existing role unloadable, because roles are rows
written by people, and removing a plugin should fail to satisfy its permissions rather than
fail to read the roles that mention them.
