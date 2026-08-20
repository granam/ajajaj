<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

/**
 * Names the code sequences a module draws from, so the schema tooling can expect them.
 *
 * `SequenceCodeGenerator` creates its sequences at runtime, deliberately — a new prefix is
 * a code change, and requiring a migration for it would make adding one a deployment. The
 * cost is that they belong to no entity, so SchemaTool called each one an orphan and
 * offered to drop it; `doctrine:schema:validate` then failed on every database that had
 * ever created a product, which is every real one.
 *
 * A declaration fixes that at the source rather than hiding it: `CodeSequenceSchemaListener`
 * adds what is declared here to the expected schema, so the validator and the diff both
 * describe the database that actually exists. The runtime creation stays — this says which
 * sequences that creation is allowed to produce.
 *
 * Implementing the interface is the whole registration; `_instanceof` in services.yaml tags
 * it. A declaration that had to be tagged by hand would eventually be written without the
 * tag, and the symptom — a validator failing over a sequence nobody remembers declaring —
 * is exactly the noise this exists to remove.
 */
interface DeclaresCodeSequences
{
    /**
     * @return list<string> prefixes as passed to {@see CodeGenerator::generate()}, not
     *                      sequence names — the generator owns the naming
     */
    public function codeSequencePrefixes(): array;
}
