# Biblos za iPhone

Aplikacija za iOS 17 i novije koristi SwiftUI. Svi zasloni, uključujući blog i informacije o kupnji, otvaraju se u aplikaciji. Katalog dolazi iz Laravel projekta u korijenu ovog repozitorija. Slike, naslovnice i logotipi preuzeti su s Biblosova webshopa.

## Lokalno pokretanje

1. Pokreni Herd za `antlaravel.test` i lokalni MySQL u DBnginu na portu 3306. Koristi se postojeća baza projekta.
2. U Xcodeu otvori `ios/Biblos.xcodeproj`, odaberi shemu `Biblos` i iPhone simulator. Pokreni s ⌘R.
3. Na početnoj provjeri prikazuju li se „Novo u ponudi” i cijene. „Izdvojene knjige” bez cijena lokalni su pregled dok katalog nije dostupan. Povuci zaslon prema dolje za osvježavanje.

Samo Debug u simulatoru koristi lokalni Herd na `http://127.0.0.1:60/api/mobile/` sa zaglavljem `Host: antlaravel.test`. Dopuštenje za lokalni promet ograničeno je na `Simulator-Info.plist`. Prikazuju se isključivo javni podaci. U ovu HTTP vezu ne dodavati lozinke ni tokene.

Na fizičkom iPhoneu i u verziji Release klijent koristi `https://www.antikvarijat-biblos.hr/api/mobile/`. Prije takvog testiranja treba objaviti API. Za naslovnice i galeriju potreban je pristup Biblosovim slikama preko HTTPS-a.

## Naslovnica i tipografija

Aplikacija koristi ugrađeni Avenir Next s podrškom za Dynamic Type. Usporedba fontova je u `Design/Biblos-tipografija.png` (odabir B). Naslov u gridu i na vodoravnim policama ima najviše tri retka. Popis s jednom knjigom u redu i stranica izdanja prikazuju cijeli naslov.

Tri kvadratna bannera listaju se ručno. RARA i zemljovidi koriste originalne slike `knjige_rara_shape_left.png` i `karta_kapljica.png`, a Sve knjige koristi Biblosovu fotografiju `public/media/img/widget/11/otkup-knjiga-primjer-3.jpg`. Dva reda kategorija popunjavaju se iz grupe Knjige mobilnog API-ja. Redoslijed osam istaknutih prečaca definiran je u `BookTopics.swift`.

Nakon nedavno pregledanih knjiga prikazuju se Najgledanije, Zadnji komentari i Blog. Na naslovnici je najviše pet komentara i pet članaka. Svi komentari otvaraju se u aplikaciji. Pregledne slike bloga imaju format 3 ∶ 2, a u članku se prikazuje cijela fotografija.

## Mobilni API

Rute su u `routes/api.php`. Pod prefiksom `/api/mobile` koriste se GET zahtjevi za čitanje i POST za slanje komentara. Klijent traži JSON i odbija preusmjeravanja. Popisi s paginacijom vraćaju `hasMore`, a `page` počinje od 1.

| Putanja | Podaci |
| --- | --- |
| `home` | Novi i najgledaniji naslovi |
| `categories` | Kategorije i potkategorije s vrijednošću `path` za filtriranje |
| `books` | Po 20 izdanja. Parametri `q`, `category`, `authorId`, `publisherId`, `yearFrom`, `yearTo`, `minPrice`, `maxPrice`, `sort`, `page` |
| `books/{id}` | Fotografije, strukturirani opis (`content`), podaci, cijena, zaliha, naslovi iz opisa (`linkedBooks`) i do osam drugih knjiga autora (`moreByAuthor`) |
| `GET reviews?page=1` | Popis odobrenih komentara za dostupne knjige od najnovijeg prema najstarijem. Do 15 po stranici, uz `hasMore` |
| `GET reviews/latest` | Najviše pet zadnjih odobrenih komentara za dostupne knjige. Svaka stavka sadrži podatke o knjizi i komentar |
| `GET books/{id}/reviews` | Odobreni komentari, prosjek, raspodjela ocjena i `canSubmit`. Šest po stranici |
| `POST books/{id}/reviews` | JSON s poljima `reviewer_name`, `reviewer_email`, `rating`, `body` i opcionalnim `title`. Nakon odgovora 202 ponovi s poljem `code`. Odgovor 201 znači da komentar čeka odobrenje |
| `contributors` | `kind=authors` ili `kind=publishers`, opcionalno `q` i `page` |
| `availability` | `ids` do 60 ID-jeva odvojenih zarezom. Nedostupan artikl izostaje iz odgovora |
| `blog` i `blog/{id}` | Popis i tekst članka |
| `information/{slug}` | `o-nama`, `otkup-knjiga`, `dostava`, `faq`, `uvjeti-kupnje` |

Iznosi za usporedbe i izračune su u eurocentima (`priceCents`, `minPrice`, `maxPrice`). Poredak može biti `newest`, `popular`, `priceAsc` ili `priceDesc`.

## Recenzije i prikaz izdanja

Za produkciju su potrebni HTTPS, tablica `product_reviews`, ispravan mailer i trajni cache. Kod za potvrdu e-pošte ima šest znamenki, traje deset minuta i dopušta pet pokušaja. U lokalnom okruženju s uključenim `services.recaptcha.bypass_local` komentar odmah odlazi na moderiranje u lokalnoj bazi. U simulatoru koristi samo testne podatke. Testovi izoliraju bazu i slanje e-pošte. Komentari iz aplikacije ne dobivaju automatski oznaku potvrđene kupnje.

Katalog pamti prikaz s jednim ili dva stupca. U opisu knjige ikona otvorene knjige uključuje prikaz preko cijelog zaslona, a izbornik veličine teksta pamti izbor na uređaju. Na detaljima je zadnje pregledana knjiga izostavljena iz vlastitih preporuka.

## Provjere

- U korijenu repozitorija pokreni `php83 vendor/bin/phpunit --filter Mobile`. Testovi se izvode na izoliranom SQLiteu.
- U Xcodeu pokreni ⌘U za testove aplikacije.
- U galeriji provjeri povećavanje do 8× prstima i tipkama, dvostruki dodir za 3× i povratak na 1×. Na povećanoj slici povlačenje pomiče sliku, a na 1× mijenja fotografiju.
- Na naslovnici otvori članak i provjeri povratak na naslovnicu. Dodir zadnjeg komentara treba otvoriti odgovarajuću knjigu i pomaknuti prikaz do komentara.
- U simulatoru otvori knjigu iz pretrage, provjeri galeriju i druge naslove autora, spremi knjigu i dodaj je u košaricu. Ponovno pokreni aplikaciju i provjeri jesu li stavke ostale spremljene.

## Nastavak rada

Moj Biblos trenutačno prikazuje sadržaj uređaja. Favoriti, zadnjih 20 naslova i košarica spremaju se u `UserDefaults`. Košarica pri otvaranju osvježava cijene i količine. Iznos ne uključuje rasprodane stavke ni dostavu. Dodavanje knjige ne rezervira zalihu i ne stvara narudžbu.

1. Prijava kupca preko HTTPS-a, spremanje tokena u Keychain i dohvat samo njegovih narudžbi. Provjeriti postojeća pravila za prijavu i dvofaktorsku autentifikaciju.
2. Povezati košaricu s poslužiteljem. Na njemu izračunati cijene, popuste i dostavu prije potvrde kupnje.
3. Povezati provjeru zalihe i potvrdu narudžbe s postojećim `CheckoutStockService` i `CheckoutFinalizationService`. Spriječiti dvostruku narudžbu pri ponavljanju zahtjeva.
4. Provjeriti mogućnosti plaćanja u aplikaciji i testirati u probnom okruženju bez stvarne naplate.
