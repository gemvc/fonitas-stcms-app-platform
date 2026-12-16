<?php
declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

final readonly class Catalogue
{
    /** @param list<Offer> $offers */
    public function __construct(public BoundApplication $application, public array $offers) {}

    public function find(string $id): ?Offer
    {
        foreach ($this->offers as $offer) {
            if ($offer->id === $id) {
                return $offer;
            }
        }
        return null;
    }
}
