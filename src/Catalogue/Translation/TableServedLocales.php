<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

final class TableServedLocales implements ServedLocales, ResetInterface
{
    /** @var array<string, Locale>|null */
    private ?array $locales = null;

    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    /**
     * The locale table is tiny and changes almost never, so it is loaded once per request
     * rather than queried per product — resolving a page of 60 products otherwise costs 60
     * identical lookups.
     *
     * What scopes it to the request is `reset()`, not the absence of a `static`: the
     * container hands out one shared instance, which under worker mode lives as long as the
     * worker. An entry missing from a stale table loses its parent hop silently rather than
     * erroring, so the stale answer is a well-formed translation in the wrong language.
     *
     * @return array<string, Locale>
     */
    public function all(): array
    {
        if ($this->locales === null) {
            $this->locales = [];

            foreach ($this->entityManager->getRepository(Locale::class)->findAll() as $locale) {
                $this->locales[$locale->getCode()] = $locale;
            }
        }

        return $this->locales;
    }

    /** @return list<string> */
    public function codes(): array
    {
        return \array_keys($this->all());
    }

    public function reset(): void
    {
        $this->locales = null;
    }
}
