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
| `APP_IMAGE`, `SHOPSERP_IMAGE` | Nazwy lokalnie budowanych obrazów aplikacji i usługi wyszukiwania. |
| `SHOPSERP_*` | Połączenie z usługą wyszukiwania, kraje, limit wyników i jej port. |
| `SERPER_API_KEY`, `SERPAPI_KEY` | Opcjonalne klucze dostawców wyników; bez nich usługa może używać Playwright. |
| `SEARXNG_*` | Ustawienia lokalnej wyszukiwarki SearXNG. |

Pełna lista ustawień i przykładowe wartości są w `.env.example`. Po zmianie kodu lub obrazów uruchom ponownie `docker compose up -d --build`. Dane bazy i pliki aplikacji są przechowywane w wolumenach Compose.

SearXNG można skonfigurować w ustawieniach panelu. W sieci Compose jego adres to `http://searxng:8080/search`; ustawienia usługi znajdują się w `services/searxng/settings.yml`.

## Diagnostyka i rozwój

```sh
docker compose ps
docker compose logs --tail=100 app shopserp
docker compose config --quiet
```

Główne miejsca rozwoju funkcji:

- `app/Services/ProductDiscoveryService.php` — komunikacja aplikacji z usługą wyszukiwania i wstępne dopasowanie ofert.
- `app/Services/SearchService.php` — łączenie wyników z różnych źródeł.
- `services/shopserp/backend/` — pobieranie i analiza wyników wyszukiwania.
- `services/shopserp/countries.json` i `services/shopserp/stores.json` — obsługiwane kraje i początkowe dane sklepów.
- `docker-compose.yml` oraz `.env.example` — układ usług i szablon konfiguracji.

Zależności PHP i JavaScript są przypięte odpowiednio w `composer.lock` i `package-lock.json`; zależności usługi wyszukiwania znajdują się w `services/shopserp/requirements.txt`.
