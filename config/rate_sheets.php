<?php

/*
 * Regole commerciali PROVVISORIE per vendere i listini hotel importati.
 * Alla pubblicazione vengono copiate nel listino (colonna "rules"), dove si
 * possono correggere per singolo hotel. Vanno confermate con il fornitore
 * prima della vendita reale.
 */
return [
    'default_rules' => [
        'provisional' => true,

        // Età al check-in da cui l'ospite paga come adulto in hotel.
        'adult_from_age' => 13,

        // Bambini ordinati dal maggiore al minore: per ogni posizione, la
        // colonna CHD del listino da usare in base all'età. Posizioni o età
        // non coperte = su richiesta.
        'children' => [
            1 => [['column' => 'chd1', 'min_age' => 0, 'max_age' => 12]],
            2 => [
                ['column' => 'chd2', 'min_age' => 0, 'max_age' => 6],
                ['column' => 'chd3', 'min_age' => 7, 'max_age' => 12],
            ],
        ],

        // Cene/supplementi: età per la quota bambino; sotto il minimo serve
        // conferma (nessuna regola esplicita nel listino).
        'supplement_child_ages' => ['min' => 6, 'max' => 12],

        // Release: giorni prima del check-in, presi dalla fascia d'arrivo.
        'release_reference' => 'check_in',

        // Penali: gratis prima del release, N notti durante il release,
        // intero soggiorno il giorno d'arrivo / no-show.
        'cancellation' => ['release_penalty_nights' => 2],
    ],
];
