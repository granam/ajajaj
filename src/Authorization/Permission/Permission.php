<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

use Ajajaj\Authorization\Permission\Exceptions\PermissionNameMalformed;

/**
 * One thing someone may be allowed to do, named `module.resource:operation`.
 *
 *     catalogue.product:write        pricing.price_list:read        *:*
 *
 * The `module.` prefix matches the service-ID convention (`ajajaj.<module>.<thing>`), so a
 * permission and the service enforcing it read alike.
 *
 * **A class rather than an enum, and that is forced rather than chosen.** The vocabulary is
 * *generated* from a resource list × verb list ({@see CrudPermissions}) so it cannot drift
 * in naming — and an enum's cases must be written as literals, so a generated set could not
 * be one. The cost is that a permission is not a singleton and cannot be compared with
 * `===`; {@see equals()} is why that costs nothing.
 *
 * A value object, so no interface: it holds identity, not substitutable behaviour.
 */
readonly class Permission
{
    /**
     * The component that matches every value of its position — `*:*` is super-admin,
     * `catalogue.product:*` everything to products, `*:read` a reporting account.
     *
     * Chosen because six of seven surveyed cores already spell a wildcard this way, so it
     * is the spelling an integrator arrives expecting.
     */
    public const string WILDCARD = '*';

    /**
     * Letters, digits and underscores. Deliberately excludes the two characters that carry
     * structure — `.` separates module from resource and `:` separates resource from verb —
     * so a name can always be split back into the parts it was built from. Without that,
     * `catalogue.product.variant:read` would be ambiguous about where the resource begins.
     */
    private const string COMPONENT_PATTERN = '/^[a-z0-9_]+$/';

    /**
     * @param string                $module   a module from docs/modules-and-roadmap.md, or WILDCARD
     * @param string                $resource the thing acted on, or WILDCARD
     * @param PermissionVerb|string $verb     a verb, or WILDCARD — a string only ever holds the
     *                                        wildcard, since any other spelling is refused
     */
    private function __construct(
        public string $module,
        public string $resource,
        public PermissionVerb|string $verb,
    ) {}

    public static function of(string $module, string $resource, PermissionVerb $verb): self
    {
        return new self(self::component($module, 'module'), self::component($resource, 'resource'), $verb);
    }

    /**
     * Everything that may be done to one resource — `catalogue.product:*`.
     */
    public static function everythingTo(string $module, string $resource): self
    {
        return new self(self::component($module, 'module'), self::component($resource, 'resource'), self::WILDCARD);
    }

    /**
     * One verb across every resource — `*:read`, the reporting account.
     */
    public static function everywhere(PermissionVerb $verb): self
    {
        return new self(self::WILDCARD, self::WILDCARD, $verb);
    }

    /**
     * `*:*` — super-admin, and an ordinary permission rather than a branch in the checker.
     *
     * Medusa's shape, and the reason it is worth copying: a special case for "is this the
     * super user" is a second place the rule can be wrong, and the two places drift. Here
     * it is a row like any other, satisfying everything through {@see satisfies()} alone.
     */
    public static function everything(): self
    {
        return new self(self::WILDCARD, self::WILDCARD, self::WILDCARD);
    }

    /**
     * @throws \Ajajaj\Authorization\Permission\Exceptions\PermissionNameMalformed
     */
    public static function fromName(string $name): self
    {
        // Split on the *last* colon, so a resource may never smuggle one in: the verb is
        // the tail, and everything before it is the address.
        $colon = \strrpos($name, ':');

        if ($colon === false) {
            throw PermissionNameMalformed::missingVerb($name);
        }

        $address = \substr($name, 0, $colon);
        $verb = \substr($name, $colon + 1);

        if ($address === self::WILDCARD) {
            $module = self::WILDCARD;
            $resource = self::WILDCARD;
        } else {
            $dot = \strrpos($address, '.');

            if ($dot === false) {
                throw PermissionNameMalformed::missingModule($name);
            }

            $module = self::component(\substr($address, 0, $dot), 'module', $name);
            $resource = self::component(\substr($address, $dot + 1), 'resource', $name);
        }

        if ($verb === self::WILDCARD) {
            return new self($module, $resource, self::WILDCARD);
        }

        return new self($module, $resource, PermissionVerb::tryFrom($verb) ?? throw PermissionNameMalformed::unknownVerb($name, $verb));
    }

    public function name(): string
    {
        $address = $this->module === self::WILDCARD && $this->resource === self::WILDCARD
            ? self::WILDCARD
            : $this->module . '.' . $this->resource;

        return $address . ':' . ($this->verb instanceof PermissionVerb ? $this->verb->value : $this->verb);
    }

    public function equals(self $other): bool
    {
        return $this->name() === $other->name();
    }

    /**
     * Whether holding *this* permission is enough to do what `$required` names.
     *
     * The whole authorization rule, in one place and with no branch for super-admin:
     * `*:*` satisfies everything because each of its three components matches, not because
     * it is special-cased. That is what keeps a wildcard an ordinary row a merchant can
     * grant, revoke and read in the database like any other.
     *
     * Asymmetric on purpose, and this is the easy thing to get backwards: a wildcard *held*
     * widens what its holder may do, while a wildcard *required* would be a request to do
     * everything — so only the held side may match loosely. Written `$held->satisfies($required)`,
     * the direction reads out of the call site.
     */
    public function satisfies(self $required): bool
    {
        return self::componentSatisfies($this->module, $required->module)
            && self::componentSatisfies($this->resource, $required->resource)
            && self::verbSatisfies($this->verb, $required->verb);
    }

    private static function componentSatisfies(string $held, string $required): bool
    {
        return $held === self::WILDCARD || $held === $required;
    }

    private static function verbSatisfies(PermissionVerb|string $held, PermissionVerb|string $required): bool
    {
        return $held === self::WILDCARD || $held === $required;
    }

    /**
     * @throws \Ajajaj\Authorization\Permission\Exceptions\PermissionNameMalformed
     */
    private static function component(string $value, string $part, ?string $name = null): string
    {
        if (\preg_match(self::COMPONENT_PATTERN, $value) !== 1) {
            throw PermissionNameMalformed::badComponent($name ?? $value, $part, $value);
        }

        return $value;
    }
}
