# Aplikacja do monitorowania cen

Samodzielnie uruchamiana aplikacja do wyszukiwania ofert, obserwowania cen produktów i otrzymywania alertów o zmianach ceny lub dostępności. Panel i historia cen działają w Laravelu; osobna usługa wyszukuje kandydatów na oferty. Dane aplikacji pozostają w lokalnej bazie danych.

## Jak to działa

1. W panelu wyszukujesz produkt albo dodajesz adres strony produktu.
2. Aplikacja zbiera propozycje z usługi wyszukiwania, SearXNG i skonfigurowanych źródeł produktów.
3. Wybierasz właściwą ofertę. Po dodaniu jej do obserwowanych aplikacja pobiera cenę ze strony sklepu, zapisuje historię i sprawdza warunki alertów.

Wyniki wyszukiwania są propozycjami do sprawdzenia. Dopasowanie wariantu, identyfikatora produktu i adresu oferty może wymagać ręcznej weryfikacji. Wyszukiwanie przez przeglądarkę bez zewnętrznego API może napotkać CAPTCHA lub nie zwrócić wyników.

## Wymagania

- Docker z obsługą Compose.
- PowerShell 7 do automatycznego przygotowania `.env` albo możliwość ręcznej edycji tego pliku.
- Wolne porty wskazane w `.env`.

Wszystkie poniższe polecenia wykonuj w głównym katalogu sklonowanego repozytorium.

## Pierwsze uruchomienie

Przygotuj lokalną konfigurację. W PowerShell:

```powershell
pwsh -File ./scripts/init-local.ps1
```

Skrypt tworzy `.env` na podstawie `.env.example`, dopisuje brakujące ustawienia i generuje wartości dla pustych haseł oraz kluczy. Nie nadpisuje istniejących wartości. Jeśli nie korzystasz z PowerShell, skopiuj `.env.example` do `.env` i samodzielnie ustaw unikalne wartości dla `APP_USER_PASSWORD`, `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `SHOPSERP_API_KEY` i `SEARXNG_SECRET`.

Przed pierwszym startem sprawdź w `.env` adres administratora (`APP_USER_EMAIL`), hasło (`APP_USER_PASSWORD`), adres aplikacji (`APP_URL`) i port (`APP_PORT`). Konto administratora jest tworzone podczas pierwszej inicjalizacji bazy. `.env` jest ignorowany przez Git; nie dodawaj go do repozytorium.

Sprawdź konfigurację i uruchom usługi:

```sh
docker compose config --quiet
docker compose build app shopserp scraper
docker compose up -d --build
docker compose ps
```

Jeśli Compose zgłasza brak zmiennych, uruchom skrypt inicjalizacyjny ponownie albo uzupełnij brakujące pozycje w `.env` przed startem.

Otwórz adres z `APP_URL` i przejdź do `/admin/login`. Zaloguj się danymi `APP_USER_EMAIL` oraz `APP_USER_PASSWORD` z lokalnego `.env`.

## Konfiguracja

| Zmienne w `.env` | Zastosowanie |
| --- | --- |
| `APP_URL`, `APP_PORT`, `APP_BIND_HOST` | Adres i port panelu. |
| `APP_USER_EMAIL`, `APP_USER_PASSWORD` | Dane początkowego administratora. |
| `DB_*`, `MYSQL_ROOT_PASSWORD` | Połączenie z bazą danych. |
| `APP_IMAGE`, `SHOPSERP_IMAGE`, `SCRAPER_IMAGE` | Nazwy lokalnie budowanych obrazów aplikacji, usługi wyszukiwania i przeglądarkowego scrapera. |
| `SHOPSERP_*` | Połączenie z usługą wyszukiwania, kraje, limit wyników i jej port. |
| `SERPER_API_KEY`, `SERPAPI_KEY` | Opcjonalne klucze dostawców wyników; bez nich usługa może używać Playwright. |
| `SEARXNG_*` | Ustawienia lokalnej wyszukiwarki SearXNG. |

Pełna lista ustawień i przykładowe wartości są w `.env.example`. Po zmianie kodu lub obrazów uruchom ponownie `docker compose up -d --build`. Dane bazy i pliki aplikacji są przechowywane w wolumenach Compose.

## Lokalne obrazy

Compose buduje trzy obrazy z plików w tym repozytorium:

| Usługa | Źródło Dockerfile i kodu |
| --- | --- |
| `app` | `docker/local.dockerfile` oraz kod aplikacji w katalogu głównym. |
| `shopserp` | `services/shopserp/Dockerfile` oraz `services/shopserp/backend/`. |
| `scraper` | `services/scraper/Dockerfile`, `services/scraper/api/` i `services/scraper/scripts/`. |

Biblioteka PHP używana do pobierania stron jest zapisana w `local-packages/web-scraper-for-laravel/`. Composer instaluje ją z tego katalogu na podstawie `composer.lock`, bez pobierania kodu z konta pierwotnego autora. Kod scrapera przeglądarkowego pochodzi z rewizji `09573d5936acf789b4b2ebd291e811eb328cb0a7`, a biblioteka PHP z `5ee50b591eac8aba778615a98c2eb846ef35ed45` (wersja 1.0.12). Źródła usługi wyszukiwania są również zapisane w tym repozytorium.

Do pierwszego budowania potrzebny jest internet dla obrazów bazowych (PHP, Node, Ubuntu, Playwright, MySQL i SearXNG), rejestrów pakietów PHP, JavaScript i Python oraz przeglądarki Chrome i jej sterownika. SeleniumBase jest instalowany z wydania w PyPI określonego przez `SELENIUMBASE_VERSION` w `.env`. Budowanie nie pobiera kodu z repozytoriów pierwotnych autorów aplikacji, usługi wyszukiwania ani scrapera.

SearXNG można skonfigurować w ustawieniach panelu. W sieci Compose jego adres to `http://searxng:8080/search`; ustawienia usługi znajdują się w `services/searxng/settings.yml`.

### Wyszukiwanie przez API

Ustaw `DISCOVERY_API_ONLY=true` w `.env`, aby Discovery korzystało z
istniejącej integracji API. Z kluczem `SERPER_API_KEY` wybierze Serper, a z
`SERPAPI_KEY` wybierze SerpAPI, gdy klucz Serper jest pusty. Przy obu pustych
kluczach Discovery zwróci `provider_not_configured`, a aplikacja nadal
może szukać w źródłach włączonych w preferencjach, takich jak SearXNG.
Katalog sesji przeglądarki może w tym trybie być pusty.

Oficjalne API Brave można podłączyć przez silnik `braveapi` w SearXNG.
Skopiuj repozytoryjne `settings.yml` SearXNG do katalogu `.local/`.
Wskaż kopię przez `SEARXNG_SETTINGS_FILE` w `.env`. W kopii zastąp
`use_default_settings.engines.remove` poniższą listą `keep_only` i dodaj
konfigurację silnika z własnym kluczem. Format `json` w `search.formats`
jest wymagany do komunikacji z aplikacją.

```yaml
use_default_settings:
  engines:
    keep_only:
      - braveapi
engines:
  - name: braveapi
    engine: braveapi
    inactive: false
    api_key: 'KLUCZ_API_BRAVE'
```

Wyniki SearXNG są adresami do weryfikacji ofert. Zasięg `ALL` w Discovery
wynika z listy obsługiwanych rynków w `services/discovery/countries.json`.

Cena zwrócona przez Discovery może pojawić się w dodatkowych wynikach jako
orientacyjna wraz ze źródłem, walutą, rynkiem i czasem odczytu. Do historii cen
trafiają odczyty z ofert sklepów. Jeśli karta produktu zawiera EAN lub kod
producenta, aplikacja wykorzystuje je do wyszukania innych ofert. Przy małej
liczbie potwierdzonych sklepów wyszukiwanie internetowe sprawdza dodatkowe
frazy po identyfikatorach i domenie znalezionej oferty.

### Bezpłatne wyszukiwanie zapasowe

Aby włączyć Tavily, ustaw `TAVILY_API_KEY` w `.env` aplikacji. Użyj klucza
z planu Researcher i pozostaw wyłączone Pay as you go. Plan obejmuje 1000
kredytów miesięcznie, a aplikacja używa trybu podstawowego za jeden kredyt.
Przed wyszukiwaniem sprawdza plan i pozostałe kredyty na koncie. Szczegóły
planu są w [dokumentacji Tavily](https://docs.tavily.com/documentation/api-credits).

Tavily działa w ramach opcji **Wyszukiwarki internetowe** w preferencjach.
Jest uruchamiane po sprawdzeniu innych wybranych źródeł i dodatkowych fraz,
jeśli żadna pasująca oferta nie ma potwierdzonej ceny i dostępności. To
wyszukiwanie korzysta z globalnego indeksu Tavily i sprawdza zwrócone karty
tym samym weryfikatorem co pozostałe źródła.

## Diagnostyka i rozwój

```sh
docker compose ps
docker compose logs --tail=100 app shopserp scraper
docker compose config --quiet
```

Główne miejsca rozwoju funkcji:

- `app/Services/ProductDiscoveryService.php` - komunikacja aplikacji z usługą wyszukiwania i wstępne dopasowanie ofert.
- `app/Services/SearchService.php` - łączenie wyników z różnych źródeł.
- `services/shopserp/backend/` - pobieranie i analiza wyników wyszukiwania.
- `services/scraper/api/` - przeglądarkowe pobieranie stron produktów.
- `services/shopserp/countries.json` i `services/shopserp/stores.json` - obsługiwane kraje i początkowe dane sklepów.
- `docker-compose.yml` oraz `.env.example` - układ usług i szablon konfiguracji.

Zależności PHP i JavaScript są przypięte odpowiednio w `composer.lock` i `package-lock.json`; zależności usługi wyszukiwania znajdują się w `services/shopserp/requirements.txt`.
