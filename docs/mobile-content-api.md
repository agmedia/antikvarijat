# Biblos mobilni API za katalog, sadržaj i obavijesti

Za SwiftUI vrijedi prefiks `/api/mobile`. [Račun, favoriti, košarica, narudžbe i kartice](mobile-checkout-api.md) imaju isti jezični ugovor. Primjeri detalja knjige i članka dobiveni su iz HTTP odgovora na izoliranoj testnoj bazi. Naslovi, mediji, ID-jevi i datumi u primjerima služe testiranju dekodera.

## Jezik i kompatibilnost

- Pošalji `Accept: application/json` i `Accept-Language: hr` ili `Accept-Language: en` sa svakim zahtjevom, uključujući prijavu, checkout i potvrde. Bez podržanog jezika zadani je `hr`. Za tijelo koristi `Content-Type: application/json`. Koristi HTTPS.
- Odgovor, uključujući pogreške, sadrži `Content-Language` s odabranim jezikom sučelja i `Vary: Accept-Language`. Pri promjeni jezika u aplikaciji odvoji lokalnu predmemoriju i ponovi dohvat. Privatni odgovori, pogreške i izmjene imaju `Cache-Control: private, no-store`. Dostupnost se također ne sprema.
- `contentLanguage` na vrhu detalja opisuje jezik glavnog teksta. Ako engleski opis nedostaje, `Content-Language: en` i `"contentLanguage":"hr"` mogu se pojaviti zajedno. Naslov, uvod, opis i oznake imaju zasebne prijevode i zamjenske vrijednosti. Imena autora i izvorni naslovi ostaju onakvi kakvi su uneseni u webshopu. Engleski naslov knjige dolazi samo iz popunjenog polja `name_en`.
- Prethodni format ostaje u odgovoru. Za prikaz odaberi `richContent` ako postoji i ima blokova. Inače koristi `content` ili `description` za knjigu, odnosno `sections` za članak i informacije. Prikaži sadržaj jednom. Toleriraj nepoznata polja i vrste blokova. ID-jevi su cijeli brojevi, a stranice počinju od 1. Za iznose koristi `priceCents` u eurocentima. `price` i opcionalni `oldPrice` ostaju tekst spreman za prikaz.
- Opće ograničenje je 60 zahtjeva u minuti uz dodatna ograničenja pojedinih ruta. Na HTTP 429 poštuj `Retry-After`. Stari javni odgovori, primjerice 404, mogu sadržavati samo `{"message":"Traženi sadržaj nije pronađen."}` ili `{"message":"The requested content was not found."}`. Validacija vraća 422 s `message` i po potrebi `errors` ili `code`. Za privatne rute obradi i `code` prema ugovoru za checkout.

## Javni pozivi

| Metoda i putanja | Podaci |
| --- | --- |
| GET `/home` | `newest` i `featured` s do 12 kartica svaki, opcionalni `banners` |
| GET `/categories` | `categories` s `title`, `path` i opcionalnim nizom `children` |
| GET `/books` | `books`, `hasMore`, do 20 kartica po stranici |
| GET `/books/{id}` | Detalj knjige s karticom `book` |
| GET `/contributors?kind=authors` | `kind` je `authors` ili `publishers`, opcionalni `q` i `page`. Do 30 stavki `items` s `id` i `title`, te `hasMore` |
| GET `/availability?ids=7,13` | 1–60 pozitivnih ID-jeva. `items` s `book` i `quantity` redoslijedom upita. Duplikati i nedostupni naslovi se izostavljaju |
| GET `/blog?page=1` | Do 9 sažetaka u `posts` te `hasMore` |
| GET `/blog/{id}` | Sažetak i detalji na vrhu JSON-a |
| GET `/information/{slug}` | `o-nama`, `dostava`, `uvjeti-kupnje`, `nacini-placanja`, `faq`, `otkup-knjiga` |
| GET `/reviews/latest` | Do 5 stavki `items`, svaka ima `book` i `review` |
| GET `/reviews?page=1` | Do 15 istih stavki i `hasMore` |
| GET `/books/{id}/reviews?page=1` | `count`, `average`, `distribution` od 5 prema 1, `reviews` do 6, `hasMore`, `canSubmit` |
| POST `/books/{id}/reviews` | Predaja komentara i eventualna potvrda koda |

### Kategorije i pretraga

Primjer engleskog odgovora na `/categories` sa zadržanom putanjom

```json
{"categories":[{"title":"History","path":"knjige/povijest","children":[{"title":"Croatia","path":"knjige/povijest/hrvatska"}]}]}
```

U `category` prenesi točan `path`. Sačuvaj postojeće identifikatore između jezika. Posebne putanje su `knjige`, `zemljovidi-i-vedute` i `snizenja`. Pretraga prihvaća `q` do 120 znakova, `page`, `category`, `authorId`, `publisherId`, `minPrice` i `maxPrice` u centima te `yearFrom` i `yearTo` od 1000 do tekuće godine. Za svaku novu kombinaciju filtara vrati se na prvu stranicu.

Primjer je `GET /api/mobile/books?q=Lovac%20u%20%C5%BEitu&sort=relevance&page=1`. Kod upita `sort=relevance` daje prednost točnom ISBN-u bez razmaka i crtica, zatim točnom naslovu, početku naslova i ostalim podudaranjima. Pretražuju se i spremljeni engleski naslovi. Izjednačene rezultate razvrstava datum pa ID silazno. Dostupni su i `newest` (zadano), `popular`, `priceAsc` i `priceDesc`. Bez upita `relevance` koristi redoslijed novih knjiga.

### Detalj knjige

Primjer `GET /books/7` uz `Accept-Language: en` za knjigu bez engleskog opisa

```json
{
  "book": {
    "id": 7,
    "title": "Naslov",
    "author": "Robert",
    "image": "https://covers.test/cover.webp",
    "webUrl": "https://www.antikvarijat-biblos.hr/knjige/naslov",
    "price": "15,00 €",
    "priceCents": 1500,
    "oldPrice": "20,00 €"
  },
  "webUrl": "https://www.antikvarijat-biblos.hr/knjige/naslov",
  "richContent": [
    {
      "type": "paragraph",
      "text": "Prvi & drugi.",
      "runs": [{"text": "Prvi & drugi.", "bold": false, "italic": false}]
    },
    {
      "type": "paragraph",
      "text": "Treći red.",
      "runs": [{"text": "Treći red.", "bold": false, "italic": false}]
    }
  ],
  "contentLanguage": "hr",
  "authorId": 1,
  "publisherId": 2,
  "description": "Prvi & drugi.\nTreći red.",
  "content": [{"type": "paragraph", "text": "Prvi & drugi."}, {"type": "paragraph", "text": "Treći red."}],
  "linkedBooks": [],
  "moreByAuthor": [],
  "specs": [
    {"key": "publisher", "label": "Publisher", "value": "Matica"},
    {"key": "translator", "label": "Translator", "value": "Ana"},
    {"key": "year", "label": "Year of publication", "value": "2002"},
    {"key": "dimensions", "label": "Dimensions", "value": "12 x 20 cm"},
    {"key": "isbn", "label": "ISBN", "value": "9781234567897"}
  ],
  "images": ["https://covers.test/cover.webp", "https://covers.test/first.webp", "https://covers.test/end.webp"],
  "quantity": 2
}
```

Kartica `book` ista je i u popisima, preporukama, dostupnosti i ponovnoj kupnji. `webUrl` je i na vrhu detalja. `authorId` ili `publisherId` mogu biti `null`. `linkedBooks` zadržava postojeći popis prepoznatih knjiga iz opisa, a `moreByAuthor` sadrži do osam drugih naslova. Objavljene slike dolaze u `images`. Dok je zadnji primjerak rezerviran, detalj se i dalje može otvoriti s `quantity: 0`. Nakon prodaje detalj može biti 404. Prije potvrde kupnje zatraži novi obračun.

U `specs` se izostavljaju nepopunjene vrijednosti. Za programski odabir koristi `key`. Podržane su vrijednosti `publisher`, `translator`, `year`, `origin`, `pages`, `dimensions`, `script`, `language`, `condition`, `binding`, `isbn`, `code`, `delivery` i `anchorPrice`. `label` i `value` su tekst za prikaz, uključujući lokalizirano stanje, uvez i obavijest o roku isporuke. `anchorPrice` ostaje tekst povijesne cijene webshopa.

## Formatirani sadržaj

`richContent` je uređeni niz blokova iz izvornog HTML-a. Jedino je `type` obvezan. Zahvati za prikaz ovise o vrsti bloka.

| Vrsta | Polja i prikaz |
| --- | --- |
| `heading` | `level` od 1 do 6, `text`, `runs` |
| `paragraph`, `quote` | `text`, `runs`. Očuvaj znak novog retka unutar teksta |
| `listItem` | `text`, `runs` i cjelobrojni `number` samo za numerirani popis |
| `image` | `imageUrl`, opcionalni `alt` i `caption` |
| `table` | `rows` kao niz redaka tekstualnih ćelija, `hasHeader` za prvi redak |

Svaki element `runs` sadrži `text`, `bold` i `italic`. Spoji ih redom bez dodavanja razmaka. `text` cijelog bloka služi jednostavnijem prikazu. Prijelom `<br>` ostaje `\n`, prijelomi nastali uvlačenjem HTML-a postaju razmaci. Za vezu koristi opcionalni `bookId` ako je prepoznata jedinstvena javna knjiga ili otvori opcionalni `url`. Provjerava se do 200 različitih internih putanja po detalju. Samo apsolutne HTTPS adrese izlaze u poljima za veze i slike. Relativne putanje koriste `MOBILE_WEB_URL`, zadano `https://www.antikvarijat-biblos.hr`. Skripte, obrasci, skriveni sadržaj, ugrađene stranice i nesigurni protokoli uklanjaju se. Prikazuj kao podatke, bez izvršavanja HTML-a. Tablice čuvaju tekst ćelija, bez spajanja ćelija i stilova pojedinih riječi.

### Članak i uredničke preporuke

Sažetak članka ima `id`, `title`, `image`, `excerpt`, `date`, `dateISO` i `webUrl`. Datum objave ima prednost pred datumom izrade. `dateISO` je kalendarski datum `YYYY-MM-DD` bez vremenske zone. Ne pretvaraj ga u UTC. Ako nema datuma, oba polja mogu biti `null`. Slika i poveznica mogu biti `null` ako izvor nema valjan podatak.

Za usporedbu su pregledani [hrvatski članak o Salingeru](https://www.antikvarijat-biblos.hr/blog/jerome-david-salinger), [engleski prikaz](https://www.antikvarijat-biblos.hr/en/blog/jerome-david-salinger) i [stariji članak](https://www.antikvarijat-biblos.hr/blog/jd-salinger-povuceni-buntovnik). Fotografije između odlomaka ostaju na svojem mjestu. Poveznice unutar teksta, primjerice na „Lovca u žitu”, ostaju u `runs`. Uvod se dodaje ako već nije na početku teksta.

`relatedBooks` dolazi iz uredničkog odabira u zapisu članka. Za `products` uzima se do 20 jedinstvenih ID-jeva uredničkim redom i izostavljaju se nedostupni naslovi. Za `author` dolazi do 20 najnovijih dostupnih naslova odabranog autora. Bez odabira niz je prazan. Same poveznice u tekstu ne stvaraju dodatne preporuke. Sljedeći primjer koristi kratki testni članak s istim vrstama sadržaja i testnim ID-jevima.

```json
{
  "id": 1,
  "title": "Salinger",
  "image": null,
  "excerpt": "",
  "date": "03.08.2025.",
  "dateISO": "2025-08-03",
  "webUrl": "https://www.antikvarijat-biblos.hr/blog/jerome-david-salinger",
  "sections": [
    {
      "heading": "Knjige",
      "text": "Roman Lovac u žitu\nJ. D. Salinger\n\nPrvo izdanje\nCitat\n\nRoman\nNaslov Godina\nLovac u žitu 1951."
    }
  ],
  "contentLanguage": "hr",
  "richContent": [
    {
      "type": "heading",
      "level": 2,
      "text": "Knjige",
      "runs": [{"text": "Knjige", "bold": false, "italic": false}]
    },
    {
      "type": "paragraph",
      "text": "Roman Lovac u žitu\nJ. D. Salinger",
      "runs": [
        {"text": "Roman ", "bold": false, "italic": false},
        {
          "text": "Lovac u žitu",
          "bold": false,
          "italic": true,
          "url": "https://www.antikvarijat-biblos.hr/knjige/roman/1",
          "bookId": 1
        },
        {"text": "\n", "bold": false, "italic": false},
        {"text": "J. D. Salinger", "bold": true, "italic": false}
      ]
    },
    {
      "type": "image",
      "imageUrl": "https://www.antikvarijat-biblos.hr/media/foto.jpg",
      "alt": "Naslovnica",
      "caption": "Prvo izdanje"
    },
    {"type": "quote", "text": "Citat", "runs": [{"text": "Citat", "bold": false, "italic": false}]},
    {
      "type": "listItem",
      "number": 2,
      "text": "Roman",
      "runs": [{"text": "Roman", "bold": false, "italic": false}]
    },
    {"rows": [["Naslov", "Godina"], ["Lovac u žitu", "1951."]], "hasHeader": true, "type": "table"}
  ],
  "relatedBooks": [
    {
      "id": 1,
      "title": "Lovac u žitu",
      "author": "J. D. Salinger",
      "image": "https://covers.test/books/1.webp",
      "webUrl": "https://www.antikvarijat-biblos.hr/knjige/roman/1",
      "price": "20,00 €",
      "priceCents": 2000,
      "oldPrice": null
    }
  ]
}
```

### Informacije i recenzije

`GET /information/dostava` može vratiti sljedeći engleski odgovor. Putanja ostaje jednaka za oba jezika.

```json
{
  "title":"Shipping",
  "sections":[{"heading":"","text":"Croatia\nGLS"}],
  "contentLanguage":"en",
  "richContent":[{"type":"paragraph","text":"Croatia\nGLS","runs":[{"text":"Croatia\nGLS","bold":false,"italic":false}]}]
}
```

FAQ koristi objavljena pitanja za odabrani jezik ili prijevode na hrvatskim zapisima. Ako dio odgovora ostane na hrvatskom, `contentLanguage` je `hr`. Otkup koristi naslov i uvodne odlomke iz istih postavki kao webshop. Nedostupne, prazne i buduće stranice vraćaju 404.

Recenzija ima `id`, `name`, `rating`, `title` ili `null`, `body`, `verified` i `date`. Tekst kupca ostaje u izvornom jeziku. Primjer predaje

```json
{"reviewer_name":"Ana","reviewer_email":"ana@example.test","rating":5,"title":"Dobar izbor","body":"Knjiga je izvrsno očuvana."}
```

Ocjena je cijeli broj 1–5, sadržaj ima 10–5000 znakova, a naslov je opcionalan. Izostavi `website`. Nakon HTTP 202 `{"status":"code_required"}` ponovi isti zahtjev s dodatnim `"code":"012345"` iz poruke. HTTP 201 `{"status":"pending"}` znači da komentar čeka odobrenje. U izoliranim testovima slanje je simulirano.

## Banneri na mobilnoj naslovnici

`GET /api/mobile/home` uz postojeće `newest` i `featured` vraća i opcionalni niz `banners`. Aplikacija treba sakriti taj dio naslovnice ako polje nedostaje ili je niz prazan. Za hrvatski koristi `Accept-Language: hr`, a za engleski `Accept-Language: en`. Bez zaglavlja zadani je hrvatski.

Primjer dijela odgovora s jednim bannerom

```json
{
  "banners": [{
    "id": 12,
    "title": "Izbor iz povijesti",
    "subtitle": "Pogledajte nove naslove",
    "imageUrl": "https://www.antikvarijat-biblos.hr/media/povijest.jpg",
    "categoryPath": "knjige/povijest"
  }]
}
```

Svaki objekt ima cjelobrojni `id`, tekstualne `title` i `subtitle`, apsolutni HTTPS `imageUrl` i točno jednu poveznicu.

| Polje | Odredište |
| --- | --- |
| `categoryPath` | Filtrirani katalog s izvornom hrvatskom putanjom, neovisno o jeziku |
| `bookId` | Detalji dostupne knjige po cjelobrojnom ID-ju |
| `postId` | Detalji objavljenog članka po cjelobrojnom ID-ju |

### Postavljanje u administraciji

Nakon migracije `2026_12_22_140000_create_mobile_banners.php` aktivni administrator može uređivati bannere na `/admin/marketing/mobile-banners`. Migracija dodaje praznu tablicu `mobile_banners`. Prije migracije naslovnica izostavlja polje `banners`.

1. U izborniku Marketing otvori mobilne bannere i dodaj novi unos. Hrvatski naslov i slika su obvezni. Podnaslov je opcionalan.
2. Upiši punu HTTPS adresu slike ili postojeću putanju `media/...`. Poslužitelj za lokalne slike koristi postavku `MOBILE_WEB_URL`. Za engleski možeš zasebno zadati naslov, podnaslov i sliku. Prazna polja preuzimaju hrvatske vrijednosti.
3. Odaberi kategoriju ili upiši ID dostupne knjige ili aktivnog članka. Pri prikazu poslužitelj ponovno provjerava odredište. Rasprodane knjige, neobjavljeni članci i nevažeće kategorije skrivaju povezani banner. Popis kategorija čuva se u predmemoriji do 60 sekundi po jeziku.
4. Odredi redoslijed i po potrebi početak i završetak prikaza prema vremenu aplikacije. Aktiviraj unos. Manji broj ide prije većeg, a kod istog redoslijeda prvo ide manji ID.
5. Spremi i provjeri naslovnicu na oba jezika. Početak je uključen, a u trenutku završetka banner se skriva. Prazan datum znači da u tom smjeru nema ograničenja. Za privremeno skrivanje isključi aktivnost. Brisanje uklanja unos.

Izolirani testovi `MobileBannerAdminTest` i `MobileBannerTest` pokrivaju upravljanje, dozvole, validaciju, redoslijed, vremenski raspon, prijevode i dostupnost odredišta.

## Spremljene pretrage i praćenje knjiga

Sve putanje imaju prefiks `/api/mobile`. Pošalji `Authorization: Bearer <token>`, `Accept: application/json`, `Accept-Language: hr` ili `en` i `Content-Type: application/json` za tijelo zahtjeva. Spremljene pretrage, praćenja i favoriti odvojeni su popisi.

| Metoda | Spremljene pretrage | Praćenje | Odgovor |
| --- | --- | --- | --- |
| GET | `/searches?page=1` | `/follows?page=1` | 200, `{"items":[],"page":1,"hasMore":false}` |
| POST | `/searches` | `/follows` | 201, `{"item": {...}}`. Isti kriteriji ponovno vraćaju postojeći zapis uz 200. |
| GET | `/searches/{id}/books?page=1` | `/follows/{id}/books?page=1` | 200, `{"books":[],"hasMore":false}` s karticama kao na `/books` |
| PATCH | `/searches/{id}` | `/follows/{id}` | 200, `{"item": {...}}` nakon promjene `name` ili `notify` |
| DELETE | `/searches/{id}` | `/follows/{id}` | 200, `{"deleted":true}` |

ID u putanji je cijeli broj spremljenog zapisa. Popisi počinju stranicom 1 i vraćaju najviše 20 stavki. Za svaku pretragu ili praćenje možeš poslati proizvoljan naziv `name` do 100 znakova i `notify` kao logičku vrijednost. Izostavljeni `notify` ima vrijednost `true`. Za spremanje bez obavijesti pošalji `false`. Promijeni postavku postojećeg zapisa pozivom PATCH, primjerice `{"notify":false}`. Za promjenu samih kriterija spremi novu pretragu i izbriši staru.

### Pretrage

Primjer za POST `/searches`

```json
{
  "name": "Priče do 12 €",
  "filters": {"q":"price","maxPrice":1200,"sort":"priceAsc"},
  "notify": true
}
```

```json
{
  "item": {
    "id": 15,
    "type": "search",
    "name": "Priče do 12 €",
    "notify": true,
    "filters": {"maxPrice":1200,"q":"price","sort":"priceAsc"}
  }
}
```

Obvezan je objekt `filters` s barem jednim kriterijem iz `/books`. Podržani su `q`, `category` sa stabilnom putanjom, `authorId`, `publisherId`, `yearFrom`, `yearTo`, `minPrice` i `maxPrice`. Cijene su cijeli brojevi u eurocentima. Dopušten je i `sort` iz kataloga. Izostavi `page`. Pojam, kategorije, rasponi cijena i akcije računaju se istim upitom kao kod neposredne pretrage.

### Praćenje

Svaki red prikazuje zaseban zahtjev za POST `/follows`.

| JSON | Pravilo |
| --- | --- |
| `{"type":"author","authorId":12}` | Javna izdanja odabranog autora |
| `{"type":"anyEdition","bookId":123}` | Isti naslov i autor kao u odabranoj knjizi, neovisno o godini i izdavaču |
| `{"type":"exactEdition","bookId":123}` | Isti valjani ISBN nakon uklanjanja razmaka i crtica. Ako nedostaje pouzdan ISBN, prati se isključivo odabrani proizvod. |
| `{"type":"restock","bookId":123}` | Povratak baš tog proizvoda u ponudu. Može se odabrati rasprodan aktivni proizvod. |

Primjer spremljenog praćenja

```json
{
  "item": {
    "id": 18,
    "type": "anyEdition",
    "name": null,
    "notify": true,
    "bookId": 123,
    "title": "Priče iz davnine",
    "authorId": 12
  }
}
```

`author` vraća i `title` s imenom autora. Kod praćenja knjige `title` je njezin naslov. `exactEdition` uključuje i `isbn` ako je pouzdan. Šalji samo identifikatore. Poslužitelj sam čita naslov, autora i ISBN. Nepoznat cilj ili tuđi zapis vraća 404. Nevaljani filtri vraćaju 422 `invalid_filters` ili `validation_failed`. Primjenjuju se i standardne greške autorizacije i ograničenja zahtjeva.

### Obavijesti

- Migracija `2026_12_22_101000_create_mobile_watches.php` stvara tablice praćenja i trenutnih podudaranja. Pokreći `php artisan mobile:check-follows` preko Laravelovog rasporeda. Za obavijesti mora biti podešena i poslužiteljska isporuka push poruka.
- Pri spremanju ili ponovnom uključivanju obavijesti postojeće knjige postaju početni popis. Pregledaj ih preko `/searches/{id}/books` ili `/follows/{id}/books`. Ne šalje se obavijest za svaku već dostupnu knjigu.
- Nakon provjere novi rezultat ulazi u obradu obavijesti jednom za kupca i proizvod, čak i kad se više kriterija preklapa. Ako predaja obavijesti privremeno ne uspije, sljedeća provjera koristi isti identifikator događaja. Primjenjuju se postavke kupca i uređaja.
- Potpuno rezerviran primjerak ne ulazi u rezultate praćenja dok se naplata ne razriješi. Ponovnu dostupnost sustav prepoznaje kada jedna provjera utvrdi da je knjiga nestala iz rezultata, a sljedeća da je ponovno dostupna. Promjena koja se u cijelosti dogodi između dvije provjere može proći nezabilježeno. Ponovno podudaranje s cjenovnim filtrom također se smatra novim rezultatom. Prije kupnje ponovno provjeri cijenu i zalihu.
- `MobileFollowsTest` pokriva podudaranje s katalogom, vlasništvo, pauziranje, preklapanje, različita izdanja i ponovni pokušaj isporuke. Koristi SQLite u memoriji i simuliranu predaju obavijesti.

## Mobilne obavijesti i APNs

Poslužitelj sprema postavke i registracije uređaja. Isporuka se trenutačno odvija isključivo kroz lokalni `FakeApns`. Poruke se vide u administraciji. iPhone neće dobiti stvarnu push poruku, uključujući slučaj kad je uređaj označen kao `production`. Testovi i simulacija ne zahtijevaju Appleove ključeve.

### Uređaji

Sve putanje počinju s `/api/mobile`. Koristi HTTPS, `Authorization: Bearer <token>`, `Accept: application/json`, `Content-Type: application/json` za tijelo i `Accept-Language: hr` ili `en`. Jezik pri registraciji uređaja određuje jezik poruke. Zadani je hrvatski.

| Metoda i putanja | Zahtjev | Uspjeh |
| --- | --- | --- |
| PUT `/devices/apns` | Obvezan `token`, opcionalan `environment` s vrijednosti `sandbox` ili `production`. Zadano `sandbox`. | 200, `{"deviceId":7,"registered":true,"mode":"fake"}` |
| DELETE `/devices/apns` | Bez tijela, za uređaj trenutne prijave | 200, `{"registered":false}` |
| GET `/notifications/preferences` | Bez tijela | 200, trenutne postavke kupca |
| PATCH `/notifications/preferences` | Polja koja kupac želi promijeniti | 200, sve postavke nakon promjene |

Za lokalnu probu koristi izmišljenu heksadecimalnu vrijednost. Primjer za PUT `/devices/apns`

```json
{
  "token": "0000000000000000000000000000000000000000000000000000000000000000",
  "environment": "sandbox"
}
```

- U aplikaciji zatraži dopuštenje za obavijesti. Token uređaja prenesi u tijelu zahtjeva kao heksadecimalni niz bez razmaka i zagrada. API dopušta 16–256 bajtova. APNs token uređaja odvojen je od Sanctum tokena prijave u zaglavlju.
- Ponovi PUT nakon prijave, promjene APNs tokena ili jezika. Jedna prijava može imati jedan aktivan uređaj. Više prijava istog kupca može imati zasebne uređaje. Ponovljena prijava istog tokena uređaja za isti račun ažurira vezu bez stvaranja duplikata.
- Pri opozivu dozvole pozovi DELETE. Pri zamjeni korisnika prvo se odjavi s prethodnog računa. Odjava opoziva njegov Sanctum token i pripadajući uređaj. Uređaj koji je još vezan za drugi račun vraća 409 `device_conflict`. Odjava s jednog uređaja ne mijenja postavke ostalih.
- Server sprema šifrirani APNs token i njegov sažetak s ključem za traženje duplikata. U API odgovorima i prikazu administracije nema tokena. Ne zapisuj podatke za autentifikaciju u URL ili zapisnike.

### Postavke i privola

Početni odgovor na GET

```json
{"preferences":{"orders":true,"books":true,"promotions":false}}
```

`orders` se odnosi na promjene narudžbi, `books` na spremljene pretrage i praćenja s `notify: true`. Isporuka zahtijeva registriran uređaj. Postavke vrijede za sve uređaje istog računa. Registracija uređaja, favoriti i uključivanje ostalih vrsta obavijesti ne daju privolu za promocije.

Nakon izričite potvrde kupca pošalji PATCH s dva polja

```json
{"promotions":true,"promotionConsent":true}
```

Za odjavu je dovoljan jedan PATCH

```json
{"promotions":false}
```

Poslužitelj bilježi vrijeme posljednjeg davanja i povlačenja privole. Izostavi `promotions` kada mijenjaš samo druge postavke, primjerice `{"orders":true,"books":false}`. Uključivanje promocija bez izričitog `promotionConsent: true` vraća 422 `promotion_consent_required`. Neispravan format tokena, okruženja ili tipa vrijednosti vraća 422 `validation_failed`.

### Otvaranje sadržaja

Primjer simuliranog sadržaja

```json
{
  "aps": {"alert":{"title":"Biblos","body":"Dostupna je knjiga koja vas zanima."}},
  "kind": "books",
  "target": {"type":"book","id":123}
}
```

| `kind` | `target.type` | Radnja iOS klijenta |
| --- | --- | --- |
| `books`, `promotions` | `book` | Učitaj `GET /api/mobile/books/{id}`. Ako knjiga više nije dostupna, ponudi povratak u katalog. |
| `orders` | `order` | Provjeri aktivnu prijavu pa učitaj `GET /api/mobile/orders/{id}`. Ako kupac više nema pristup, zatvori prikaz. |

Identifikator je cijeli broj. Poruka ne daje ovlast za dohvat podataka. Ne prikazuj podatke narudžbe na temelju same obavijesti. Nepoznate vrste ili nevažeće identifikatore zanemari.

### Poslužitelj i provjera

1. Na izoliranoj bazi primijeni migraciju `2026_12_22_150000_create_mobile_notifications.php`. Potrebne su postojeće tablice korisnika i Sanctuma te stalni, povjerljivi Laravelov `APP_KEY`. Koristi bazu s uključenim stranim ključevima kako bi se opoziv prijave prenio na uređaje.
2. S testnim računom registriraj izmišljeni uređaj i provjeri postavke. U administraciji otvori **Mobilne obavijesti** na `/admin/marketing/mobile-push`. Pristup ima aktivni administrator iz web sesije. Odaberi uređaj, vrstu i ID dostupne knjige ili narudžbe dostupne tom kupcu. Klikni **Simuliraj slanje**. Popis prikazuje zadnjih 20 simulacija. Ponovljeni zahtjev istog obrasca neće udvostručiti zapis.
3. Provjeri odbijanje promocije bez privole, prihvaćanje nakon privole i ponovno odbijanje poslije odjave. Za drugi jezik ponovi registraciju sa zaglavljem `Accept-Language: en`.
4. Laravelov raspored pokreće `mobile:check-orders` i `mobile:check-follows` svakih pet minuta. U testnom okruženju te dvije naredbe možeš zasebno pozvati s `php artisan`. Prva pregledava promjene statusa i praćenja na dovršenim web i mobilnim kupnjama, uz datum izmjene narudžbe te pravila pristupa kupca. Druga provjerava nova podudaranja. Više promjena između dvije provjere može se prikazati kao posljednje stanje. Poslužitelj sprečava višestruko bilježenje istog događaja po uređaju.
5. Testovi `MobilePushTest`, `MobilePushAdminTest` i `MobileFollowsTest` koriste izoliranu bazu i lokalne zamjene za slanje. Provjeravaju vlasništvo, opoziv, privolu, jezik, duplikate i odredišta.

Za stvarni APNs potrebno je zasebno implementirati i provjeriti mrežnu isporuku, postupanje s odbijenim i isteklim tokenima te ponovne pokušaje. Pripremi odgovarajući Bundle ID, Apple Team ID, Key ID i poslužiteljski ključ za APNs u sigurnom spremištu. U aplikaciji treba omogućiti push, registraciju i obradu odredišta. Prije produkcije probaj stvarnu isporuku u Appleovom probnom okruženju na uređaju. Ova verzija nema prekidač za stvarnu isporuku.

Appleovi vodiči za buduću integraciju opisuju [registraciju aplikacije](https://developer.apple.com/documentation/usernotifications/registering-your-app-with-apns) i [autentifikaciju poslužitelja](https://developer.apple.com/documentation/usernotifications/establishing-a-token-based-connection-to-apns).
