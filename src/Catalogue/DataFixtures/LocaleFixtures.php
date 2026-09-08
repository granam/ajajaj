<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\DataFixtures;

use Ajajaj\Catalogue\Entity\Locale;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * The locale tree, including markets we do not serve yet.
 *
 * Slovak and Austrian German are here precisely because nothing is translated into them:
 * they make the fallback chain visible in development, which is the only way anyone
 * notices it is wrong before a customer does.
 */
final class LocaleFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $polish = new Locale('pl');
        $manager->persist($polish);

        $german = new Locale('de');
        $manager->persist($german);
        $manager->persist(new Locale('de-AT', parent: $german));

        // The shop default is persisted last on purpose. `findAll()` imposes no order, so a
        // negotiation that answered an unmatched header with whichever row came back first
        // would look right against a table that happens to start with the default — and
        // would serve the whole anonymous catalogue in another language after a re-seed.
        $czech = new Locale('cs', default: true);
        $manager->persist($czech);

        // Slovak falls back to Czech: close enough that Czech text is acceptable, which
        // is the whole reason the parent chain exists.
        $manager->persist(new Locale('sk', parent: $czech));

        $manager->flush();
    }
}
