# Biblos mobilni API za račun i kupnju

Ovo je ugovor za povezivanje SwiftUI aplikacije s Laravelom. Prefiks svih mobilnih ruta je `/api/mobile`. Katalog, dostupnost, višejezični sadržaj, praćenja, banneri i simulacija obavijesti opisani su u [mobile-content-api.md](mobile-content-api.md). Primjeri koriste izdvojene testne podatke. Kartice su dostupne samo uz konfiguriran testni CorvusFrame.

## Redoslijed kupnje

1. Koristi HTTPS i JSON. Dodaj `Accept: application/json`, `Accept-Language: hr` ili `en` te za tijelo `Content-Type: application/json`. Zadani jezik je hrvatski. Za korisnika šalji `Authorization: Bearer <token>`. Za gosta izostavi to zaglavlje. Neispravan token neće pretvoriti prijavljenog korisnika u gosta.
2. Učitaj profil i adrese ako je kupac prijavljen. Lokalna košarica sadrži ID-jeve knjiga i količine. Provjeri ih putem `GET /availability?ids=1,2` i zatraži `POST /cart/quote`. Samo uključivanje u košaricu ne rezervira knjige.
3. Pošalji adresu, preuzmi dostupne metode, odaberi dostavu i eventualni paketomat. Ponovno izračunaj obračun s tom dostavom i zatim s odabranim načinom plaćanja. Prikaži ukupnu cijenu i uvjete kupnje. Za svaku izmjenu stavke, adrese, kupona ili metode dohvati novi obračun.
4. Generiraj nasumičan UUID za jednu kupnju. Nakon potvrde pozovi `POST /checkout/orders` s tim `Idempotency-Key` i zadnjim potvrđenim iznosom u `expectedTotalCents`. Sačuvaj ID narudžbe i za gosta `orderToken` u Keychainu. Kod prekida prije primitka odgovora ponovi isti zahtjev s istim ključem i istim načinom prijave.
5. Za `bank`, `cod`, `pickup` i `gift_voucher` uspješna predaja dovršava obradu kupnje. Prikaži status i upute za odabranu metodu. Za `corvus` narudžba postoji prije inicijalizacije. Slijedi [postupak za CorvusFrame](#kartice-u-aplikaciji-i-corvusframe). Lokalno zatvaranje obrasca ne dokazuje poništenje naplate.
6. Zabilježi potvrđeni ishod prije čišćenja košarice. Nakon prekida kartičnog plaćanja dohvati stanje postojećeg pokušaja prije nove predaje. Za pregled povijesti koristi `/orders`. Ponovna kupnja vraća prijedlog za novu košaricu koji opet mora proći obračun.

### Zajednička pravila

Svi iznosi s nastavkom `Cents` cijeli su brojevi u eurocentima. Primjerice, 2950 znači 29,50 EUR. ID-jevi proizvoda, narudžbi i korisnika su cijeli brojevi. Identifikatori paketomata, tokeni, poštanski brojevi i šifre metoda su tekst. Datumi i vremena u checkoutu su ISO 8601 s vremenskom zonom, osim ako je posebno naznačeno. Opcionalni nedostupni podaci mogu biti `null`. Ne upotrebljavaj lokalizirane nazive za grananje.

Odgovor ima `Content-Language` i `Vary: Accept-Language`. Privatne odgovore i pogreške poslužitelj označava kao `private, no-store`. Nemoj spremati lozinke, tijelo zahtjeva za registraciju ili kartične podatke u zapisnike. Privatni pozivi s tijelom ne prihvaćaju parametre u URL-u. Ograničenje za mobilni API je 60 poziva u minuti uz dodatne limite navedene po skupinama.

## Račun, adrese i favoriti

Sve putanje u tablicama imaju prefiks `/api/mobile`. Koristi HTTPS, `Accept: application/json`, `Content-Type: application/json` za tijelo zahtjeva te `Accept-Language: hr` ili `en` (zadano `hr`). Lozinke i kodove šalji samo u JSON tijelu. Za zaštićene pozive dodaj `Authorization: Bearer <token>`. U primjerima su podaci izmišljeni.

### Prijava

| Metoda i putanja | Zahtjev | Uspjeh |
| --- | --- | --- |
| POST `/auth/register` | Obvezno `firstName`, `lastName`, `email`, `password`, `password_confirmation`, `terms: true`. Mogu se poslati i podaci za račun opisani niže. | 201, token i profil |
| POST `/auth/login` | `email` i `password`. Ako je aktivan 2FA, dodaj `code` ili `recoveryCode` nakon odgovora 202. | 200, token i profil, ili 202 uz `{"status":"two_factor_required"}` bez tokena |
| POST `/auth/forgot-password` | `{"email":"ana@example.test"}` | 202, `{"status":"accepted","message":"Ako račun postoji, poslat ćemo poveznicu za ponovno postavljanje lozinke."}`. Isti odgovor za nepoznatu adresu. Reset se završava na postojećem webshopu. |
| POST `/auth/logout` | Bearer, prazno tijelo | 200, `{"loggedOut":true}`. Opoziva samo trenutni token. |
| POST `/auth/verify-email/send` | Bearer, prazno tijelo | 202, `{"status":"code_required","expiresIn":600}`. Za već potvrđenu adresu 200 i `{"emailVerified":true}`. |
| POST `/auth/verify-email` | Bearer i `{"code":"012345"}` | 200, `{"emailVerified":true}` |

Registracija koristi iste tablice korisnika, ulogu kupca i pravila Fortifyja kao web. Lozinka ima najmanje osam znakova, potvrda mora biti jednaka. Trenutačna postavka Jetstreama traži prihvaćanje uvjeta. Mobilni API prihvaća aktivne račune kupaca s podacima u `user_details`.

```json
{
  "firstName": "Ana",
  "lastName": "Anić",
  "email": "ana@example.test",
  "password": "<lozinka>",
  "password_confirmation": "<lozinka>",
  "terms": true
}
```

Primjer uspješne registracije ili prijave

```json
{
  "token": "<token>",
  "tokenType": "Bearer",
  "expiresAt": "2027-01-21T11:00:00+01:00",
  "verificationRequired": false,
  "profile": {
    "id": 41,
    "name": "Ana Anić",
    "email": "ana@example.test",
    "emailVerified": false,
    "firstName": "Ana",
    "lastName": "Anić",
    "phone": "",
    "street": "",
    "houseNumber": "",
    "zip": "",
    "city": "",
    "country": "",
    "company": "",
    "oib": ""
  }
}
```

- Spremi token u iOS Keychain. Sanctum ga vraća jednom. Mobilni token vrijedi 30 dana, može se opozvati ranije i ne daje pristup web administraciji. Nakon 401 ukloni ga i zatraži novu prijavu. Ne dodaj ga javnim pozivima kataloga.
- Za 2FA ponovi `POST /auth/login` s istom adresom i lozinkom te šesteroznamenkastim nizom `code` iz autentifikatora ili jednokratnim nizom `recoveryCode`. Ne spremaj lozinku ili kod. Zaštićena prijava ne izdaje token prije provjere drugog faktora.
- Web trenutačno dopušta nepotvrđene adrese. Povijest narudžbi povezanih s korisničkim ID-jem dostupna je po prijavi. Prije prikaza gostujućih narudžbi s istom e-mail adresom traži se potvrda te adrese. Ako je uključena obvezna verifikacija u Fortifyju, `verificationRequired` je `true` do potvrde. U tom razdoblju token omogućuje odjavu i potvrdu adrese.
- Kod za potvrdu e-maila vrijedi 10 minuta. Šalje se najviše jednom u minuti. Nije isti kao kod iz autentifikatora. Nakon pet pokušaja pričekaj istek ograničenja i zatraži novi kod. Za prijavu se dopušta pet pokušaja po adresi u minuti. Poštuj `Retry-After` pri 429.

### Profil i adrese

| Metoda i putanja | Zahtjev | Uspjeh |
| --- | --- | --- |
| GET `/profile` | Bearer | 200, `{"profile": {...}}` s istim poljima kao nakon prijave |
| PATCH `/profile` | Bearer i promijenjena polja. Za promjenu e-maila dodaj trenutni `password`. | 200, `{"profile": {...},"loginRequired":false}` |
| GET `/addresses?page=1` | Bearer | 200, `{"items":[],"page":1,"hasMore":false}`, 20 adresa po stranici |
| POST `/addresses` | Bearer i potpuna adresa dostave | 201, `{"address": {...}}` s dodijeljenim cijelim brojem `id` |
| PUT `/addresses/{id}` | Bearer i potpuna zamjenska adresa | 200, `{"address": {...}}` |
| DELETE `/addresses/{id}` | Bearer | 200, `{"deleted":true}` |

Za profil se mogu mijenjati polja iz primjera osim `label`. Polja `street` i `houseNumber` šalji zajedno. Web i dalje koristi jednu adresnu liniju. Za stare nejednoznačne adrese `street` sadrži cijelu liniju i treba potvrditi kućni broj. Promjena e-maila poništava verifikaciju i vraća `loginRequired: true`. Promjena e-maila, lozinke ili 2FA tajne opoziva sve mobilne tokene tog korisnika.

Primjer zahtjeva za spremanje zasebne adrese dostave

```json
{
  "label": "Ured",
  "firstName": "Ana",
  "lastName": "Anić",
  "email": "ana@example.test",
  "phone": "+385911234567",
  "street": "Ilica",
  "houseNumber": "12 B",
  "zip": "10000",
  "city": "Zagreb",
  "country": "Croatia",
  "company": "Primjer d.o.o.",
  "oib": "12345678901"
}
```

Za dostavu su obvezna sva prikazana polja osim `label`, `company` i `oib`. Za R1 pošalji oba polja `company` i `oib`. Država odgovara nazivu iz popisa država webshopa. Telefonski broj, kućni broj, OIB i poštanski broj su nizovi znakova. U checkout se prenose same vrijednosti polja adrese u `billingAddress` i po potrebi `shippingAddress`. Identifikator spremljene adrese služi za uređivanje i brisanje. Adresu drugog kupca nije moguće pročitati ni mijenjati.

### Favoriti

| Metoda i putanja | Uspjeh |
| --- | --- |
| GET `/favorites?page=1` | 200, `{"ids":[123,89],"page":1,"hasMore":false}` s najviše 60 ID-jeva |
| PUT `/favorites/{id}` | 200, `{"id":123,"favorite":true}` |
| DELETE `/favorites/{id}` | 200, `{"id":123,"favorite":false}` |

Potreban je Bearer. ID u putanji pripada proizvodu. PUT i DELETE možeš sigurno ponoviti. Za prvo spajanje lokalne liste učitaj sve stranice, dodaj samo nedostajuće lokalne ID-jeve preko PUT i potom osvježi popis. Naslovnice i cijene dohvaćaj kroz `GET /availability?ids=123,89`. Izostanak rasprodane knjige u provjeri dostupnosti ne briše favorit. Iste operacije nad istom tablicom dostupne su webshopu preko `/moj-racun/favorites` i `/en/my-account/favorites` uz postojeću korisničku sesiju i CSRF zaštitu. Spremanje favorita ne uključuje praćenje ni webshopove e-mail obavijesti o zalihi.

### Greške i postavke

```json
{
  "code": "validation_failed",
  "message": "Provjerite unesene podatke.",
  "errors": {"email": ["Polje email je obvezno."]}
}
```

Obradi 401 `invalid_credentials` ili `unauthenticated`, 403 `email_unverified`, 404 `not_found`, 422 `validation_failed`, `invalid_two_factor_code`, `invalid_verification_code`, `password_required` i 429 `rate_limited`. Polje `errors` prisutno je pri validaciji polja. Poruka ovisi o jeziku. Logiku aplikacije veži uz kodove.

Za poslužitelj provjeri postojeće tablice `users`, `user_details`, Bouncer, `password_resets` i `personal_access_tokens`. Dodatna migracija `2026_12_22_100000_create_customer_addresses_and_favorites.php` uvodi odvojene adrese i favorite, zapis kućnog broja te dopunjava stupce za R1 ako nedostaju. Potrebni su HTTPS, ispravan `APP_URL`, trajni dijeljeni cache za verifikaciju i ograničavanje zahtjeva te mailer. Za testiranje koristi izolirani mailer bez stvarnih primatelja. Automatizirane provjere nalaze se u `MobileAccountTest`.

## Košarica, dostava i plaćanje

Sve putanje imaju prefiks `/api/mobile`. Koristi HTTPS, `Accept: application/json` i za POST `Content-Type: application/json`. Pošalji `Accept-Language: hr` ili `en` (zadano `hr`). Za prijavljenog kupca dodaj `Authorization: Bearer <token>`. Gosti izostavljaju to zaglavlje. Ovi pozivi zajedno dopuštaju 30 zahtjeva u minuti. Kod 429 poštuj `Retry-After`.

| Metoda i putanja | Zahtjev | Uspjeh |
| --- | --- | --- |
| POST `/cart/quote` | `items` ili `giftVoucher`, opcionalno adresa, kupon i odabiri | 200, trenutačni obračun |
| POST `/shipping/methods` | Ista košarica i adresa | 200, isti obračun s dostupnim `shippingMethods` |
| POST `/payments/methods` | Ista košarica, adresa i `shippingCode` | 200, isti obračun s dostupnim `paymentMethods` |
| GET `/shipping/lockers/{carrier}` | `gls_eu` ili `boxnow`, opcionalno `q`, `page`, `limit` | 200, stranica lokacija |
| GET `/cart/gift-vouchers` | Bez tijela | 200, `currency` i niz dopuštenih `amountsCents` |

Aplikacija čuva sadržaj košarice. Nakon svake promjene pošalji sve stavke i aktualne odabire. Obračun koristi privremenu košaricu i pravila webshopa. Ne stvara narudžbu ni rezervaciju. Iznose i raspoloživu zalihu određuje poslužitelj. Prilikom narudžbe ponovno se provjeravaju. Pošalji zadnji potvrđeni `totalCents` kao `expectedTotalCents` kako bi promjena iznosa zaustavila narudžbu.

### Primjer obračuna

Primjer koristi testne podatke, jezik `en` i isti obračun kao narudžba u nastavku. Dopušteno je 1 do 60 različitih pozitivnih ID-jeva knjiga, uz cijeli broj primjeraka od 1 do 999 po stavci. Za prvi obračun dovoljan je `items`. Opcionalni `coupon` prima jedan promotivni kod ili kod poklon bona. Šalji ga samo u JSON tijelu.

```json
{
  "items": [{"id": 1, "quantity": 1}],
  "billingAddress": {
    "country": "Croatia", "street": "Primjer", "houseNumber": "1",
    "zip": "10000", "city": "Zagreb"
  },
  "shippingCode": "gls",
  "paymentCode": "bank"
}
```

Ako postoji `shippingAddress`, primjenjuje se umjesto `billingAddress`. Za početni prikaz po državi dovoljan je `country` s nazivom iz popisa država webshopa (npr. `Croatia` u oba jezika). Popuni stvarnu adresu za ograničenja po gradu i poštanskom broju te Wolt ponudu. Pri odabiru dostave adresa je obvezna. Uz `paymentCode` ili `lockerId` moraš poslati i `shippingCode`.

Odgovor iz testnog sustava uključuje naknade za svaku dostupnu metodu.

```json
{
  "currency": "EUR",
  "items": [
    {
      "id": 1,
      "title": "Knjiga 1",
      "quantity": 1,
      "availableQuantity": 3,
      "regularPriceCents": 2500,
      "priceCents": 2500,
      "lineTotalCents": 2500
    }
  ],
  "subtotalCents": 2500,
  "shippingCents": 450,
  "paymentCents": 0,
  "discountCents": 0,
  "giftVoucherCents": 0,
  "vatIncludedCents": 209,
  "totalCents": 2950,
  "shippingCode": "gls",
  "paymentCode": "bank",
  "locker": null,
  "priceOnRequest": false,
  "shippingMethods": [
    {
      "code": "gls",
      "name": "English gls",
      "description": "Delivery",
      "priceCents": 450,
      "available": true,
      "priceOnRequest": false,
      "deliveryTime": "",
      "etaMinutes": null,
      "expiresAt": null,
      "requiresLocker": false
    },
    {
      "code": "boxnow",
      "name": "English boxnow",
      "description": "Delivery",
      "priceCents": 199,
      "available": true,
      "priceOnRequest": false,
      "deliveryTime": "",
      "etaMinutes": null,
      "expiresAt": null,
      "requiresLocker": true
    },
    {
      "code": "pickup",
      "name": "English pickup",
      "description": "Delivery",
      "priceCents": 0,
      "available": true,
      "priceOnRequest": false,
      "deliveryTime": "",
      "etaMinutes": null,
      "expiresAt": null,
      "requiresLocker": false
    },
    {
      "code": "gls_eu",
      "name": "English gls_eu",
      "description": "Delivery",
      "priceCents": 350,
      "available": true,
      "priceOnRequest": false,
      "deliveryTime": "",
      "etaMinutes": null,
      "expiresAt": null,
      "requiresLocker": true
    }
  ],
  "paymentMethods": [
    {
      "code": "cod",
      "name": "English cod",
      "description": "Delivery",
      "priceCents": 100,
      "available": true
    },
    {
      "code": "bank",
      "name": "English bank",
      "description": "Delivery",
      "priceCents": 0,
      "available": true
    }
  ]
}
```

Svi iznosi su cijeli brojevi u eurocentima. `priceCents` već uključuje akcije na artiklu. `subtotalCents` je zbroj artikala nakon tih akcija. Dodatni popust na košaricu je `discountCents`, a iskorišteni dio bona `giftVoucherCents`. `vatIncludedCents` je informativni PDV sadržan u cijeni knjiga i dostave prema obračunu webshopa. Ne dodaje se iznosu za plaćanje.

### Izbor načina dostave i plaćanja

- Prikazuj samo vraćene metode. Prazan niz znači da izbor u toj fazi nije dostupan. Kodove koristi bez prevođenja. Uz svaku metodu dolazi njezina naknada `priceCents`.
- Za `wolt_drive` poslužitelj provjerava ponudu i kod plaćanja pouzećem provjerava stvarni iznos za naplatu. Prikaži procjenu `etaMinutes` kad postoji i osvježi ponudu po isteku `expiresAt`.
- Za `gls_world` s `priceOnRequest: true` cijena dostave potvrđuje se naknadno. Prikaži „Cijena dostave na upit” i tretiraj ukupni iznos kao privremen. U tom je slučaju moguć samo `bank` ako je aktivan.
- Ostale moguće šifre plaćanja uključuju `pickup`, `cod`, `gift_voucher` i `corvus`. Poslužitelj nudi karticu samo u testnom okruženju s konfiguriranom mobilnom integracijom. U produkciji je kartica isključena, pa nema ni kupnje novog digitalnog bona karticom. `corvus_wallets` se ne nudi. Vidi [mobilno plaćanje](#kartice-u-aplikaciji-i-corvusframe).

#### Paketomati

Ako je `requiresLocker` istinit, prije predaje narudžbe odaberi lokaciju. Primjer poziva je `GET /api/mobile/shipping/lockers/boxnow?q=Zagreb&page=1&limit=50`. Pretražuje se naziv, ulica, poštanski broj i grad. Veličina stranice je 1 do 200, zadano 200.

```json
{
  "shippingCode": "boxnow", "page": 1, "hasMore": false,
  "items": [{
    "id": "4321", "name": "Trg", "street": "Trg 1", "city": "Zagreb",
    "zip": "10000", "latitude": 45.8101, "longitude": 15.9775
  }]
}
```

Pošalji `"lockerId": "4321"` kao tekst u obračunu i narudžbi. Odgovor u `locker` sadrži podatke iz imenika odabranog prijevoznika. Poslužitelj provjerava ID prema hrvatskim lokacijama i čuva popis u predmemoriji do pet minuta zasebno po jeziku. Nazivi i adrese lokacija ostaju izvorni. Izvori su [GLS](https://gls-group.com/HR/media/hr/images/ux_e_commerce_integration/User-guide.pdf#page=6) i [BOX NOW](https://boxnow.hr/media/PDF/BoxNow_API_Manual.pdf#page=7). Pri promjeni prijevoznika ukloni stari ID.

#### Poklon bon

Za kupnju zasebnog digitalnog bona izostavi `items` i `coupon`. Provjeri iznose preko `GET /cart/gift-vouchers`. Prazan niz znači da bonovi trenutačno nisu dostupni. Odaberi dostavu `gift_voucher_email` i ponuđeno kartično plaćanje. Polja `message` i `locale` su opcionalna. Zadani jezik bona je jezik zahtjeva.

```json
{
  "giftVoucher": {
    "amountCents": 3000, "recipientName": "Ana", "recipientEmail": "ana@example.test",
    "senderName": "Ivo", "message": "Sretan rođendan!", "locale": "hr"
  },
  "billingAddress": {"country": "Croatia"},
  "shippingCode": "gift_voucher_email",
  "paymentCode": "corvus"
}
```

Za trošenje postojećeg bona na knjige pošalji kod u `coupon`. Kad bon pokriva i dostavu, jedino je plaćanje `gift_voucher`, uz `totalCents: 0`. Za preostali dug odaberi jednu od ponuđenih metoda. Rezervacija bona veže se uz narudžbu, a kod nerazriješene kartične naplate ostaje vezana dok se ne razriješi rezervacija narudžbe.

### Pogreške

Odlučuj prema HTTP statusu i polju `code`. Prikaži lokalizirani `message`.

| HTTP | Kod | Postupak |
| --- | --- | --- |
| 409 | `stock_unavailable`, `voucher_changed`, pri predaji i `total_changed` | Provjeri dostupnost i ponovi obračun prije potvrde kupca. |
| 422 | `validation_failed`, `address_required`, `invalid_country`, `invalid_coupon` | Ispravi unesene podatke. |
| 422 | `invalid_locker`, `shipping_unavailable`, `payment_unavailable` | Ukloni nevažeći odabir i ponovno dohvati opcije. |
| 503 | `lockers_unavailable`, `currency_unavailable` | Pokušaj kasnije. |

Izolirani testovi `MobileQuoteTest` i `MobileDeliveryTest` provjeravaju obračun, bonove, paketomate, Wolt i odvojene adrese kupca i primatelja. Vanjski odgovori u testovima su simulirani.

## Predaja i dohvat narudžbi

| Metoda i putanja | Pristup i rezultat |
| --- | --- |
| POST `/checkout/orders` | Gost ili kupac, `Idempotency-Key`. HTTP 201 za novu narudžbu, 200 za ponovljenu predaju. Do 10 poziva u minuti |
| GET `/orders?page=1` | Bearer. HTTP 200 s `orders` i `hasMore`. Do 20 sažetaka redom od najnovijeg |
| GET `/orders/{id}` | Bearer. HTTP 200 s detaljem na vrhu JSON-a |
| POST `/orders/{id}/tracking` | Bearer, tijelo `{}`. HTTP 200 s `tracking`. Do 3 osvježavanja u minuti |
| POST `/orders/{id}/reorder` | Bearer, tijelo `{}`. HTTP 200 s `items` i `unavailableIds` |

### Obvezni i opcionalni podaci

- Pošalji `items` ili `giftVoucher` kao u obračunu, `billingAddress`, valjane `shippingCode` i `paymentCode` te `terms: true`. Za paketomat dodaj `lockerId` iz imenika te metode. Opcionalni su `coupon`, `note` do 1000 znakova i `expectedTotalCents` kao nenegativan cijeli broj.
- Svaka adresa pri predaji mora sadržavati `firstName`, `lastName`, `email`, `phone`, `street`, `houseNumber`, `zip`, `city`, `country`. Za R1 u adresi računa dodaj zajedno `company` i `oib`. Bez `shippingAddress` dostava je na adresu računa. Ako postoji zasebna adresa dostave, šalji puni objekt uključujući kontakt primatelja. Kopiraj podatke spremljene adrese u zahtjev.
- Gost može poslati `register: true`, `password` i `password_confirmation`. Registracija i upis narudžbe su u istoj transakciji. Postojeći e-mail vraća 422 `email_in_use`. Pri uspjehu narudžba je vezana uz novi račun. Zadrži token narudžbe iz odgovora gosta. Za pristup profilu prijavi se putem `/auth/login`.
- `Idempotency-Key` u zaglavlju ima od 16 do 128 znakova iz skupa `A–Z a–z 0–9 . _ : -`. Odaberi novi nasumičan ključ za novu kupnju. Nakon gubitka odgovora ponavljaj isti ključ s istim podacima, uključujući raspored elemenata niza i tipove vrijednosti. Redoslijed ključeva objekta nije bitan. Nakon uspješnog upisa izmijenjeno tijelo pod istim ključem daje 409 `idempotency_conflict`. Odgovor na ponavljanje prikazuje trenutno stanje bez stvaranja novih stavki, skidanja zalihe ili novih potvrda.

### Primjer kupnje na račun

Sljedeće tijelo i odgovori dobiveni su tijekom izoliranog testa na engleskom jeziku. Korisnik je prijavljen, adrese su različite, a testne postavke trgovine koriste nazive „English bank” i „English gls”. Pošalji u zaglavlju vlastiti UUID.

```json
{
  "billingAddress": {
    "firstName": "Ana",
    "lastName": "Anić",
    "email": "ana@example.test",
    "phone": "0912345678",
    "country": "Croatia",
    "zip": "10000",
    "city": "Zagreb",
    "street": "Ilica",
    "houseNumber": "1",
    "company": "Test",
    "oib": "12345678901"
  },
  "shippingAddress": {
    "street": "Trg",
    "houseNumber": "2",
    "firstName": "Ana",
    "lastName": "Anić",
    "email": "ana@example.test",
    "phone": "0912345678",
    "country": "Croatia",
    "zip": "10000",
    "city": "Zagreb"
  },
  "terms": true,
  "shippingCode": "gls",
  "paymentCode": "bank",
  "items": [{"id": 1, "quantity": 1}],
  "expectedTotalCents": 2950
}
```

Odgovor na `POST /checkout/orders` uz HTTP 201

```json
{
  "order": {
    "id": 1,
    "source": "ios",
    "createdAt": "2026-12-22T18:51:04+01:00",
    "statusId": 1,
    "status": "new",
    "statusLabel": "New",
    "paymentStatus": "unpaid",
    "paymentCode": "bank",
    "paymentMethod": "English bank",
    "shippingCode": "gls",
    "shippingMethod": "English gls",
    "totalCents": 2950,
    "currency": "EUR"
  },
  "orderToken": null,
  "reservationExpiresAt": null,
  "message": "Your order has been received."
}
```

Za gosta je `orderToken` tajni niz od 64 heksadecimalna znaka za plaćanje te narudžbe. Šalje se isključivo u `X-Order-Token` za pozive CorvusPayu. Ponovljena predaja gosta vraća isti token. Prijavljenom korisniku vraća se `null`. Aktivna kartična rezervacija ima `reservationExpiresAt`, primjerice `"2026-12-22T18:45:00+01:00"`. Taj rok služi za prikaz preostalog vremena. Ishod utvrđuje poslužitelj.

Odgovor na `GET /orders/1` za isti testni račun

```json
{
  "id": 1,
  "source": "ios",
  "createdAt": "2026-12-22T18:51:04+01:00",
  "statusId": 1,
  "status": "new",
  "statusLabel": "New",
  "paymentStatus": "unpaid",
  "paymentCode": "bank",
  "paymentMethod": "English bank",
  "shippingCode": "gls",
  "shippingMethod": "English gls",
  "totalCents": 2950,
  "currency": "EUR",
  "items": [
    {
      "id": 1,
      "title": "Knjiga 1",
      "quantity": 1,
      "image": "https://covers.test/books/1.webp",
      "priceCents": 2500,
      "lineTotalCents": 2500
    }
  ],
  "totals": [
    {"code": "subtotal", "valueCents": 2500},
    {"code": "shipping", "valueCents": 450},
    {"code": "total", "valueCents": 2950}
  ],
  "shippingAddress": {
    "firstName": "Ana",
    "lastName": "Anić",
    "address": "Trg 2",
    "zip": "10000",
    "city": "Zagreb",
    "country": "Croatia",
    "phone": "0912345678",
    "email": "ana@example.test"
  },
  "billingAddress": {
    "firstName": "Ana",
    "lastName": "Anić",
    "address": "Ilica 1",
    "zip": "10000",
    "city": "Zagreb",
    "country": "Croatia",
    "phone": "0912345678",
    "email": "ana@example.test",
    "company": "Test",
    "oib": "12345678901"
  },
  "locker": null,
  "tracking": {"carrier": "gls", "number": null, "url": null, "statusCode": null, "status": null, "updatedAt": null}
}
```

`GET /orders` vraća niz objekata istog oblika kao `order` iz odgovora na stvaranje. Kupac vidi sve izvore za vlastiti `user_id`. Narudžba bez vlasnika može se pojaviti samo uz potvrđen e-mail kupca jednak adresi računa. Podudaranje s e-mailom na narudžbi drugog prijavljenog kupca ne daje pristup. Bez prijave vraća se 401, a za tuđu ili nepostojeću narudžbu 404. Sam token gosta ne daje pristup popisu ni detaljima računa.

Povijesna stavka čuva naslov i cijenu iz narudžbe. Naslovnica se učitava iz današnjeg kataloga i može nedostajati. Adresa u detalju koristi objedinjeno polje `address`. Kod paketomata `locker` je spremljeni tekst lokacije i identifikatora iz webshopa. U obračunu je to strukturirani objekt. `tracking` sadrži dostupne podatke postojećeg sustava praćenja. `POST /orders/{id}/tracking` osvježava ih kod podržanog dostavljača. Ako broj još ne postoji, očekuj 409 `tracking_unavailable`, a kod problema s dostavljačem 503 `carrier_unavailable`.

Ponavljanje kupnje vraća `{"items":[],"unavailableIds":[1]}` ako je jedina knjiga rasprodana. Svaki dostupni element u `items` sadrži `id`, `quantity` ograničen današnjom zalihom i `book` u formatu kartice iz kataloga. Prije uvrštavanja prikaži razlike u količinama i cijeni.

### Statusi

`source` je `web` za postojeće i nove web narudžbe ili `ios` za ovu mobilnu rutu. `android` je predviđen za buduću upotrebu. Izvor postavlja poslužitelj. Prikazan je u popisu, filtru i detalju u postojećoj administraciji.

| `statusId` | `status` | `paymentStatus` |
| --- | --- | --- |
| 1 | `new` | `unpaid` |
| 2 | `awaiting_payment` | `unpaid` |
| 3 | `paid` | `paid` |
| 4 | `send` | `paid` uz uspješnu transakciju ili narudžbu u cijelosti plaćenu bonom, inače `unknown` |
| 5 | `canceled` | `cancelled` |
| 6 | `refunded` | `refunded` |
| 7 | `declined` | `declined` |
| 8 | `unfinished` | `pending` |
| Ostali | `unknown` | `unknown` |

`statusLabel` je lokalizirana oznaka za prikaz. Polje `paymentStatus` izvodi se iz statusa narudžbe i evidentiranih transakcija. Za `unknown` prikaži da podatak o plaćanju nije dostupan. U tijeku kartičnog plaćanja mjerodavan je `state` iz provjere pokušaja.

### Obrada pogrešaka

Primjer odgovora HTTP 422 na prazno tijelo uz valjani ključ

```json
{
  "message": "Provjerite unesene podatke.",
  "code": "validation_failed",
  "errors": {"billingAddress": ["Polje adresa računa je obvezno."], "terms": ["Polje uvjeti kupnje je obvezno."]}
}
```

Kod zasebne validacije adrese ključevi u `errors` mogu biti izravno `firstName`, `city` i druga polja adrese. Opće greške uključuju 400 `invalid_request`, 401 `unauthenticated`, 403 `forbidden`, 404 `not_found`, 405 `method_not_allowed`, 415 `json_required`, 422 `invalid_idempotency_key` ili `validation_failed`, 429 `rate_limited` te `unavailable` za neočekivane probleme. Na 409 `total_changed`, `voucher_changed`, `stock_unavailable` ili `payment_unavailable` ponovi obračun i prije nove kupnje zatraži potvrdu korisnika. Kod nepoznatog ishoda najprije oporavi izvornu narudžbu.

## Kartice u aplikaciji i CorvusFrame

Za izravno kartično plaćanje koristi se `paymentCode = "corvus"`. Laravel čita spremljenu narudžbu iz tablice `orders`. Iz te narudžbe uzima iznos i podatke za račun. Za svaki pokušaj dodjeljuje zaseban broj `IOS-…` i od CorvusPaya dobiva `payment_id`. iOS prima taj identifikator kao `paymentId`. Kartične podatke kupac unosi samo u CorvusFrame. Mobilni API ne prima PAN, CVV, token spremljene kartice ni proizvoljni iznos naplate.

Mobilna integracija u ovom izdanju radi samo u testnom okruženju. Apple Pay nije ponuđen kroz ovaj obrazac. Ugovor i način aktivacije za izvorni iOS treba potvrditi s CorvusPayom. Web i dalje koristi svoje administratorske postavke za kartice i digitalne novčanike.

### Zahtjevi

Sve tri rute zahtijevaju HTTPS, `Accept: application/json`, `Content-Type: application/json` i pristup narudžbi. Prijavljeni kupac šalje `Authorization: Bearer …`, a gost `X-Order-Token` koji je dobio pri naručivanju. `Accept-Language` može biti `hr` ili `en`, zadano je `hr`. Pošalji samo JSON u tijelu zahtjeva. Skupina plaćanja ima zajedničko ograničenje od 20 poziva u minuti uz opće ograničenje mobilnog API-ja.

| Metoda i putanja | Obavezni podaci | Odgovor |
| --- | --- | --- |
| `POST /api/mobile/payments/corvus/{orderId}/initialize` | `Idempotency-Key` u zaglavlju, tijelo `{}` | Aktivni pokušaj ili njegov zadnji ishod. Samo stanje `ready` vraća podatke za SDK. |
| `POST /api/mobile/payments/corvus/{orderId}/confirm` | Šest znakovnih polja iz SDK-a | Nakon provjere rezultata server provjerava status naplate kod CorvusPaya. |
| `POST /api/mobile/payments/corvus/{orderId}/status` | `{}` | Provjera bez povratne poruke SDK-a, uključujući oporavak nakon prekida. |

`orderId` je pozitivan cijeli broj iz odgovora checkouta. Ključ inicijalizacije neka bude novi UUID za pojedini pokušaj. Dopušteno je 16 do 128 znakova iz skupa `A–Z a–z 0–9 . _ : -`. Ponovi isti ključ ako se izgubi odgovor. Dok je jedan pokušaj aktivan, drugi ključ ne stvara novu naplatu.

### Tijek za SwiftUI

1. Kreiraj narudžbu, trajno spremi njezin ID i ključ inicijalizacije. Token gosta i pristupni token čuvaj u Keychainu. Pri odabiru kartice pozovi `initialize`. Ne šalji iznos.
2. Kada stigne `ready`, postavi `CorvusWallet.environment = .test` prije `load(config:)`. Koristi `CorvusFrameView` iz službenog SDK-a, dodijeli delegat, `publicKey` iz odgovora, stil, `cvvOnly = false`, jezik sučelja, `show3DSInFullScreen = true` i `sessionToken = nil`. SDK upravlja visinom prikaza.
3. Čekaj `onCardReady(true)`. Prije poziva `await corvusFrameView.finishPayment(paymentId: paymentId)` trajno zabilježi da je predaja pokrenuta i onemogući višestruki dodir. Pozovi ga samo jednom za taj pokušaj i prije `expiresAt`.
4. U `onCardPaymentResult` pošalji sva polja za `confirm` točno kako ih je SDK vratio. Sačuvaj prazne nizove i razmake. Prikaži uspjeh samo ako Laravel vrati `state = "paid"`.
5. Nakon povratka s 3DS-a, gubitka mreže, zatvaranja aplikacije ili obrasca bez rezultata pozovi `status`. Za `202` pričekaj barem pet sekundi pa provjeri ponovno uz sve dulje razmake. Ako je inicijalizacija jedino što je pokrenuto, izgubljeni odgovor možeš dohvatiti ponavljanjem `initialize` s istim ključem. Ako je `finishPayment` već pozvan ili to nije sigurno, provjeravaj samo `status`.
6. Za novi pokušaj na istoj narudžbi zahtijevaj `canRetry = true`, izričitu odluku kupca i novi UUID. Laravel ponovno provjerava zalihu. Po isteku razdoblja za ponavljanje ili nakon oslobađanja poklon-bona potreban je novi obračun i narudžba. Prije toga prethodni pokušaj mora imati potvrđen konačni ishod.

Primjer odgovora na `initialize`, HTTP 200. Vrijednosti za SDK su ilustrativne.

```json
{
  "orderId": 401,
  "attemptId": 12,
  "state": "ready",
  "amountCents": 1230,
  "currency": "EUR",
  "expiresAt": "2026-12-22T18:45:00+01:00",
  "canRetry": false,
  "paymentId": "ip_example",
  "publicKey": "PK_test_example",
  "environment": "test"
}
```

Primjer tijela `confirm` za prekid veze. Kod uspjeha se šalje `"status": "ok"`, prazan `errorCode` i stvarne vrijednosti `approvalCode`, `signature` i `displayMessage` iz SDK-a.

```json
{
  "paymentId": "ip_example",
  "status": "nok",
  "errorCode": "1826",
  "displayMessage": "",
  "signature": "",
  "approvalCode": ""
}
```

Primjer odgovora na `confirm` ili `status`, HTTP 202. Nakon potvrđene uplate isti skup polja dolazi uz HTTP 200 i `"state": "paid"`.

```json
{
  "orderId": 401,
  "attemptId": 12,
  "state": "pending",
  "amountCents": 1230,
  "currency": "EUR",
  "expiresAt": "2026-12-22T18:45:00+01:00",
  "canRetry": false
}
```

`attemptId` je lokalni cijeli broj. `amountCents` je cijeli broj eurocenta, `expiresAt` je lokalni rok rezervacije u ISO 8601 s vremenskom zonom. Dok pokušaj nije kreiran, `attemptId` i `expiresAt` mogu biti `null`.

| `state` | HTTP | Značenje |
| --- | --- | --- |
| `uninitialized` | 200 | Pokušaj još nije kreiran. |
| `initializing` | 202 | Server je preuzeo zahtjev za inicijalizaciju. |
| `ready` | 200 | SDK može preuzeti obrazac iz odgovora na `initialize`. |
| `pending` | 202 | Ishod je nejasan ili još nije potvrđen. Rezervacija ostaje aktivna. |
| `paid` | 200 | Poslužitelj je potvrdio plaćanje, daljnja naplata nije dopuštena. |
| `declined` | 200 | CorvusPay potvrdio odbijanje. |
| `cancelled` | 200 | CorvusPay potvrdio poništenje. |
| `failed` | 200 | Inicijalizacija nije isporučila upotrebljiv ID. |
| `expired` | 200 | Pokušaj je sigurno istekao. |

Kôd 200 označava uspješan dohvat ishoda. Stanje naplate čita se iz `state`. Za pogrešan potpis ili tuđi `paymentId` primjer odgovora HTTP 422 glasi `{"code":"invalid_payment_result","message":"Rezultat plaćanja nije valjan."}`. U tom slučaju zatraži `status` prije bilo kakve daljnje odluke. Ostali kodovi obuhvaćaju 404 `not_found` za nedostupnu narudžbu, 409 `stock_unavailable`, `payment_unavailable`, `invalid_payment_method`, `attempt_superseded`, `voucher_expired`, 422 `invalid_idempotency_key`, `invalid_billing_address`, `validation_failed`, 429 `rate_limited` te 503 `corvus_unavailable`.

### Potvrda naplate i rezervacije

- Laravel šalje potpisani JSON verzije 1.6 putem mTLS-a na `https://wallet.test.corvuspay.com/api/js/1.0/init-payment`. `require_complete = false` označava izravnu naplatu. Ne spremaju se kartice. Samo u zahtjevu prema CorvusPayu iznos je decimalni niz u eurima.
- Za uspješni SDK rezultat provjerava se HMAC-SHA256 nad abecedno poredanim parovima naziva i vrijednosti pet izvornih polja bez `signature`. Nepotpisani `nok` može samo pokrenuti provjeru. Kodovi 1826 i 1827 mogu označavati nepoznat ishod.
- Zahtjev prema CPS-u `https://testcps.corvus.hr/status` koristi mTLS i format 1.6 iz priručnika za trgovce. Potrebni su odgovarajući broj pokušaja, EUR (978), iznos u centima, završeno stanje `completed`, kôd 0 i odobrenje koje se podudara s potpisanim rezultatom kada je dostupan. Predautorizacija, nedostupan CPS, nevaljani XML i proturječni odgovori ostaju na provjeri.
- `orders` i `order_transactions` bilježe potvrđeni ishod. `corvus_payment_attempts` čuva zasebne pokušaje i šifrirani `payment_id`. Laravelov postojeći završetak checkouta preuzima zalihu i red e-poruka samo jednom. Prije potvrde vrijedi nedovršeni status narudžbe 8, kod uplate 3, a kod konačno neuspjelog pokušaja 7.
- Naredba `php artisan checkout:reconcile` provjerava aktivne iOS rezervacije i istekle web rezervacije. Potvrđena odbijanja i poništenja oslobađaju zalihu. Istek bez izdavanja ID-a sigurno završava pokušaj. Ako je ID izdan, istek na uređaju sam po sebi ne može dokazati da naplate nema.
- Ako za odabranu web trgovinu nema čitljivog CPS certifikata ili konfiguriranog ključa, web pri završnom kliku provjerava sesiju, bon i zalihu te šalje vremenski ograničen potpisani obrazac bez nove rezervacije. Postojeću rezervaciju ne može zaobići. U tom načinu zadnji primjerak može se prodati drugom kupcu tijekom kartične naplate. Uz čitljive datoteke rezervacije se uključuju. Ako CPS tada ne potvrdi ishod, zaliha ostaje rezervirana do provjere. To ne uključuje mobilno kartično plaćanje.
- Za CPS 930 (transakcija nije pronađena) traže se dvije odgovarajuće provjere u razmaku od najmanje minute nakon isteka rezervacije i mogućnosti naplate. Web koristi potpisani `best_before` i pohranjenu vezu s trgovinom. Mobilni API dodatno zahtijeva potvrđeni najdulji životni vijek `paymentId`. Bez te potvrde ili u slučaju nejasnog ishoda rezervacija ostaje do potvrde. Operater treba provjeriti sporni broj pokušaja u Merchant Portalu i kod CorvusPaya.

### Postavljanje i test na iPhoneu

Pokreni migracije `2026_12_22_110000_create_checkout_reservations.php` i `2026_12_22_130000_create_corvus_payment_attempts.php` u zasebnoj testnoj bazi. Osiguraj stabilan Laravelov `APP_KEY`, PHP cURL, SimpleXML, ispravan sat, HTTPS, scheduler i izvanjski promet samo prema odgovarajućim CorvusPay adresama za ovu integraciju. Koristi testni poslužitelj odvojen od stvarne baze, s presretanjem pošte i isključenim stvarnim slanjem paketa.

| Postavka poslužitelja | Namjena |
| --- | --- |
| `MOBILE_CORVUS_ENABLED` | Zadano isključeno. Postavi na `true` u izdvojenom testnom sustavu. Aplikacija u okruženju `production` odbija inicijalizaciju. |
| `MOBILE_CORVUS_TEST_STORE_ID`, `MOBILE_CORVUS_TEST_PUBLIC_KEY`, `MOBILE_CORVUS_TEST_SECRET` | ID trgovine, javni ključ za Frame s prefiksom `PK_test_` i pripadajući poslužiteljski ključ. |
| `MOBILE_CORVUS_TEST_CERT`, `MOBILE_CORVUS_TEST_KEY`, `MOBILE_CORVUS_TEST_PASSWORD` | Apsolutna putanja PEM certifikata, opcionalna putanja izdvojenog privatnog ključa i eventualna lozinka. Čuvati izvan javne mape i repozitorija. |
| `MOBILE_CORVUS_TEST_PAYMENT_TTL_SECONDS` | Zadano 0. Unesi zajamčenu gornju granicu u sekundama tek nakon potvrde CorvusPaya. |
| `CHECKOUT_RESERVATION_MINUTES` | Zadano 10. Web potpis vrijedi najviše 15 minuta. |
| `WEB_CORVUS_TEST_CERT`, `WEB_CORVUS_TEST_KEY`, `WEB_CORVUS_TEST_PASSWORD` | Zasebni klijentski certifikat i opcionalni ključ i lozinka za provjeru web transakcija. Za web produkciju postoji isti skup s `PRODUCTION` umjesto `TEST`. |
| `MOBILE_CORVUS_PRODUCTION_*` | Rezervirane varijable `STORE_ID`, `PUBLIC_KEY`, `SECRET`, `CERT`, `KEY`, `PASSWORD`. Same ne mogu aktivirati naplatu u produkciji. |

Od CorvusPaya zatraži aktivaciju testnog CorvusFramea za iOS, pripadajuće podatke trgovine i certifikat za oba API-ja, dopuštenje za CPS status, potvrdu isteka ID-a, primjere potpisanog rezultata SDK-a i XML odgovora za nepostojeću, odbijenu i poništenu transakciju. Potvrdi testne kartice i 3DS scenarije, uvjete registracije aplikacije i zasebne preduvjete za Apple Pay.

Na fizičkom iPhoneu u zasebnoj testnoj verziji aplikacije koristi HTTPS adresu tog poslužitelja i SDK u načinu `.test`. Provjeri uspjeh, odbijanje, prekid 3DS-a, nestanak mreže poslije slanja i ponovni ulazak u aplikaciju. U administraciji i testnoj bazi provjeri jednu prodaju, točan iznos, jednokratnu promjenu zalihe i dva zapisa u redu za poštu. Produkcijsko uključenje mobilne naplate zahtijeva zasebnu promjenu implementacije i provjeru stvarnih ugovornih postavki nakon prolaska tih proba.

Automatizirane testove pokreće `php83 vendor/bin/phpunit --filter MobileCorvusTest` na SQLiteu u memoriji sa simuliranim HTTP odgovorima i e-poštom. Stvarni mTLS, format potpisa koji vraća ugovoreni SDK, odgovore CPS-a i 3DS još treba potvrditi u testnom sustavu pružatelja usluge.

Službeni izvori su [iOS SDK](https://github.com/corvuspay/iOS-sdk), [CorvusFrame za iOS](https://github.com/corvuspay/iOS-sdk/blob/main/CorvusFrame.md), [inicijalizacija, potpis i certifikat](https://github.com/corvuspay/corvus-frame-integration-doc) i [CorvusPay Integration Manual](https://cps.corvuspay.com/documentation/documents/CorvusPay_IntegrationManual.pdf), poglavlja 3.4.2, 4.1.10, 5 i 6.3.11.

## Zajednička zaliha i administracija

Web i iOS rade s istim tablicama `orders`, `order_products`, `order_total` i `order_transactions`. Web traži rezervaciju POST zahtjevom iz zaštićene sesije pri predaji prema CorvusPayu. Potpisani obrazac nastaje nakon uspješne rezervacije. iOS rezervira pri upisu kartične narudžbe. Oba kanala provjeravaju količine unutar transakcije. Drugi kupac ne može uzeti rezervirani primjerak. Ponovljeni zahtjev ne produljuje postojeću rezervaciju.

Rezervacija se uklanja pri dovršenju ili nakon potvrđenog neuspjeha. Sam prolazak roka ne vraća knjigu u prodaju. Za vrijeme provjere naplate administracija odbija uređivanje i ručne promjene statusa s HTTP 409, uključujući skupne izmjene. Otvorene slučajeve provjeri u Merchant Portalu. Nakon 30 minuta od isteka naredba bilježi upozorenja s ID-jevima narudžbi. Nemoj ručno brisati rezervacije s nepoznatim ishodom.

## Priprema testnog poslužitelja

Potrebna je zasebna kopija sheme webshopa s testnim zapisima i aktivnim korisnicima kupaca. Provjeri ranije migracije za Sanctum (`2019_12_14_000001_create_personal_access_tokens_table.php`), korisničke podatke, prijevode, bonove, `checkout_processed_at` i `order_notification_deliveries`. Pregledaj `php artisan migrate:status` na testnoj instanci. Nakon provjere veze na izoliranu bazu i ostalih neriješenih migracija primijeni sljedeće migracije iz `database/migrations` redoslijedom datuma.

| Datoteka | Učinak |
| --- | --- |
| `2026_12_22_100000_create_customer_addresses_and_favorites.php` | Adrese, favoriti, kućni broj i polja kupca |
| `2026_12_22_101000_create_mobile_watches.php` | Pretrage, praćenja i dosadašnja podudaranja |
| `2026_12_22_110000_create_checkout_reservations.php` | Izvor narudžbe, sažeci ključa, zahtjeva i tokena te zajedničke rezervacije. Na starijoj shemi dodaje nedostajuće `payment_state`, `shipping_state`, `birthday_year`, `napomena` i `locale`. Ta polja ostaju i pri povratu migracije radi očuvanja web podataka |
| `2026_12_22_130000_create_corvus_payment_attempts.php` | Pokušaji kartičnog plaćanja |
| `2026_12_22_140000_create_mobile_banners.php` | Banneri naslovnice |
| `2026_12_22_150000_create_mobile_notifications.php` | Uređaji, postavke, privole i simulacije obavijesti |

- Postavi zasebne `APP_URL`, `APP_KEY`, `APP_ENV`, `APP_DEBUG=false`, bazu, predmemoriju i redove. `MOBILE_WEB_URL` određuje osnovnu HTTPS adresu poveznica. Postavi važeće vremenske zone, aktivnu valutu EUR i testne postavke dostave, područja, metoda i statusa webshopa. Za testne integracije koristi probne račune ili simulacije. Odvoji predmemoriju i radnike od produkcije. Presretni e-poštu testnim sandučićem i onemogući stvarne pošiljke, vanjske kampanje i naplate.
- Nakon promjena osvježi konfiguraciju testnog sustava. Za normalan rad Laravelov raspored pokreće se svake minute. `checkout:reconcile` radi svaku minutu, a `mobile:check-orders` i `mobile:check-follows` svakih pet minuta. Postojeći `orders:send-notifications` obrađuje red potvrda. U izolaciji pokreći samo potrebne naredbe uz presretanje pošte. APNs je lokalna simulacija.
- Na fizičkom iPhoneu potreban je zaseban testni build s pouzdanim HTTPS certifikatom i adresom testnog API-ja. Provjeri stvarnu osnovnu adresu prije unosa testnih podataka. Lokalna HTTP adresa simulatora nije prikladna za privatne rute. Ne testiraj putem zadanog javnog poslužitelja. Prođi oba jezika, gosta, prijavu, 2FA, odabir paketomata, korekciju cijene, kartične scenarije i ponovno otvaranje narudžbe.
- Prije produkcije potvrdi ponašanje zaključavanja na stvarnoj verziji InnoDB-a, vremenska ograničenja i potpise kod pružatelja, obradu zakašnjelih web naplata, isporuku u testni sandučić te vidljivost rezervacija i narudžbi u administraciji. Za web provjeru statusa potrebna je odgovarajuća konfiguracija klijentskog certifikata. Nedostupna provjera može ostaviti primjerak rezerviranim.

### Ponavljanje izoliranih provjera

Iz korijena repozitorija, s testnim postavkama i bez produkcijskog konfiguracijskog cachea

```sh
APP_ENV=testing APP_URL=http://antlaravel.test DB_CONNECTION=sqlite DB_DATABASE=:memory: MAIL_MAILER=array CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php83 vendor/bin/phpunit --do-not-cache-result --filter Mobile
bash tests/Integration/reservation-race.sh sqlite
```

Ukloni `--filter Mobile` za cijeli paket. `APP_URL` u toj naredbi prati postojeće testove web poveznica. Test konkurentnosti pokreće odvojene procese za web i aplikaciju u oba redoslijeda. Za provjeru lokalnog InnoDB-a postoji `bash tests/Integration/reservation-race.sh mariadb` koji traži instaliranu MariaDB i mogućnost stvaranja privremenog Unix socketa. Tijekom ove provjere okruženje je odbilo otvaranje socketa. Rezultat sa SQLiteom ne potvrđuje zaključavanje InnoDB-a.

## Pregled izmijenjenih datoteka

Popis obuhvaća nove i dorađene datoteke ovog zadatka u odnosu na početno stanje radne kopije. Prethodne lokalne izmjene izvan zadatka izostavljene su. Spoji putanju direktorija i ime datoteke unutar repozitorija.

| Direktorij | Datoteke |
| --- | --- |
| `app/Console` | `Kernel.php` |
| `app/Console/Commands` | `CheckMobileFollows.php`, `CheckMobileOrders.php`, `ReconcileCheckoutReservations.php` |
| `app/Exceptions` | `MobileException.php` |
| `app/Http` | `Kernel.php` |
| `app/Http/Controllers/Api/Mobile` | `AddressController.php`, `AuthController.php`, `AvailabilityController.php`, `BlogController.php`, `BookDetailController.php`, `BookListController.php`, `CategoryController.php`, `CorvusController.php`, `DeviceController.php`, `FavoriteController.php`, `HomeController.php`, `InformationController.php`, `MobileBook.php`, `MobileBookContent.php`, `MobileContent.php`, `MobileReview.php`, `OrderController.php`, `ProfileController.php`, `QuoteController.php`, `SubmitReviewController.php`, `WatchController.php` |
| `app/Http/Controllers/Back` | `OrderController.php` |
| `app/Http/Controllers/Back/Marketing` | `MobileBannerController.php`, `MobilePushController.php` |
| `app/Http/Controllers/Front` | `CheckoutController.php`, `CustomerController.php` |
| `app/Http/Middleware` | `MobileAuth.php`, `MobileJson.php` |
| `app/Models` | `CorvusPaymentAttempt.php`, `MobileBanner.php`, `MobileWatch.php` |
| `app/Models/Back/Orders` | `Order.php` |
| `app/Models/Front/Checkout` | `GeoZone.php`, `Order.php`, `PaymentMethod.php`, `ShippingMethod.php` |
| `app/Models/Front/Checkout/Payment` | `Corvus.php` |
| `app/Models/Front/Checkout/Shipping` | `Gls.php` |
| `app/Notifications` | `MobileVerificationCode.php` |
| `app/Providers` | `AuthServiceProvider.php` |
| `app/Services` | `CheckoutFinalizationService.php`, `CheckoutStockService.php`, `GiftVoucherService.php` |
| `app/Services/Mobile` | `Catalogue.php`, `CategoryTree.php`, `CheckoutQuote.php`, `CorvusGateway.php`, `CorvusPayments.php`, `CustomerProfile.php`, `FakeApns.php`, `HomeBanners.php`, `LockerDirectory.php`, `MobilePush.php`, `NotificationPreferences.php`, `OrderAccess.php`, `PlaceOrder.php`, `QuoteCart.php`, `RichContent.php`, `WatchMatches.php` |
| `config` | `cache.php`, `mobile.php`, `mobile_corvus.php` |
| `database/migrations` | `2026_12_22_100000_create_customer_addresses_and_favorites.php`, `2026_12_22_101000_create_mobile_watches.php`, `2026_12_22_110000_create_checkout_reservations.php`, `2026_12_22_130000_create_corvus_payment_attempts.php`, `2026_12_22_140000_create_mobile_banners.php`, `2026_12_22_150000_create_mobile_notifications.php` |
| `docs` | `mobile-checkout-api.md`, `mobile-content-api.md` |
| `resources/lang` | `hr.json` |
| `resources/lang/en` | `mobile.php` |
| `resources/lang/hr` | `mobile.php`, `validation.php` |
| `resources/views/back/layouts/partials` | `sidebar.blade.php` |
| `resources/views/back/marketing/mobile-banners` | `edit.blade.php`, `index.blade.php` |
| `resources/views/back/marketing/mobile-push` | `index.blade.php` |
| `resources/views/back/order` | `edit.blade.php`, `index.blade.php`, `show.blade.php` |
| `resources/views/back/order/partials` | `mobile-billing.blade.php` |
| `resources/views/front/checkout/payment` | `corvus.blade.php`, `forward-corvus.blade.php` |
| `routes` | `api.php`, `customer-favorites.php`, `mobile-accounts.php`, `mobile-banners.php`, `mobile-corvus.php`, `mobile-orders.php`, `mobile-push-admin.php`, `mobile-quote.php`, `web.php` |
| `tests` | `TestCase.php` |
| `tests/Feature` | `BoxNowShippingTest.php`, `CreatesMobileCustomers.php`, `MobileAccountTest.php`, `MobileAvailabilityTest.php`, `MobileBannerAdminTest.php`, `MobileBannerTest.php`, `MobileBlogTest.php`, `MobileBookDetailTest.php`, `MobileBookListTest.php`, `MobileCategoryTest.php`, `MobileContentTest.php`, `MobileCorvusTest.php`, `MobileDeliveryTest.php`, `MobileFollowsTest.php`, `MobileHomeTest.php`, `MobileInformationTest.php`, `MobileLatestReviewsTest.php`, `MobileOrderTest.php`, `MobilePushAdminTest.php`, `MobilePushTest.php`, `MobileQuoteTest.php`, `MobileQuoteTestCase.php`, `MobileTestCase.php`, `WoltDriveServiceTest.php` |
| `tests/Integration` | `reservation-race.php`, `reservation-race.sh` |
