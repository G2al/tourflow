# Solo Land da listino hotel — integrazione frontend

Documento per l'agente che sviluppa il frontend Next.js. Descrive **solo ciò che il backend TourFlow fa oggi**. **Aggiornato il 18/12/2026**: le novità (preventivo con l'età, `GET /stays/rules`, camere escluse con il motivo, combinazioni ammesse, filtri, nomi dei supplementi) sono riassunte in §9. Gli esempi JSON sono risposte reali ottenute in un ambiente di test isolato: listino El Palacio importato e pubblicato, data di sistema simulata **15/12/2026 10:00**. Gli ID (`packageId: 8`, `roomTypeId: 10…14`, `hotel.id: 4`) valgono solo in quell'ambiente: **non vanno mai scritti nel codice**.

## 0. Regole generali

| Voce | Valore |
|---|---|
| Base URL | `{API_URL}/api/v1` (es. `https://admin.queentravel.it/api/v1`) |
| Formato | JSON. Le risposte hanno chiavi **camelCase**; i body delle richieste usano chiavi **snake_case** (`check_in`, `room_type_id`, …). |
| Date | Stringhe `YYYY-MM-DD`. I timestamp (`optionExpiresAt`, …) sono ISO-8601 in UTC. |
| Importi | **Euro** come `number` decimale, **non centesimi**: `574` = 574,00 €. Se l'importo è intero, il JSON non ha decimali (`721`, non `721.0`). Arrotondamento a 2 decimali. |
| Valuta | Sempre `"EUR"` (campo `currency`). |
| Autenticazione | Le rotte pubbliche funzionano senza login. Un'agenzia può aggiungere `Authorization: Bearer {token}` (da `POST /auth/login`): le pratiche diventano dell'agenzia e la risposta include la fee. Le pratiche di un cliente privato si leggono con `?token={accessToken}` oppure con l'header `X-Booking-Token`. |
| Errori di validazione | HTTP **422** con body `{ "message": string, "errors": { "<campo>": [string] } }`. I messaggi sono in italiano, pronti da mostrare. |
| Pratica inesistente o token errato | HTTP **404**. |
| Rate limit | HTTP **429** `{ "message": "Too Many Attempts." }` con header `Retry-After`. Contatori separati per gruppo, per utente autenticato o per IP: login 10/min, `stays/search` 60/min, `cart/quote` 120/min, `bookings` + `option`/`confirm`/`cancel` 10/min (§8.1). |

### Glossario degli importi

| Campo | Riferito a |
|---|---|
| `nights[].amounts[...]` | una persona, **una notte** |
| `nights[].total` | la camera (tutti gli occupanti), una notte |
| `adultsTotal` / `childrenTotal` | la camera, **tutto il soggiorno**, solo la quota alberghiera degli adulti o dei bambini |
| `supplementsTotal` | la camera, tutto il soggiorno: supplementi obbligatori più quelli facoltativi **selezionati** |
| `mandatorySupplements[].perPerson[...]` | una persona, una volta per tutto il soggiorno |
| `mandatorySupplements[].total` | il supplemento per tutti gli occupanti della camera |
| `total` (opzione di camera) | **la camera per tutto il soggiorno**: adulti + bambini + supplementi obbligatori (+ facoltativi selezionati) |
| `data[].total` (ricerca, hotel) | somma della camera **disponibile più economica** per ogni camera richiesta. È un "prezzo da", non un carrello (vedi §2.4). |
| `items[].total` (carrello) | il prodotto per tutto il soggiorno, tutte le camere |
| `totals.total` (carrello / pratica) | l'intera pratica: prodotti + assicurazioni + blocca prezzo |

---

## 1. Ricerca dalla homepage

### 1.1 Endpoint

```
GET /api/v1/stays/search
```

La ricerca è pubblica, non salva nulla e non impegna disponibilità.

### 1.2 Parametri (query string)

| Parametro | Obbligatorio | Tipo / formato | Regole |
|---|---|---|---|
| `destination` | no | **slug** della destinazione (es. `hurghada`) | Non si può usare l'ID. Senza questo parametro la ricerca copre tutte le destinazioni. Gli slug vengono da `GET /api/v1/destinations` o da `GET /api/v1/packages/filters` (`data.destinations[].slug`). Uno slug inesistente restituisce `data: []` e nessun errore. |
| `check_in` | sì | `YYYY-MM-DD` | Deve essere dopo oggi (`after:today`). |
| `check_out` | sì | `YYYY-MM-DD` | Deve essere dopo `check_in` e al massimo **30 notti** dopo il check-in. |
| `rooms` | sì | array | Da 1 a **4** camere. |
| `rooms[i][adults]` | sì | intero | Da 1 a 4. Attenzione: il listino prezza solo **1, 2 o 3 adulti**. Con 4 adulti la camera non restituisce opzioni (lista vuota). |
| `rooms[i][children][]` | no | intero (età **al check-in**, 0–99) **oppure** data di nascita `YYYY-MM-DD` | Massimo 4 bambini per camera. Si possono mescolare età e date. Con una data, l'età è calcolata al check-in. |
| `stars` | no | intero 1–5 | Stelle **minime** dell'hotel. Un hotel senza stelle compilate viene escluso quando il filtro è presente. |
| `search` | no | stringa, max 100 | Parte del nome dell'hotel (non distingue maiuscole). |

Il backend non distingue bambini e adulti in base a chi li inserisce: un "bambino" di **13 anni o più** viene trattato come adulto dalle regole del listino (§4.4). Il frontend deve quindi chiedere **adulti = 18+** e **le età reali di tutti i minori (0–17)**, senza riclassificarli: ogni hotel applica le proprie regole (`rules.adultFromAge`). Limiti e date prenotabili si leggono prima da `GET /stays/rules` (§9.2).

### 1.3 Serializzazione degli array (formato PHP/Laravel)

```
/api/v1/stays/search
  ?destination=hurghada
  &check_in=2027-01-10
  &check_out=2027-01-17
  &rooms[0][adults]=2
  &rooms[0][children][]=10
  &rooms[0][children][]=2018-06-01
  &rooms[1][adults]=1
```

In un URL reale le parentesi vanno codificate (`rooms%5B0%5D%5Badults%5D=2`). In JS si può usare `qs.stringify(params, { arrayFormat: 'brackets', encode: true })`, oppure costruire le chiavi a mano con `URLSearchParams.append('rooms[0][children][]', '10')`. **Non usare** il formato `rooms=...&rooms=...` né JSON nella query.

### 1.4 Errori di validazione (risposta reale)

Richiesta: `check_out` a 59 notti, `adults=5`, `children=["x"]`:

```json
{
  "message": "Il campo check out deve essere una data uguale o precedente a 2027-02-09. (and 2 more errors)",
  "errors": {
    "check_out": ["Il campo check out deve essere una data uguale o precedente a 2027-02-09."],
    "rooms.0.adults": ["Il campo rooms.0.adults non può essere maggiore di 4."],
    "rooms.0.children.0": ["Il formato del campo rooms.0.children.0 non è valido."]
  }
}
```

---

## 2. Risposta della ricerca

### 2.1 Esempio reale (2 adulti + bambini di 10 e 8 anni, 10–17/01/2027)

Per brevità è mostrata una sola opzione e `nights` è abbreviato. La risposta reale ha 4 opzioni (Elite esclusa perché non accetta 2 adulti + 2 bambini) e 7 notti.

```json
{
  "data": [
    {
      "hotel": { "id": 4, "name": "Sunny Days El Palacio Resort & Spa", "slug": "sunny-days-el-palacio-resort-spa", "stars": null },
      "destination": { "name": "Hurghada", "slug": "hurghada" },
      "packageId": 8,
      "packageSlug": "zvJFQv9G",
      "rateSheetId": 1,
      "board": "ALL INCLUSIVE",
      "currency": "EUR",
      "rooms": [
        {
          "index": 0,
          "adults": 2,
          "childrenAges": [10, 8],
          "options": [
            {
              "rateSheetId": 1,
              "rateSheetRoomId": 1,
              "roomTypeId": 10,
              "roomType": "Standard Room Lagoon - pool view",
              "name": "Standard Room Lagoon - pool view",
              "board": "ALL INCLUSIVE",
              "currency": "EUR",
              "adults": 2,
              "childrenAges": [10, 8],
              "status": "available",
              "reasons": [],
              "availableRooms": 7,
              "nights": [
                { "date": "2027-01-10", "bandId": 3, "season": null, "amounts": [41, 41, 0, 21], "total": 103 }
              ],
              "adultsTotal": 574,
              "childrenTotal": 147,
              "supplementsTotal": 0,
              "mandatorySupplements": [],
              "optionalSupplements": [],
              "total": 721,
              "releaseDate": "2026-12-31",
              "cancellation": [
                { "from": null, "to": "2026-12-30", "label": "Cancellazione gratuita", "penalty": 0, "manualReview": false },
                { "from": "2026-12-31", "to": "2027-01-09", "label": "Penale 2 notti", "penalty": 206, "manualReview": false },
                { "from": "2027-01-10", "to": null, "label": "Giorno di arrivo o no-show: intero soggiorno", "penalty": 721, "manualReview": false }
              ]
            }
          ]
        }
      ],
      "status": "available",
      "reasons": [],
      "total": 721
    }
  ],
  "meta": { "checkIn": "2027-01-10", "checkOut": "2027-01-17", "nights": 7 }
}
```

Le altre opzioni della stessa ricerca (dalla risposta reale):

| roomTypeId | name | status | total | availableRooms |
|---|---|---|---|---|
| 10 | Standard Room Lagoon - pool view | available | 721 | 7 |
| 11 | Standard Room Sea View | available | 770 | 1 |
| 13 | Deluxe Room Sea View | available | 770 | 1 |
| 12 | Deluxe Room Lagoon /Pool view | available | 805 | 1 |

### 2.2 Campi: hotel (`data[]`)

| Campo | Tipo | Note |
|---|---|---|
| `hotel.id` | int | |
| `hotel.name` | string | |
| `hotel.slug` | string | |
| `hotel.stars` | int\|null | null se non compilato nel pannello |
| `destination.name`, `destination.slug` | string | |
| `packageId` | int | **Serve al carrello** (`items[].package_id`). |
| `packageSlug` | string | Serve al dettaglio (`GET /packages/{slug}`). Oggi è un codice casuale (es. `zvJFQv9G`), vedi §8.6. |
| `rateSheetId` | int | Listino usato; informativo. |
| `board` | string | Trattamento come stampato nel listino (es. `"ALL INCLUSIVE"`). |
| `currency` | string | `"EUR"` |
| `rooms` | array | Una voce per ogni camera richiesta, nello stesso ordine di `rooms[i]`. **Vuoto** se l'hotel non è vendibile (`status: unavailable` per motivi commerciali). |
| `status` | `"available"` \| `"on_request"` \| `"unavailable"` | Stato complessivo (§2.4). |
| `reasons` | string[] | Motivi a livello di hotel (listino non vendibile, nessuna camera compatibile). |
| `total` | number\|null | §2.4 |

`data` è ordinato per `sort_order` del pacchetto. **Non** è ordinato per prezzo: per ordinare per prezzo bisogna farlo lato frontend usando `total`.

### 2.3 Campi: opzione di camera (`data[].rooms[].options[]`)

Le opzioni sono ordinate per stato (`available`, poi `on_request`, poi `unavailable`) e, a parità di stato, per `total` crescente. **Tutte le camere attive compaiono**: quelle incompatibili con l'occupazione hanno `status: "unavailable"`, `reasonCode: "occupancy"`, `total: null` e un motivo leggibile (es. "Questa camera ospita 1 adulto + fino a 1 bambino, 2 adulti (adulti da 13 anni)."). Per queste mancano `nights`, i totali parziali, i supplementi, `releaseDate` e `cancellation`.

| Campo | Tipo | Note |
|---|---|---|
| `roomTypeId` | int | **ID da usare nel carrello** (`rooms[].room_type_id`). |
| `name` / `roomType` | string | Nome della camera (uguale in entrambi i campi). |
| `rateSheetRoomId`, `rateSheetId` | int | Informativi. |
| `board`, `currency` | string | |
| `adults` | int | Adulti **secondo il listino** (età ≥ 13). |
| `childrenAges` | int[] | Età dei bambini (< 13) in ordine **decrescente**. È l'ordine con cui si applicano le regole 1° e 2° bambino. |
| `status` | string | Stato della camera (§3). |
| `reasonCode` | string \| null | `"occupancy"` = combinazione di ospiti non ammessa dalla camera; `"coverage"` = notte non coperta dal listino; `null` negli altri casi. |
| `reasons` | string[] | Motivi in italiano, mostrabili all'utente. Vuoto se `available`. |
| `occupancies` | string[] | Combinazioni ammesse dalla camera, con età **del listino**: `"2A+1C"` = 2 adulti (≥ `adultFromAge`) + 1 bambino. |
| `availableRooms` | int | Camere libere **per tutte le notti** del soggiorno (minimo tra le notti) per questa tipologia. Non tiene conto di più camere dello stesso tipo nella stessa ricerca. |
| `nights[]` | array | Una voce per notte: `date`, `bandId`, `season` (es. `"Summer"` o null), `amounts` (importo di **ogni occupante** per quella notte), `total` (camera, notte). |
| `nights[].amounts` | array **o oggetto** | Chiave = posizione dell'occupante nella richiesta: prima gli adulti (0, 1, …), poi i bambini nell'ordine inviato. Se i bambini sono inviati in ordine crescente di età, il JSON può diventare un oggetto `{"0":41,"1":41,"3":21,"2":0}`. Leggerlo come mappa, non come lista. |
| `adultsTotal`, `childrenTotal`, `supplementsTotal`, `total` | number | Vedi glossario. `total = adultsTotal + childrenTotal + supplementsTotal`. |
| `mandatorySupplements[]` | array | `{ date, label, labelEn, originalLabel, perPerson, total }`. Già inclusi in `total`. `label` è il nome scelto dall'operatore (o quello del listino), `labelEn` il nome inglese o `null`, `originalLabel` il testo del PDF. |
| `optionalSupplements[]` | array | `{ date, label, labelEn, originalLabel, perPerson, total, selected }`. Nella ricerca `selected` è sempre `false` e non sono inclusi in `total`. |
| `releaseDate` | `YYYY-MM-DD` | Da questa data inclusa la camera è su richiesta. |
| `cancellation[]` | array | Penali: `{ from, to, label, penalty, manualReview }` (§2.5). |

**Immagini:** la ricerca **non restituisce immagini** né dell'hotel né delle camere, e nemmeno descrizioni o servizi. Si ottengono solo con `GET /api/v1/packages/{packageSlug}` → `data.hotel.images`, `data.gallery`, `data.image` (§4.1). Per l'hotel importato oggi sono vuote finché non vengono caricate dal pannello.

### 2.4 Stato e totale a livello di hotel

- `status = available`: per **ogni** camera richiesta esiste almeno un'opzione `available`.
- `status = on_request`: non è disponibile, ma ogni camera richiesta ha almeno un'opzione `available` o `on_request`.
- `status = unavailable`: listino non vendibile, oppure almeno una camera richiesta non ha opzioni utilizzabili.
- `rules` (oggetto, a livello di hotel): regole d'età del listino, uguali a quelle di `GET /stays/rules` (§9.2).
- `total`: somma, per ogni camera richiesta, dell'opzione **`available` più economica**. È **`null`** se anche una sola camera richiesta non ha opzioni `available`, quindi anche quando l'hotel è `on_request`.

Esempio reale, Natale (22–26/12/2026, 2 adulti, release superato): `status: "on_request"`, `total: null`, mentre ogni opzione ha il suo `total` (Standard Lagoon 500).

### 2.5 Penali (`cancellation`)

Sono tre fasce, sempre in quest'ordine:

1. `from: null` → `to`: cancellazione gratuita, `penalty: 0`.
2. `from` = `releaseDate` → `to` = giorno prima del check-in: penale di N notti (oggi N = 2). `penalty` è la somma delle prime N notti della camera.
3. `from` = check-in → `to: null`: arrivo o no-show, `penalty` = quota alberghiera dell'intero soggiorno (supplementi esclusi).

Se `penalty` è `null` oppure `manualReview` è `true`, l'importo **non è determinabile in automatico**. Succede con soggiorni più corti di N notti, prime notti a prezzi diversi o presenza di supplementi (cene). Il frontend deve mostrare "Penale da verificare con l'operatore". Se lo stesso giorno cade già dopo il release, la fascia 1 ha `to` nel passato: non va mostrata.

Le penali sono **solo informative**. Il backend non le addebita: l'annullamento online di pratiche confermate non è consentito (§6.6).

---

## 3. Stati commerciali

Gli stessi tre valori compaiono in ricerca (`options[].status`, `data[].status`), nel carrello (`status`, `items[].status`) e nelle camere del carrello (`items[].rooms[].status`).

| Stato | Significato | CTA consentite | Bloccate |
|---|---|---|---|
| `available` | Prezzo completo e camera libera per tutte le notti, prima del release, listino in vendita. | "Prenota" / "Opziona" / "Salva preventivo". | — |
| `on_request` | Prezzo calcolabile ma da confermare: **release superato**, tariffa `N/A` o mancante nel listino (es. Elite con bambino), bambino senza regola (3° bambino, bambino < 6 anni con cena). Il motivo è in `reasons` (ricerca) o in `availabilityProblems` (carrello). | **Solo "Richiedi preventivo / disponibilità"** = salvare una pratica con `action: "quote"` (§6.1). | `option` e `confirm` → 422. |
| `unavailable` | Camera senza disponibilità in almeno una notte, notte non coperta dal listino, oppure (solo hotel in ricerca) listino non pubblicato o fuori finestra di vendita o soggiorno. | Nessuna su quella camera: proporre altre date o camere. | In ricerca non c'è nulla da cliccare. Nel carrello il preventivo si può ancora salvare (vedi sotto), opzione e conferma → 422. |

Come si comporta il backend:
- **Ricerca**: non blocca mai, restituisce stato e motivo.
- **`POST /cart/quote`**: con `on_request` e con `unavailable` per disponibilità risponde **200** con `status` e `availabilityProblems`. Risponde invece **422** (nessun prezzo) se il listino non è vendibile (non pubblicato, fuori vendita, soggiorno fuori listino), se l'occupazione non è prevista dal listino o se la camera non appartiene al pacchetto.
- **`POST /bookings` con `action: "quote"`**: segue le stesse regole del carrello. Salva **anche** se la camera è `on_request` o `unavailable` per disponibilità. Non impegna camere.
- **`action: "option"` / `"confirm"`** (e `POST /bookings/{code}/option|confirm`): ricalcolano tutto. Se lo stato non è `available` rispondono 422 con il motivo.

### 3.1 Richiesta su disponibilità con release superato

Non esiste un endpoint dedicato di "richiesta". Il flusso implementato è questo:

1. Ricerca o carrello mostrano `on_request` con il motivo `"Release superato (… dal DD/MM/YYYY): disponibilità su richiesta."`.
2. La CTA "Richiedi disponibilità" invia `POST /api/v1/bookings` con `action: "quote"` (payload completo in §6.1). `terms_accepted` non serve.
3. La risposta 201 contiene la pratica `status: "quote"` con il codice. Il cliente riceve per email il preventivo PDF, con la nota che alcune camere sono su richiesta e verrà ricontattato.
4. L'operatore riceve un'email "Richiesta su disponibilità {codice} - {cliente}" con i motivi (es. release superato), vede la pratica nel pannello (Pratiche, stato Preventivo) e risponde fuori dal sistema.

**Nota**: l'email all'operatore parte solo per i preventivi che contengono camere `on_request` (i preventivi normali non la generano). Nella pratica non c'è un flag "su richiesta": il motivo resta in `items[].breakdown.rooms[].reasons` e `status`. Il campo `notes` resta utile per richieste del cliente.

---

## 4. Dettaglio hotel e selezione camere

### 4.1 Dettaglio

```
GET /api/v1/packages/{packageSlug}
```

Prende `packageSlug` dal risultato di ricerca. La risposta reale è abbreviata qui; tutti i campi standard del pacchetto restano invariati.

```json
{
  "data": {
    "id": 8,
    "slug": "zvJFQv9G",
    "title": "Soggiorno a Hurghada · Sunny Days El Palacio Resort & Spa",
    "typeKey": "hotel_only",
    "bookingModes": ["hotel_only"],
    "board": "ALL INCLUSIVE",
    "price": 41,
    "pricePerNight": 41,
    "priceBasis": "per_night",
    "validFrom": "2026-12-01",
    "validTo": "2027-10-31",
    "image": null,
    "gallery": [],
    "hotel": {
      "id": 4, "name": "Sunny Days El Palacio Resort & Spa", "slug": "sunny-days-el-palacio-resort-spa",
      "stars": null, "address": null, "description": null, "amenities": [], "images": [],
      "roomTypes": [
        { "id": 10, "name": "Standard Room Lagoon - pool view", "description": null, "maxOccupancy": 3, "supplementPerNight": 0 }
      ]
    },
    "pricing": "rate_sheet",
    "transfer": { "included": true, "price": null },
    "registrationFee": 0,
    "ageRanges": { "infant": { "min": 0, "max": 1 }, "child": { "min": 2, "max": 17 }, "adult": { "min": 18, "max": null } },
    "cancellationPolicy": "Booking Date → Before Release Days: Free Cancelation\nDuring Release Period: Two nights charges as cancelation Fees on same booked meal plan\nNo Show or same arrival date cancelation: Full Stay charges on same booked meal plan",
    "periods": []
  }
}
```

### 4.2 `pricing: "rate_sheet"` e pacchetti manuali

| | `pricing: "periods"` (manuale) | `pricing: "rate_sheet"` (listino) |
|---|---|---|
| Fonte prezzi | `periods[]` (quota base + supplementi camera) | listino hotel; `periods` è sempre `[]` |
| Prezzo mostrabile | calcolabile da `periods` | **solo dal backend**: ricerca o `cart/quote`. Non calcolarlo dai campi del dettaglio. |
| `price` / `pricePerNight` | prezzo minimo per periodo | quota **DBL a persona a notte** più bassa del listino (es. 41): solo un "da" |
| `roomTypes[].supplementPerNight` | supplemento reale | sempre 0: **non significativo** |
| `roomTypes[].maxOccupancy` | limite reale | capacità stampata (3), ma il listino ammette ad esempio 2 adulti + 2 bambini: **non usarlo per validare**, usa le `options` della ricerca |
| Occupazioni ammesse | fino a `maxOccupancy` | combinazioni del listino (es. Standard/Deluxe: 1A, 1A+1C, 1A+2C, 2A, 2A+1C, 2A+2C, 3A; Elite: 1A, 2A, 1A+1C solo su richiesta). Le camere incompatibili spariscono dalla ricerca; nel carrello → 422. |
| `ageRanges` | categorie usate dal prezzo | servono **solo** a voli e assicurazioni. In hotel valgono le età del listino (§4.4). |
| `months`, `period` | dai periodi | vuoti (`[]`, `null`) |
| `transfer.included` | reale | `true` per un default del database, **non significativo** per il Solo Land (§8.7) |
| `cancellationPolicy` | testo libero | testo originale del listino; le penali calcolate stanno in `cancellation[]` |

### 4.3 Dalla ricerca al carrello: dati da mantenere

Il frontend deve conservare tra le pagine (URL o stato) i parametri della ricerca:

```
check_in, check_out,
rooms[i] = { adults, children: [età o data] },
per ogni camera i la scelta: roomTypeId (da options[].roomTypeId),
packageId, packageSlug.
```

Il dettaglio (`GET /packages/{slug}`) **non accetta** date o occupanti e non restituisce prezzi per le date. Per mostrare prezzi nel dettaglio bisogna richiamare `GET /stays/search` con gli stessi parametri (ed eventualmente lo stesso `destination`) e filtrare per `packageId`.

### 4.4 Età e regole bambini (provvisorie, servite dal backend)

Il carrello lavora con le **date di nascita** dei passeggeri **oppure, solo in `cart/quote`, con l'età** (§9.1); l'età si calcola al **check-in**. Le regole stanno in `items[].rooms[].rules` della risposta del carrello:

```json
{
  "provisional": true,
  "adultFromAge": 13,
  "children": {
    "1": [{ "column": "chd1", "minAge": 0, "maxAge": 12 }],
    "2": [{ "column": "chd2", "minAge": 0, "maxAge": 6 }, { "column": "chd3", "minAge": 7, "maxAge": 12 }]
  },
  "supplementChildAges": { "min": 6, "max": 12 },
  "releaseReference": "check_in",
  "cancellation": { "releasePenaltyNights": 2 }
}
```

Come si leggono, per camera:
- Da 13 anni l'ospite paga come adulto. Con 1 adulto si usa la quota SGL, con 2 adulti DBL × 2, con 3 adulti TPL × 3.
- I bambini sono ordinati dal più grande. Il 1° bambino fino a 12 anni usa la colonna CHD1 (FREE nel listino El Palacio). Il 2° bambino fino a 6 anni usa CHD2 (FREE), da 7 a 12 anni CHD3 (es. 21 €/notte).
- Un 3° bambino non ha regola: la camera diventa `on_request`.
- Le cene costano la quota adulto sopra i 12 anni e la quota bambino da 6 a 12. Per un bambino sotto i 6 anni la camera diventa `on_request`.

Il flag `provisional: true` indica regole commerciali non ancora confermate dall'hotel. Il frontend può mostrare un avviso, ma non deve applicare le regole da sé.

### 4.5 Più camere e associazione dei passeggeri

- La ricerca prezza ogni camera **indipendentemente**.
- Nel carrello c'è **un solo item** per hotel e date, con `rooms[]`. Ogni camera indica `room_type_id` e `passengers`: la lista degli **indici** dell'array `passengers` della richiesta (base 0).
- Ogni passeggero deve stare in esattamente una camera. Se un passeggero non è assegnato, oppure è assegnato due volte, la risposta è 422.
- Ogni camera deve avere almeno un passeggero **adulto secondo le categorie generali** (18+ con le impostazioni attuali).
- È possibile chiedere più camere dello stesso `room_type_id`: la disponibilità per notte viene controllata sommando le richieste.

Esempio reale (2 camere: [adulto + bambino 10 anni] Lagoon, [adulto + bambino 8 anni] Sea View):

```json
"rooms": [
  { "room_type_id": 10, "passengers": [0, 2] },
  { "room_type_id": 11, "passengers": [1, 3] }
]
```

Risultato: camera 0 = 462 (SGL 66 × 7 + 1° bambino FREE), camera 1 = 497 (SGL 71 × 7 + 1° bambino FREE), `items[0].total = 959`. Nella risposta, `rooms[].occupants` è un **oggetto** indicizzato per posizione del passeggero: `{"0":{"age":47,"rate":"sgl"},"2":{"age":10,"rate":"chd1","childPosition":1}}`.

---

## 5. Carrello e preventivo

```
POST /api/v1/cart/quote
```

Calcola prezzo e disponibilità senza salvare nulla. Va richiamato a ogni modifica: date, camere, passeggeri, supplementi, assicurazioni, blocca prezzo. Auth Bearer agenzia facoltativa.

### 5.1 Payload

```json
{
  "passengers": [
    { "birth_date": "1980-01-01" },
    { "birth_date": "1982-05-10" },
    { "birth_date": "2016-06-01" },
    { "birth_date": "2018-06-01" }
  ],
  "items": [
    {
      "package_id": 8,
      "mode": "hotel_only",
      "check_in": "2027-01-10",
      "check_out": "2027-01-17",
      "optional_supplements": [],
      "rooms": [ { "room_type_id": 10, "passengers": [0, 1, 2, 3] } ]
    }
  ],
  "insurance_ids": [],
  "price_lock": false
}
```

| Campo | Regole |
|---|---|
| `passengers[]` | Da 1 a 16. Per ogni passeggero **`birth_date`** (`YYYY-MM-DD`, non nel futuro) **oppure `age`** (intero 0–120, età al check-in). In `POST /bookings` serve sempre `birth_date` e `age` è vietato (§9.1). Nome, cognome, sesso e documenti sono facoltativi qui. |
| `items[]` | Da 1 a 10. Per il Solo Land: `mode: "hotel_only"` (l'unica modalità del pacchetto; `flight_hotel` → 422). |
| `items[].check_in` / `check_out` | `YYYY-MM-DD`, check-in dopo oggi. |
| `items[].rooms[]` | Da 1 a 4 camere; `passengers` contiene da 1 a 4 indici. |
| `items[].optional_supplements[]` | Date `YYYY-MM-DD` dei supplementi facoltativi scelti (valori presi da `optionalSupplements[].date`). Valgono per **tutti** gli occupanti di **tutte** le camere dell'item. Una data che non corrisponde a nessun supplemento viene ignorata. |
| `insurance_ids[]` | ID da `GET /api/v1/insurances`, a persona (infant esclusi). |
| `price_lock` | `true` aggiunge il costo "blocca prezzo" (oggi 49 €, `GET /api/v1/settings` → `data.price_lock_amount`) e congela il prezzo della pratica nei passaggi successivi. |

### 5.2 Risposta reale (2 adulti + bambini di 10 e 8 anni)

`nights` è troncato a una notte e `rules` è riportato in §4.4.

```json
{
  "data": {
    "currency": "EUR",
    "passengers": [
      { "position": 0, "birthDate": "1980-01-01", "age": 47, "ageCategory": "adult" },
      { "position": 1, "birthDate": "1982-05-10", "age": 44, "ageCategory": "adult" },
      { "position": 2, "birthDate": "2016-06-01", "age": 10, "ageCategory": "child" },
      { "position": 3, "birthDate": "2018-06-01", "age": 8, "ageCategory": "child" }
    ],
    "items": [
      {
        "index": 0, "packageId": 8, "packageSlug": "zvJFQv9G",
        "title": "Soggiorno a Hurghada · Sunny Days El Palacio Resort & Spa",
        "type": "stay", "mode": "hotel_only",
        "startDate": "2027-01-10", "endDate": "2027-01-17", "nights": 7,
        "hotel": { "id": 4, "name": "Sunny Days El Palacio Resort & Spa" },
        "flight": null,
        "rateSheetId": 1,
        "rooms": [
          {
            "index": 0, "roomTypeId": 10, "roomType": "Standard Room Lagoon - pool view",
            "rateSheetId": 1, "rateSheetRoomId": 1, "board": "ALL INCLUSIVE", "currency": "EUR",
            "adults": 2, "childrenAges": [10, 8], "passengers": [0, 1, 2, 3],
            "status": "available", "reasonCode": null, "reasons": [],
            "occupants": [
              { "age": 47, "rate": "dbl" }, { "age": 44, "rate": "dbl" },
              { "age": 10, "rate": "chd1", "childPosition": 1 }, { "age": 8, "rate": "chd3", "childPosition": 2 }
            ],
            "nights": [ { "date": "2027-01-10", "bandId": 3, "season": null, "amounts": [41, 41, 0, 21], "total": 103 } ],
            "lines": [
              { "passenger": 0, "label": "Quota adulto DBL (7 notti)", "amount": 287, "kind": "adult" },
              { "passenger": 1, "label": "Quota adulto DBL (7 notti)", "amount": 287, "kind": "adult" },
              { "passenger": 2, "label": "Quota 1° bambino (10 anni, 7 notti)", "amount": 0, "kind": "child" },
              { "passenger": 3, "label": "Quota 2° bambino (8 anni, 7 notti)", "amount": 147, "kind": "child" }
            ],
            "adultsTotal": 574, "childrenTotal": 147, "supplementsTotal": 0,
            "mandatorySupplements": [], "optionalSupplements": [],
            "total": 721,
            "releaseDate": "2026-12-31",
            "cancellation": [
              { "from": null, "to": "2026-12-30", "label": "Cancellazione gratuita", "penalty": 0, "manualReview": false },
              { "from": "2026-12-31", "to": "2027-01-09", "label": "Penale 2 notti", "penalty": 206, "manualReview": false },
              { "from": "2027-01-10", "to": null, "label": "Giorno di arrivo o no-show: intero soggiorno", "penalty": 721, "manualReview": false }
            ],
            "rules": { "...": "vedi §4.4" }
          }
        ],
        "passengers": [0, 1, 2, 3],
        "lines": [],
        "total": 721,
        "available": true,
        "status": "available"
      }
    ],
    "insurances": [],
    "priceLock": { "selected": false, "amount": 0 },
    "totals": {
      "items": 721, "insurances": 0, "priceLock": 0, "total": 721,
      "feePercent": null, "feeAmount": 0, "amountDue": 721,
      "depositPercent": 30, "depositAmount": 216.3
    },
    "available": true,
    "status": "available",
    "availabilityProblems": []
  }
}
```

Note sui campi:
- `items[].lines` contiene le voci accessorie del pacchetto (transfer o quota d'iscrizione, se configurati): oggi è vuoto.
- `rooms[].lines[]` (`kind`: `adult` | `child` | `supplement`) è il dettaglio per passeggero da mostrare nel riepilogo.
- `availabilityProblems` è un oggetto `{ "items.0.rooms.0": "motivo" }` oppure `[]` quando è vuoto. PHP serializza un array vuoto come `[]`: gestire entrambe le forme.
- `passengers[].ageCategory` è la categoria **generale** (voli e assicurazioni: infant 0–1, child 2–17, adult 18+), non quella del listino.
- `feePercent`, `feeAmount` e `amountDue` cambiano solo per le agenzie autenticate.

### 5.3 Supplementi

- **Obbligatori** (es. 31/12, 120 € adulto e 60 € bambino 6–12): inclusi automaticamente in `total`, `supplementsTotal`, `lines` e `mandatorySupplements`. Si applicano una volta per persona se la **notte** del supplemento è dentro il soggiorno (check-in ≤ data < check-out).
- **Facoltativi** (es. 06/01): compaiono in `optionalSupplements` con `selected: false`. Si aggiungono reinviando il carrello con `optional_supplements: ["2027-01-06"]`. La risposta avrà `selected: true` e il nuovo totale.

Esempio reale, 30/12/2026–07/01/2027, 2 adulti: senza cena facoltativa `total` = 1000 (hotel 760 + Capodanno 240); con `optional_supplements: ["2027-01-06"]` `total` = 1120.

### 5.4 Ricalcolo e variazioni di prezzo

- Ogni chiamata ricalcola con il listino e l'inventario del momento.
- Una pratica salvata conserva il suo snapshot (`items[].breakdown`).
- Quando una pratica passa da preventivo a opzione o conferma, il prezzo **viene ricalcolato**, a meno che sia stato scelto `price_lock: true`. Il frontend deve rileggere `totals` dalla risposta di `option` o `confirm`.

### 5.5 Errori del carrello (risposte reali)

| Caso | HTTP | Risposta |
|---|---|---|
| Release superato | 200 | `status: "on_request"`, `available: false`, `availabilityProblems: {"items.0.rooms.0": "Release superato (7 giorni prima dell'arrivo, dal 15/12/2026): disponibilità su richiesta."}`, `totals.total: 500` |
| Disponibilità insufficiente in una notte | 200 | `status: "unavailable"`, `availabilityProblems: {"items.0.rooms.0": "Camera \"Standard Room Sea View\" non disponibile per la notte del 12/01/2027."}` (prezzo comunque calcolato) |
| Occupazione non prevista (es. 3 adulti + 1 bambino) | 422 | `errors["items.0.rooms.0.passengers"]: ["Standard Room Lagoon - pool view: Occupazione non prevista dal listino per questa camera."]` |
| Listino fuori vendita | 422 | `errors["items.0.check_in"]: ["Listino fuori dal periodo di vendita (01/12/2026–20/12/2026)."]` |
| Listino ritirato | 422 | `errors["items.0.check_in"]: ["Listino non pubblicato."]` |
| Soggiorno fuori dal listino | 422 | `errors["items.0.check_in"]: ["Soggiorno fuori dal periodo del listino (01/12/2026–31/10/2027)."]` |
| Camera non del pacchetto | 422 | `errors["items.0.rooms.0.room_type_id"]: ["Tipologia di camera non disponibile."]` |
| Modalità errata | 422 | `errors["items.0.mode"]: ["Modalità di prenotazione non disponibile per questo pacchetto."]` |

---

## 6. Prenotazione e ciclo di vita

Stati della pratica (`status`): `quote` → `option` → `confirmed` (cliente) oppure `proforma_sent` → `proforma_viewed` (agenzia) → `deposit_received` → `paid`. Stati finali: `expired`, `cancelled`. Impegnano camere: `option` (finché non scade), `confirmed`, `proforma_*`, `deposit_received`, `paid`.

La risposta di tutte le rotte pratica è `{ "data": Booking }` (§6.7).

### 6.1 Salvare un preventivo (anche "richiesta su disponibilità")

```
POST /api/v1/bookings          (rate limit 10/min condiviso con option/confirm/cancel, vedi §8.1)
Auth: nessuna oppure Bearer agenzia
```

```json
{
  "action": "quote",
  "passengers": [
    { "first_name": "Mario", "last_name": "Rossi", "birth_date": "1980-01-01", "gender": "M" },
    { "first_name": "Anna", "last_name": "Rossi", "birth_date": "1982-05-10", "gender": "F" }
  ],
  "items": [
    { "package_id": 8, "mode": "hotel_only", "check_in": "2027-01-10", "check_out": "2027-01-17",
      "optional_supplements": [], "rooms": [ { "room_type_id": 10, "passengers": [0, 1] } ] }
  ],
  "insurance_ids": [],
  "price_lock": true,
  "contact": { "first_name": "Mario", "last_name": "Rossi", "email": "cliente@example.com", "phone": "+39 000 0000000" },
  "notes": "facoltativo, max 2000 caratteri",
  "agency_reference": "facoltativo, solo agenzie"
}
```

- Il body è lo stesso del carrello più `action`, `contact` (tutti i campi obbligatori), `terms_accepted`, `notes` e `agency_reference`.
- Con `action: "quote"` non serve `terms_accepted` e non serve nome e sesso dei passeggeri.
- Risposta: **201** con `status: "quote"`, `quoteValidUntil` (oggi + 7 giorni) e `accessToken`. L'**`accessToken` va salvato** lato client (cookie o storage): serve per tutte le operazioni successive dei clienti privati. Il preventivo **non impegna** camere.

### 6.2 Bloccare il prezzo

Non esiste un endpoint separato: si invia `"price_lock": true` in `cart/quote` e `bookings`. Il costo compare in `priceLock.amount` e `totals.priceLock`; nell'esempio reale `totals.total` = 574 + 49 = **623**. Con il prezzo bloccato, `option` e `confirm` non ricalcolano gli importi, ma **ricontrollano** disponibilità e stato commerciale.

### 6.3 Mettere in opzione

Due strade:
- Direttamente: `POST /api/v1/bookings` con `"action": "option"`, `"terms_accepted": true` e ogni passeggero con `first_name`, `last_name`, `gender` (`"M"` / `"F"`).
- Da un preventivo esistente:

```
POST /api/v1/bookings/{code}/option?token={accessToken}     (rate limit 10/min)
Body: { "terms_accepted": true, "passengers": [ ... facoltativo, per completare i dati ... ] }
```

`passengers`, se presente, deve avere lo stesso numero di passeggeri e le **stesse date di nascita**.

Risposta reale: `status: "option"`, `optionExpiresAt: "2026-12-15T16:00:00+00:00"` (6 ore per i clienti privati, 72 per le agenzie; valori in `GET /api/v1/settings` → `data.option_hours_guest` / `data.option_hours_agency`, chiavi snake_case), `actions: { canOption: false, canConfirm: true, canCancel: true }`. Da questo momento la camera è impegnata. Alla scadenza (job ogni minuto) la pratica passa a `expired` e la camera si libera.

Errori 422 reali:
- release superato: `errors["items.0.rooms.0"]: ["Release superato (…): disponibilità su richiesta."]`
- notte esaurita: `errors["items.0.rooms.0"]: ["Camera \"Standard Room Sea View\" non disponibile per la notte del 12/01/2027."]`
- dati mancanti: `errors["passengers.0.gender"]: ["Il campo sesso è obbligatorio per bloccare la pratica."]`
- `terms_accepted` mancante: `errors.terms_accepted`
- stato non valido: `errors.status: ["Operazione non consentita: la pratica è \"…\""]`

### 6.4 Confermare

- Direttamente: `POST /api/v1/bookings` con `"action": "confirm"` (stessi requisiti dell'opzione).
- Da un preventivo, o da un'opzione non scaduta: `POST /api/v1/bookings/{code}/confirm?token={accessToken}` con body `{ "terms_accepted": true }`.

Risposta reale: `status: "confirmed"` (per le agenzie `proforma_sent`), `confirmedAt` valorizzato, `actions` tutti `false`. Confermare un'opzione non impegna una seconda camera. Il listino deve essere ancora nel periodo di vendita: oltre la chiusura `confirm` risponde 422 anche per un'opzione presa prima.

### 6.5 Recuperare una pratica

```
GET /api/v1/bookings/{code}?token={accessToken}      (cliente privato)
GET /api/v1/bookings/{code}   + Bearer agenzia        (pratica dell'agenzia)
GET /api/v1/bookings          + Bearer agenzia        (elenco paginato; filtri ?status=…&per_page=1..50)
```

Con codice o token errati la risposta è 404. Una lettura di un'opzione scaduta la porta subito a `expired`.

### 6.6 Annullare

```
POST /api/v1/bookings/{code}/cancel?token={accessToken}    (rate limit 10/min)
```

Si possono annullare **solo** pratiche `quote` e `option` (`actions.canCancel`). Le pratiche confermate rispondono 422 `errors.status: ["Solo preventivi e opzioni possono essere annullati online. Contatta il tour operator."]`. Annullando un'opzione la camera si libera subito. Nessuna penale viene addebitata online.

### 6.7 Documenti PDF

| Documento | URL | Note |
|---|---|---|
| Preventivo PDF | `data.documents.quotePdfUrl` = `GET /api/v1/bookings/{code}/quote.pdf?token={accessToken}` | Sempre presente; aprire in una nuova scheda. |
| Proforma agenzia | `data.documents.proformaUrl` (link firmato) | Solo per pratiche di agenzia confermate e non chiuse, altrimenti `null`. La prima apertura porta la pratica a `proforma_viewed`. |

### 6.8 Struttura della pratica (`data`)

Campi principali (esempio reale, preventivo con blocca prezzo):

```json
{
  "id": 1, "code": "QT-26-K9FCDL", "accessToken": "<ACCESS_TOKEN>",
  "status": "quote", "statusLabel": "Preventivo", "isAgencyBooking": false,
  "contact": { "firstName": "Mario", "lastName": "Rossi", "email": "cliente@example.com", "phone": "+39 000 0000000" },
  "passengers": [ { "position": 0, "isLead": true, "firstName": "Mario", "lastName": "Rossi", "birthDate": "1980-01-01", "gender": "M", "ageCategory": "adult", "taxCode": null, "nationality": null, "documentType": null, "documentNumber": null, "documentExpiry": null } ],
  "items": [
    {
      "id": 1, "packageId": 8, "packageSlug": "zvJFQv9G", "title": "Soggiorno a Hurghada · Sunny Days El Palacio Resort & Spa",
      "mode": "hotel_only", "modeLabel": "Solo soggiorno",
      "startDate": "2027-01-10", "endDate": "2027-01-17", "nights": 7,
      "hotel": { "id": 4, "name": "Sunny Days El Palacio Resort & Spa" }, "flight": null, "seats": 0,
      "passengers": [0, 1],
      "rooms": [ { "roomTypeId": 10, "roomType": "Standard Room Lagoon - pool view", "checkIn": "2027-01-10", "checkOut": "2027-01-17", "passengers": [0, 1], "total": 574 } ],
      "breakdown": { "...": "stesso oggetto di items[] di cart/quote, congelato alla data del salvataggio" },
      "total": 574
    }
  ],
  "insurances": [],
  "priceLock": { "selected": true, "amount": 49 },
  "totals": { "items": 574, "insurances": 0, "priceLock": 49, "total": 623, "feePercent": null, "feeAmount": 0, "amountDue": 623, "depositPercent": 30, "depositAmount": 186.9 },
  "currency": "EUR",
  "quoteValidUntil": "2026-12-22", "optionExpiresAt": null, "confirmedAt": null,
  "proformaSentAt": null, "proformaViewedAt": null, "cancelledAt": null, "termsAcceptedAt": null,
  "actions": { "canOption": true, "canConfirm": true, "canCancel": true },
  "documents": { "quotePdfUrl": ".../api/v1/bookings/QT-26-K9FCDL/quote.pdf?token=<ACCESS_TOKEN>", "proformaUrl": null },
  "createdAt": "2026-12-15T10:00:00+00:00"
}
```

Usare `actions.*` per mostrare o nascondere i pulsanti. `items[].breakdown.rooms[]` contiene notti, occupanti, supplementi, penali, regole e `status` al momento del salvataggio.

---

## 7. Scenari end-to-end riproducibili

**Prerequisiti**: listino El Palacio importato e **pubblicato** (pannello → Hotel → Listini importati → "Pubblica Solo Land"). Vendibile dal **01/12/2026 al 20/12/2026**, soggiorni dal 01/12/2026 al 31/10/2027. Le date di prenotazione valide sono quindi **01–20/12/2026**; i valori sotto sono calcolati al **15/12/2026**. Gli ID vanno presi dalla ricerca (`packageId`, `options[].roomTypeId`).

| # | Scenario | Richiesta | Risultato atteso (reale) |
|---|---|---|---|
| 1 | 2 adulti | search `check_in=2027-01-10&check_out=2027-01-17&rooms[0][adults]=2` | Standard Lagoon `available`, `total` 574 (41 × 2 × 7), `availableRooms` 7; Sea View 616; Deluxe Lagoon 644; Elite 728 |
| 2 | 2 adulti + 2 bambini | come 1 con `rooms[0][children][]=10&rooms[0][children][]=8` | Standard Lagoon 721 (adulti 574 + bambini 147: 10 anni FREE, 8 anni 21 × 7); Elite assente |
| 2b | 2 adulti + bambini 5 e 10 anni | children 5 e 10 | 574 (entrambi FREE) |
| 3 | 2 camere diverse | `rooms[0][adults]=2&rooms[1][adults]=1&rooms[1][children][]=8` | Camera 0: Lagoon 574. Camera 1: Lagoon 462; Elite `on_request` (CHD N/A). Hotel `total` 1036. Carrello con 2 camere: §4.5 (959) |
| 4 | Cambio fascia | `check_in=2027-04-28&check_out=2027-05-03`, 2 adulti | 5 notti: 28–30/04 `season: null`, 01–02/05 `season: "Summer"`; Lagoon `total` 450 |
| 4b | Cambio fascia con prezzi diversi | `check_in=2026-12-22&check_out=2026-12-26` | notti 22–23 a 41 €/pax, 24–25 a 54 €/pax |
| 5 | Cenone obbligatorio | `check_in=2026-12-22&check_out=2026-12-26`, 2 adulti | Lagoon 500 (hotel 380 + cena 24/12 120), `mandatorySupplements[0].total` 120. Con bambino 8 anni: 530 |
| 6 | Cena facoltativa | carrello `check_in=2026-12-30&check_out=2027-01-07`, 2 adulti | 1000 (hotel 760 + Capodanno 240); con `optional_supplements:["2027-01-06"]` 1120 |
| 7 | Release superato | scenario 5 al 15/12/2026 (release 7 giorni → dal 15/12) | ricerca: opzioni `on_request` con motivo, hotel `total: null`; carrello 200 `on_request`; `action:"option"` → 422; `action:"quote"` → 201 |
| 8 | Disponibilità insufficiente | prima un'opzione Sea View 12–13/01/2027, poi ricerca 10–17/01 2 adulti | Sea View `unavailable`, `availableRooms` 0, motivo "Nessuna camera libera per tutte le notti richieste."; Lagoon `availableRooms` 6 se c'è anche un'opzione Lagoon; opzione Sea View → 422 "non disponibile per la notte del 12/01/2027" |
| 9 | Listino scaduto | stessa ricerca con data di sistema ≥ 21/12/2026 | hotel `status: "unavailable"`, `rooms: []`, `reasons: ["Listino fuori dal periodo di vendita (01/12/2026–20/12/2026)."]`; carrello → 422 |
| 10 | Ciclo completo | quote (`price_lock:true`) → option → confirm | `quote` 201 totale 623 → `option` (scade +6 h, Lagoon libere 7 → 6) → `confirm` (`confirmed`, libere ancora 6) |

Nel listino reale la fascia attiva al 15/12/2026 è "01–20 dicembre": **in ambienti con la data reale successiva al 20/12/2026 il listino di esempio risulta scaduto** (scenario 9). Per provare gli altri scenari serve un listino con finestra di vendita aperta.

---

## 8. Limitazioni e incompatibilità (stato attuale del backend)

1. **Rate limit (risolto).** Ogni gruppo ha il suo contatore (per utente autenticato, altrimenti per IP): login 10/min, `stays/search` 60/min, `cart/quote` 120/min, `bookings` + `option`/`confirm`/`cancel` 10/min insieme. Ricerche e carrelli non consumano più il limite delle prenotazioni. Consigliato comunque: debounce sulle ricerche e gestione del 429 con retry dopo `Retry-After`. Attenzione: utenti dietro lo stesso IP (stessa rete aziendale) non autenticati condividono il contatore.
2. **Disponibilità aggregata per più camere**: la ricerca non controlla più camere dello **stesso tipo** insieme. Due camere Sea View (1 disponibile) risultano entrambe `available`, e il `total` dell'hotel le somma. Il controllo vero arriva solo dal carrello (`status: "unavailable"`). Bisogna sempre chiamare `cart/quote` prima di proporre la prenotazione.
3. **Totale della ricerca**: `data[].total` è una somma di minimi per camera, non un carrello. È `null` se una camera non ha opzioni `available`, anche se è `on_request`. Non esiste un totale dell'intera ricerca né un ordinamento per prezzo.
4. **Immagini e contenuti**: la ricerca non restituisce immagini, descrizione, stelle compilate o servizi dell'hotel. Le immagini delle **camere** non esistono in nessuna API (solo `description`). Per le foto hotel serve `GET /packages/{slug}` (`hotel.images`, `gallery`), oggi vuote per l'hotel importato.
5. **Richieste `on_request`**: non c'è un endpoint "richiesta". L'unico modo è il preventivo (`action: "quote"`). Se contiene camere `on_request` l'operatore riceve un'email con i motivi e il cliente riceve il PDF con l'avviso che verrà ricontattato. Non esiste uno stato "su richiesta" della pratica: resta `quote`. Il frontend deve chiarire all'utente che la disponibilità va confermata.
6. **Slug del pacchetto casuale**: i pacchetti creati dalla pubblicazione hanno uno slug casuale (es. `zvJFQv9G`), non leggibile per SEO. È stabile nel tempo (ripubblicare non lo cambia), quindi gli URL funzionano.
7. **Campi del dettaglio non significativi per `pricing: "rate_sheet"`**: `periods: []`, `months: []`, `period: null`, `roomTypes[].supplementPerNight: 0`, `roomTypes[].maxOccupancy` (capacità stampata, non le combinazioni reali), `transfer.included: true` (valore di default, il Solo Land non include transfer), `days`/`nights` (1 notte minima), `ageRanges` (non sono le età hotel).
8. **Occupazioni ammesse (risolto)**: `options[].occupancies` nella ricerca e `rateSheet.roomTypes[].occupancies` nel dettaglio (§9.3). Il validatore della ricerca accetta 4 adulti, ma il listino ne prezza al massimo 3: tutte le camere risultano `unavailable` con `reasonCode: "occupancy"`.
9. **Continuità ricerca → dettaglio → carrello**: il dettaglio non accetta né restituisce date, occupanti o prezzi. Il frontend deve conservare i parametri (§4.3) e ricostruire `passengers` (date di nascita) e `rooms[].passengers` (indici) per il carrello. Il preventivo (`cart/quote`) accetta l'età (§9.1); la **data di nascita** serve solo in `POST /bookings`. Se dà un'età diversa al check-in, il prezzo della pratica viene ricalcolato (nessun errore): confrontare `pricing.total` della pratica con il preventivo. Un ospite di 13–17 anni è adulto per l'hotel ma `child` per le categorie generali: ogni camera richiede comunque almeno un passeggero di 18 anni o più.
10. **`nights[].amounts` e `rooms[].occupants`** possono essere oggetti invece che liste (chiavi = posizioni). Vedi §2.3 e §4.5.
11. **Supplementi facoltativi**: si scelgono per item (tutte le camere e tutti gli occupanti insieme), non per singola persona o camera.
12. **Penali**: solo informative; `penalty: null` o `manualReview: true` = da verificare con l'operatore. Nessun annullamento online dopo la conferma.
13. **Conferma oltre la finestra di vendita**: un'opzione presa entro il 20/12 non si può confermare online dopo la chiusura della vendita (422 "Listino fuori dal periodo di vendita").
14. **Regole provvisorie**: età bambini, cene sotto i 6 anni, release e penali sono marcate `provisional: true` e possono cambiare. I prezzi vanno sempre letti dal backend.

---

## 9. Aggiornamento 18/12/2026

Tutte le modifiche sono **compatibili**: le richieste e i campi già documentati funzionano come prima. Gli esempi sono risposte reali (stesso ambiente di test, data simulata 15/12/2026).

### 9.1 Preventivo con l'età

In `POST /cart/quote` ogni passeggero può avere `age` (età al check-in) **al posto di** `birth_date`:

```json
"passengers": [ { "age": 40 }, { "age": 38 }, { "age": 11 }, { "age": 5 } ]
```

Risultato reale (13–20/01/2027, 1 Standard Lagoon): `totals.total = 574` (41 € DBL × 2 × 7 notti, i due bambini sono gratis), `status: "available"`. Nel riepilogo `passengers[]` il campo `birthDate` è `null` e `age` è quello inviato.

- Senza `age` e senza `birth_date` → 422 su `passengers.N.birth_date`.
- Un ragazzo di 15 anni mandato come `{ "age": 15 }` è adulto per questo listino: 2 adulti + 15 anni = quota tripla, 39 € × 3 × 7 = **819 €**.
- `POST /bookings` richiede sempre `birth_date`. Con `age` risponde 422: `passengers.N.age` → "Per prenotare serve la data di nascita: l'età basta solo per il preventivo del carrello."
- Alla prenotazione il prezzo si ricalcola dalle date di nascita, senza errore se l'età cambia.
- Con l'età, la stessa età vale per tutti i prodotti del carrello (escursioni comprese): per carrelli su date molto diverse è un'approssimazione, corretta poi dalla data di nascita.

### 9.2 Regole prima della ricerca: `GET /stays/rules`

```
GET /api/v1/stays/rules?destination={slug}     (destination facoltativa, rate limit come la ricerca)
```

Risposta reale:

```json
{
  "data": {
    "limits": { "maxRooms": 4, "maxAdultsPerRoom": 4, "maxChildrenPerRoom": 4, "minNights": 1, "maxNights": 30 },
    "guestAges": { "adultFromAge": 18, "childMaxAge": 17 },
    "destinations": [
      { "slug": "hurghada", "name": "Hurghada", "checkInFrom": "2026-12-16", "checkOutTo": "2027-11-01" }
    ],
    "hotels": [
      {
        "destination": { "slug": "hurghada", "name": "Hurghada" },
        "hotel": { "id": 4, "name": "Sunny Days El Palacio Resort & Spa", "slug": "sunny-days-el-palacio-resort-spa", "stars": null },
        "packageSlug": "8qb3BHjg",
        "checkInFrom": "2026-12-16",
        "checkOutTo": "2027-11-01",
        "rules": {
          "adultFromAge": 13,
          "childMaxAge": 12,
          "children": [
            { "position": 1, "ageBands": [ { "minAge": 0, "maxAge": 12 } ] },
            { "position": 2, "ageBands": [ { "minAge": 0, "maxAge": 6 }, { "minAge": 7, "maxAge": 12 } ] }
          ],
          "provisional": true
        }
      }
    ]
  }
}
```

- `limits`: gli stessi della validazione di `/stays/search`.
- `guestAges`: come chiedere gli ospiti nel modulo (adulti 18+, minori 0–17 con l'età). **Non** sono le età di prezzo: quelle sono in `hotels[].rules` e le applica il backend.
- `destinations[]` / `hotels[]`: solo hotel pubblicati e **vendibili oggi** (dentro il periodo di vendita del listino). `checkInFrom` è il primo arrivo possibile (mai prima di domani), `checkOutTo` l'ultima partenza possibile. Usarli per limitare il calendario. Senza hotel vendibili le liste sono vuote.
- Fuori dal periodo del listino la ricerca risponde comunque 200 con l'hotel `unavailable` e il motivo (non `data: []`, non 422). `data: []` solo se nella destinazione non c'è nessun hotel pubblicato.

### 9.3 Combinazioni di ospiti per camera

In `GET /packages/{slug}`, per i pacchetti con `pricing: "rate_sheet"`, c'è il nuovo blocco `rateSheet` (per gli altri pacchetti è `null`). Estratto reale:

```json
"rateSheet": {
  "rules": { "adultFromAge": 13, "childMaxAge": 12, "children": [ "…come in 9.2…" ], "provisional": true },
  "roomTypes": [
    { "roomTypeId": 10, "occupancies": ["1A","1A+1C","1A+2C","2A","2A+1C","2A+2C","3A"], "occupancyText": "1 adulto + fino a 2 bambini, 2 adulti + fino a 2 bambini, 3 adulti" },
    { "roomTypeId": 14, "occupancies": ["1A","1A+1C","2A"], "occupancyText": "1 adulto + fino a 1 bambino, 2 adulti" }
  ]
}
```

- `A` = adulto **per il listino** (età ≥ `adultFromAge`), `C` = bambino (età ≤ `childMaxAge`).
- Le stesse combinazioni sono in `options[].occupancies` della ricerca.
- Una combinazione ammessa può comunque risultare `on_request` per certe date (celle N/A o vuote del listino, release): lo stato vero si legge solo dalla ricerca o dal carrello.

### 9.4 Camere escluse con il motivo

Le camere non compatibili con gli ospiti ora compaiono in `options[]` come `unavailable` (§2.3). Esempio reale, 2 adulti + bambini di 11 e 5 anni:

```json
{
  "roomTypeId": 14,
  "name": "Elite Room",
  "adults": 2,
  "childrenAges": [11, 5],
  "status": "unavailable",
  "reasonCode": "occupancy",
  "reasons": ["Questa camera ospita 1 adulto + fino a 1 bambino, 2 adulti (adulti da 13 anni)."],
  "total": null,
  "availableRooms": 1,
  "occupancies": ["1A", "1A+1C", "2A"]
}
```

`data[].reasons` dell'hotel contiene "Nessuna camera compatibile con l'occupazione richiesta." solo quando, per almeno una camera richiesta, **tutte** le camere sono escluse per occupazione.

### 9.5 Filtri della ricerca

`stars` (stelle minime) e `search` (nome hotel) in `/stays/search` (§1.2). Si possono togliere i filtri lato frontend.

### 9.6 Nomi dei supplementi

L'operatore può dare un nome italiano e uno inglese a ogni cena dal pannello (Solo Land → ⋮ → Nomi dei supplementi). Nei supplementi della ricerca e del carrello:
- `label`: nome italiano scelto, oppure il testo del listino se non impostato;
- `labelEn`: nome inglese oppure `null` (in quel caso mostrare `label`);
- `originalLabel`: testo del PDF.

Esempio reale dopo la rinomina: `{ "label": "Cenone di Natale", "labelEn": "Christmas Eve dinner", "originalLabel": "Xmas – Dec 24th", "total": 120 }`.

### 9.7 Ancora non disponibile

- Foto, metri quadri, letti e vista delle camere (solo `description`).
- Orari di check-in e check-out dell'hotel.
- Testi in inglese da parte del backend (`reasons`, errori 422): solo italiano. `Accept-Language` è ignorato.
- La ricerca non verifica più camere dello stesso tipo insieme (§8.2): controllare `availableRooms` oppure usare il carrello.

