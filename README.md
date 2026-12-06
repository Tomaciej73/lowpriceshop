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

SearXNG korzysta z włączonych silników i udostępnia format `json` w `search.formats`.
Jeśli `SEARXNG_SETTINGS_FILE` wskazuje własny plik z poprzednią konfiguracją API Brave, usuń z niego wpisy z `engine: braveapi` wraz z kluczem. Gdy w `keep_only` masz tylko `braveapi`, przywróć ustawienia silników z `services/searxng/settings.yml`. Następnie odtwórz kontener SearXNG. Oficjalne API Brave działa z konfiguracji aplikacji i podlega limitowi Cenowca.

Wyniki SearXNG są adresami do weryfikacji ofert. Zasięg `ALL` w Discovery
wynika z listy obsługiwanych rynków w `services/discovery/countries.json`.

Cena zwrócona przez Discovery może pojawić się w dodatkowych wynikach jako
orientacyjna wraz ze źródłem, walutą, rynkiem i czasem odczytu. Do historii cen
trafiają odczyty z ofert sklepów. Jeśli karta produktu zawiera EAN lub kod
producenta, aplikacja wykorzystuje je do wyszukania innych ofert. Przy małej
liczbie potwierdzonych sklepów wyszukiwanie internetowe sprawdza dodatkowe
frazy po identyfikatorach i domenie znalezionej oferty.

### Bezpłatne wyszukiwanie zapasowe

Opcja **Wyszukiwarki internetowe** w preferencjach umożliwia użycie zapasowych API.
Cenowiec najpierw sprawdza wybrane źródła podstawowe i dodatkowe frazy.
Gdy żadna pasująca oferta nie ma potwierdzonej ceny i dostępności, próbuje Brave
Search API, a w razie potrzeby Tavily. Oba API dostarczają linki do weryfikacji.
`SEARCH_FALLBACK_ORDER=tavily,brave` odwraca kolejność.

- **Brave Search API.** Na koncie z planem Search w trybie prepaid wybierz doładowanie 0 USD, wyłącz Auto-reload i ustaw dodatkowy miesięczny limit wydatków na 0 USD. W `.env` ustaw `BRAVE_SEARCH_API_KEY` oraz `BRAVE_SEARCH_MONTHLY_LIMIT` od 1 do 1000. Wartość 0 wyłącza API w Cenowcu. Licznik w aplikacji obejmuje każdą próbę wysłania zapytania i resetuje się na początku miesiąca UTC. Bezpłatne 5 USD odpowiada 1000 zapytań Web Search przy obecnej stawce. [Cennik Brave](https://api-dashboard.search.brave.com/app/plans?tab=normal) · [Ustawienia doładowań i limitów](https://api-dashboard.search.brave.com/documentation/resources/help-feedback)
- **Tavily.** Ustaw `TAVILY_API_KEY` z planu Researcher i pozostaw wyłączone Pay as you go. Przed wyszukiwaniem Cenowiec sprawdza plan oraz pozostałe kredyty konta i klucza. Wyszukiwanie podstawowe zużywa jeden z 1000 miesięcznych kredytów. [Dokumentacja Tavily](https://docs.tavily.com/documentation/api-credits)

W **Ustawienia → Pobieranie danych → Zapasowe źródła wyszukiwania** administrator
widzi stan i pozostałą pulę każdego API. Wyczerpany limit wyłącza dane API do
kolejnego miesiąca. Przy obu wyłączonych źródłach wyszukiwanie nadal korzysta
ze źródeł podstawowych.

### Własne konta testowe i plan ChatGPT na VPS

Ta konfiguracja służy do testowania własnego planu ChatGPT z kilku kont
Cenowca należących do jednej osoby. Przy `APP_ENV=production` włącz **AI**
w ustawieniach administratora i uzupełnij poniższe wartości w prywatnym `.env`.

```dotenv
CHATGPT_PLAN_ENABLED=true
CHATGPT_PLAN_LOOPBACK_URL=http://127.0.0.1:8081
CHATGPT_PLAN_TEST_OWNER_EMAIL=admin@example.test
CHATGPT_PLAN_TEST_EMAILS=tester1@example.test,tester2@example.test
```

`APP_BIND_HOST` musi mieć wartość `127.0.0.1`. Z komputera, na którym otwierasz
przeglądarkę, zestaw tunel SSH do portu `APP_PORT` na VPS. Lokalny port tunelu
musi zgadzać się z portem w `CHATGPT_PLAN_LOOPBACK_URL`. Poniższe polecenie
używa portu 8081 po obu stronach.

```sh
ssh -N -L 127.0.0.1:8081:127.0.0.1:8081 UZYTKOWNIK@HOST_VPS
```

W przeglądarce otwórz adres z `CHATGPT_PLAN_LOOPBACK_URL`, zaloguj się jako
administrator i w **Ustawienia → AI → Prywatny test ChatGPT Plus** połącz swoje
konto ChatGPT. Logowanie OAuth używa prywatnego adresu loopback, a wyszukiwanie
ze wskazanych kont działa też pod publicznym adresem Cenowca. Po potwierdzeniu
adresu e-mail konto z listy otrzyma przełącznik **Użyj ChatGPT w tym
wyszukiwaniu**. Przy zmianie listy w `.env` odtwórz kontener aplikacji, żeby
procesy HTTP i kolejki wczytały ustawienia. [Dokumentacja logowania OpenAI](https://developers.openai.com/siwc/token-sharing-open-source/sign-in)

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
