# Sidrene cijene i dnevni XML cjenici

## Ponašanje

- Prva inicijalizacija sprema trenutačnu javnu prodajnu cijenu artikla u EUR
  uz referentni datum **16.11.2026.**, prema zahtjevu vlasnika. Ovo nije
  rekonstrukcija povijesnih cijena: `captured_at` čuva stvarno vrijeme zapisa,
  a `source=current_price_baseline` njegov izvor.
- Uključene su važeće javne akcije; cijene uvjetovane kuponom nisu javna cijena.
  Spremljene sidrene cijene sljedeći izvoz nikada ne prepisuje.
- Prvi prolaz obuhvaća postojeće artikle s pozitivnom cijenom, uključujući
  neaktivne. Artikl dodan naknadno dobiva sidrenu cijenu s datumom prvog izvoza,
  bez pripisivanja cijene datumu prije njegova dodavanja.
- `/cjenici` (EN: `/en/price-lists`) prikazuje dovršene dnevne XML datoteke
  za zadnjih 30 kalendarskih dana. Nema CSV-a. XML uključuje aktivne artikle s
  pozitivnom cijenom, uključujući rasprodane, s oznakom dostupnosti.
- XML uključuje šifru, naziv, nakladnika, EAN, ISBN, količinu, jedinicu mjere,
  redovnu i javnu cijenu, sidrenu cijenu i njezin datum te URL artikla.
- Dnevna izrada počinje nakon 02:00 u zoni `Europe/Zagreb`. Ponovljen poziv
  nastavlja prekinutu obradu; već objavljeni dnevni XML ostaje nepromijenjen.
- Obrada ide po indeksu `products.id`, najviše 500 artikala po grupi, najviše
  20 grupa i približno 10 sekundi po HTTP pozivu (trenutačna grupa se dovrši).
  Ne učitava cijeli katalog u memoriju i ne mijenja tablicu `products`.
- `flock` dopušta samo jednog radnika na tom serveru. Privatna `.part` datoteka
  ima checkpoint u bazi, a završena datoteka objavljuje se atomskim renameom.
  Ovo je namijenjeno jednom aplikacijskom serveru sa zajedničkim lokalnim diskom.
- Preuzimanje čita spremljeni XML, bez ponovnog izvoza kataloga. Prikaz sidrene
  cijene koristi jedan dodatni indeksirani upit po kolekciji artikala.

## Aktivacija na produkciji

Kod je iza `PRICE_LISTS_ENABLED=false` dok se ne izvrši migracija i početno
snimanje. Ne pokretati `migrate:fresh`, rollback ni masovni update cijena.

1. Deployati commit na grani `newtemplate`, uključujući izgrađeni
   `public/js/cart.js`, model `ProductAnchorPrice` i postojeći puni
   `public/mix-manifest.json`. Za ponovnu izgradnju koristi se `npm run build:cart`;
   taj build čuva ostale stavke manifesta.
   Kategorije koriste Vue komponente iz `cart.js`, koji montira glavni `#agapp`.
   Izgradnja samog `filter.js` ne ažurira prikaz kategorija na shopu.
2. Na produkciji pokrenuti samo novu migraciju:

   ```sh
   php artisan migrate --path=database/migrations/2026_11_17_100000_create_price_lists.php --force
   php artisan price-lists:generate --initialize-only --until-complete
   php artisan price-lists:generate --until-complete
   ```

   Početne cijene nastaju iz produkcijske baze u trenutku obrade. Početni prolaz
   treba izvršiti odmah, prije novih promjena cijena. Prekid se nastavlja istom
   naredbom, bez ponovnog snimanja već spremljenih sidrenih cijena.
   `initialized` potvrđuje snimanje; `published` potvrđuje XML.
   Prije 02:00 rezultat je `waiting`, a XML će izraditi prvi kasniji poziv.
3. U produkcijski `.env` dodati `PRICE_LISTS_ENABLED=true` i
   `PRICE_LISTS_CRON_TOKEN=<zaseban slučajni token od najmanje 32 znaka>`.
   Token se može generirati s `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`.
   Ne spremati token u Git, URL ili javne upute.
4. Osvježiti konfiguraciju i view cache:

   ```sh
   php artisan config:cache
   php artisan route:clear
   php artisan view:clear
   ```

5. Provjeriti stranicu, preuzimanje XML-a, sidrenu cijenu na artiklu i u filtrima.
   Provjeriti da je broj XML artikala jednak `price_list_publications.product_count`
   i da `price_list_baselines.completed_at` nije prazan.

## EasyCron

Napraviti jedan posao, tek nakon aktivacije endpointa:

| Polje | Vrijednost |
| --- | --- |
| Naziv | Biblos – dnevni XML cjenik |
| URL | `https://www.antikvarijat-biblos.hr/api/cron/price-lists` |
| Metoda | `POST` |
| Raspored | `*/5 * * * *` |
| Vremenska zona | `Europe/Zagreb` |
| HTTP header | `X-Price-List-Key: <vrijednost PRICE_LISTS_CRON_TOKEN>` |
| Dodatni header | `Accept: application/json` |
| Timeout | 30 sekundi |
| Uspjeh | HTTP 200 |

Poziv svakih pet minuta omogućuje nastavak velikog izvoza. Novi cjenik nastaje
samo jednom dnevno; poslije objave poziv samo provjerava postojeću publikaciju.
HTTP 403 znači pogrešan token, 404 isključen modul, a 500 grešku opisanu u
Laravel logu. `initializing`, `processing`, `busy` i `waiting` su privremena
stanja; `published` s datumom i brojem artikala potvrđuje dovršetak.
Endpoint ima zasebni limit, ne dijeli potrošenu kvotu storefront API-ja.

EasyCron podržava metodu i zaglavlja u kartici “Method and Headers”:
https://www.easycron.com/faq/how-to-customize-http-headers-for-my-cron-job-requests

Ako je privatna `.part` datoteka izgubljena, radnik se zaustavlja s HTTP 500.
Vratiti datoteku iz odgovarajućeg backupa; ne brisati checkpoint ili sidrene
cijene naslijepo. Za privremeno isključenje postaviti `PRICE_LISTS_ENABLED=false`,
osvježiti konfiguraciju i pauzirati EasyCron. Sačuvati tablice i generirane datoteke.

## Provjere

```sh
php -d error_reporting=22527 vendor/bin/phpunit --filter 'PriceListsTest|PublicProductPriceTest|ProductDetailDataTest|CatalogFacetCacheTest|LocaleHelperTest|AssetTest'
npm run build:cart
git diff --check
```

Testovi koriste zasebnu SQLite bazu u memoriji i privremene XML datoteke.
