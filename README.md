# LowPriceShop

LowPriceShop to aplikacja do obserwowania cen z wyodrębnionym wyszukiwaniem.

```mermaid
flowchart TD
  UI[PriceBuddy UI] --> D[ProductDiscoveryService]
  D --> SS[ShopSerp: Serper, SerpAPI lub Playwright]
  D --> SX[SearXNG]
  D --> PS[Product Sources]
  SS --> V[Wybór i weryfikacja strony oferty]
  SX --> V
  PS --> V
  V --> C[PriceBuddy: baza, historia, monitoring, alerty]
```

## Uruchomienie lokalne

Wymagany jest Docker z Compose. W PowerShell:

```powershell
Set-Location 'M:\GIT\lowpriceshop'
.\scripts\init-local.ps1
wsl -d Ubuntu --cd 'M:\GIT\lowpriceshop' -- docker compose up -d --build
```

Skrypt tworzy ignorowany przez Git plik `.env` i losuje hasła oraz klucze. Nie nadpisuje istniejących wartości. Możesz przed startem ustawić własny adres administratora (`APP_USER_EMAIL`) i klucz Serper (`SERPER_API_KEY`) lub SerpAPI (`SERPAPI_KEY`) w `.env`. Bez klucza dostawcy ShopSerp używa Playwright; Google może wtedy zwracać CAPTCHA albo puste wyniki.

Compose buduje `APP_IMAGE` z kodu aplikacji i `SHOPSERP_IMAGE` z `services/shopserp`; nazwy tych obrazów ustawiasz w `.env`. Ten sam plik określa wersje bazowych obrazów PHP, Node, Playwright, MySQL, scrapera i SearXNG, porty oraz adresy usług. `.env.example` jest tylko szablonem bez haseł. Po zmianie kodu lub wersji uruchom ponownie `wsl -d Ubuntu --cd 'M:\GIT\lowpriceshop' -- docker compose up -d --build`.

Otwórz `http://localhost:8080`. Zaloguj się adresem `APP_USER_EMAIL` i hasłem `APP_USER_PASSWORD` z lokalnego `.env`. Porty możesz zmienić w `.env`. Usługa wyszukiwania jest dostępna na lokalnym porcie `SHOPSERP_PORT`; jej endpoint wyszukiwania wymaga `SHOPSERP_API_KEY`.

```powershell
Set-Location 'M:\GIT\lowpriceshop'
wsl -d Ubuntu --cd 'M:\GIT\lowpriceshop' -- docker compose ps
Invoke-RestMethod 'http://localhost:8888/health'
wsl -d Ubuntu --cd 'M:\GIT\lowpriceshop' -- docker compose logs --tail=100 app shopserp
```

SearXNG włączysz w panelu PriceBuddy: **Settings → SearXng**. Podaj `http://searxng:8080/search` (adres wewnątrz sieci Compose). Obsługa JSON jest w `services/searxng/settings.yml`.

## Co edytować

- `app/Services/ProductDiscoveryService.php` — wywołanie ShopSerp, podstawowe dopasowanie wariantu, usuwanie parametrów śledzących z URL.
- `app/Services/SearchService.php` — połączenie wyników ShopSerp, SearXNG i Product Sources, potem ponowne pobranie danych ze strony sklepu.
- `services/shopserp/backend/` — wyszukiwarki i parser ofert z ShopSerp, bez jego frontendu, bazy, harmonogramu i alertów.
- `services/shopserp/countries.json` — obsługiwane kraje, waluty i języki; Polska jest już dodana.
- `services/shopserp/stores.json` — początkowa lista polskich sklepów; można ją edytować. Reputacja sklepu jest wskazówką, nie gwarancją wiarygodności oferty.
- `.env` — wszystkie lokalne hasła, klucze, porty, limity i wybór kraju. Plik jest ignorowany przez Git.

Wersja LowPriceShop jest w `APP_VERSION` (`0.1.0` w szablonie). Obrazy bazowe: PHP 8.4.28, Node 24, Playwright 1.64.1 i MySQL 8.4. Wersje pakietów PHP są przypięte w `composer.lock`, JavaScript w `package-lock.json`, a Python w `services/shopserp/requirements.txt`.

Wyszukiwanie po EAN/UPC wysyła identyfikator do ShopSerp, a przy zwykłym zapytaniu filtruje tytuły i warianty ilościowe (np. `60 ml`). Wyniki są kandydatami do ręcznego wyboru. Cena dostawcy nie jest zapisywana jako zweryfikowana: PriceBuddy ponownie pobiera cenę z wybranej strony produktu. Nie ma jeszcze pewnej automatycznej weryfikacji EAN na stronie sklepu ani gwarancji, że przekazany przez dostawcę URL jest adresem kanonicznym. Dopisanie URL do monitorowania wymaga sprawdzenia konkretnego sklepu i produktu.
