<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Robertogallea\CodiceFiscale\CodiceFiscale;
use Robertogallea\CodiceFiscale\Contracts\BirthPlace;
use Robertogallea\CodiceFiscale\Contracts\BirthPlaceRepository;
use Robertogallea\CodiceFiscale\Data\BirthPlaceCode;
use Robertogallea\CodiceFiscale\Data\DomesticBirthPlace;
use Robertogallea\CodiceFiscale\Data\Person;
use Robertogallea\CodiceFiscale\Enums\Gender;
use Robertogallea\CodiceFiscale\Generation\Generator;
use Throwable;

/**
 * Codice fiscale calcolato da nome, cognome, data e luogo di nascita, sesso.
 * Comuni e stati esteri vengono dai dati ufficiali scaricati con
 * `php artisan codice-fiscale:update-places` (database SQLite dedicato).
 */
class TaxCodes
{
    public function __construct(private BirthPlaceRepository $places) {}

    /**
     * Comuni italiani attivi e stati esteri il cui nome contiene $search;
     * prima le corrispondenze esatte, poi quelle che iniziano per $search.
     *
     * @return list<array{code: string, name: string, province: ?string, type: string}>
     */
    public function searchPlaces(string $search, int $limit = 15): array
    {
        $needle = mb_strtoupper(trim($search));

        return collect($this->places->search($needle, new \DateTimeImmutable, 60))
            ->map(fn (BirthPlace $place) => [
                'code' => $place->code()->value(),
                'name' => $place->name(),
                'province' => $place instanceof DomesticBirthPlace ? $place->province() : null,
                'type' => $place instanceof DomesticBirthPlace ? 'municipality' : 'country',
            ])
            ->unique('code')
            ->sortBy(fn (array $place) => [$place['name'] === $needle ? 0 : (str_starts_with($place['name'], $needle) ? 1 : 2), $place['name']])
            ->take($limit)
            ->values()
            ->all();
    }

    public function placeName(string $code): ?string
    {
        try {
            $place = $this->places->find(BirthPlaceCode::from(mb_strtoupper($code)));
        } catch (Throwable) {
            return null;
        }

        return $place ? $place->name().($place instanceof DomesticBirthPlace ? " ({$place->province()})" : '') : null;
    }

    /** Codice calcolato, oppure null se un dato manca o il luogo non esiste. */
    public function generate(?string $firstName, ?string $lastName, ?string $birthDate, ?string $gender, ?string $birthPlaceCode): ?string
    {
        if (blank($firstName) || blank($lastName) || blank($birthDate) || blank($gender) || blank($birthPlaceCode)) {
            return null;
        }

        try {
            return (new Generator)->generate(new Person(
                firstName: $firstName,
                lastName: $lastName,
                birthDate: CarbonImmutable::parse($birthDate)->toDateTimeImmutable(),
                birthPlace: BirthPlaceCode::from(mb_strtoupper($birthPlaceCode)),
                gender: Gender::from($gender),
            ))->value();
        } catch (Throwable) {
            return null;
        }
    }

    /** Controllo di forma del codice (lunghezza, caratteri, struttura). */
    public function isWellFormed(string $code): bool
    {
        return CodiceFiscale::tryFrom(mb_strtoupper(trim($code))) !== null;
    }
}
