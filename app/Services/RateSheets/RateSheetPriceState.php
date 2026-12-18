<?php

namespace App\Services\RateSheets;

/**
 * Esito in costruzione di un prezzo da listino: motivi per cui la camera
 * è su richiesta (prezzo o condizioni da confermare, release superato).
 */
final class RateSheetPriceState
{
    /** @var list<string> */
    private array $reasons = [];

    public function onRequest(string $reason): void
    {
        if (! in_array($reason, $this->reasons, true)) {
            $this->reasons[] = $reason;
        }
    }

    public function status(): string
    {
        return $this->reasons === [] ? RateSheetPricer::AVAILABLE : RateSheetPricer::ON_REQUEST;
    }

    /** @return list<string> */
    public function reasons(): array
    {
        return $this->reasons;
    }
}
