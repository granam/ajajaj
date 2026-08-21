<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Adds the declared code sequences to the schema Doctrine expects to find.
 *
 * Without this, `doctrine:schema:validate` fails on any database that has ever created a
 * product: the sequence exists, no entity maps it, so SchemaTool reports
 * `DROP SEQUENCE product_code_seq CASCADE` as the difference. Executing that drop stops
 * product creation dead, so the tooling was wrong rather than the database — and a
 * validator nobody can believe is worse than no validator, because it trains people to
 * ignore the one thing that would catch real mapping drift.
 *
 * Describing the sequences beats filtering them out. `schema_filter` would silence the
 * command just as well, but it would also hide a *genuine* problem with the same
 * sequence; the schema would say the object does not exist rather than that it is
 * expected. That distinction is why the runner's own `migrations` table is filtered and
 * these are not: one is another tool's furniture, the other is ours.
 *
 * Named after the prefix rather than the entity because the generator is prefix-keyed:
 * products and variants do not share numbering, and a shop may add a prefix of its own.
 *
 * This listener exists only because the codes come from sequences. A port whose engine has
 * none — MySQL and MariaDB — implements {@see CodeGenerator} with something else and has
 * no orphan sequence to describe, so it drops this service rather than reimplementing it.
 * See docs/database-engine.md.
 */
final readonly class CodeSequenceSchemaListener
{
    /**
     * @param iterable<DeclaresCodeSequences> $declarations
     */
    public function __construct(private iterable $declarations) {}

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();

        foreach ($this->declarations as $declaration) {
            foreach ($declaration->codeSequencePrefixes() as $prefix) {
                $name = CodeSequenceName::forPrefix($prefix);

                // Two modules may legitimately draw from one prefix, and createSequence()
                // on an existing name would throw rather than merge.
                if (!$schema->hasSequence($name)) {
                    $schema->createSequence($name);
                }
            }
        }
    }
}
