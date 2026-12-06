## Konfiguracja właściciela i testy

* Nie zmieniaj głównego `.env` w celu wykonania testów, budowania obrazów QA lub uruchamiania atrap usług.
* Używaj osobnego, ignorowanego `.env_tests` lub pliku w ignorowanym katalogu QA.
* Testy mają własne konta, bazę, kolejki, sieć i wolumeny. Nie kopiuj sekretów produkcyjnych do testów.
* Uruchamiaj testy dotyczące bieżącej zmiany lub commita. Pełny zestaw uruchamiaj na wyraźną prośbę właściciela.
* Przed testami zapisz sumę kontrolną głównego `.env`; po testach potwierdź, że plik się nie zmienił.
* Po zakończeniu opisz zmiany konfiguracji i wymagane działania na VPS. Jawnie potwierdź, czy zmieniano `.env`.
* Zmiany produkcyjnego `.env` wykonuj wyłącznie w ramach wyraźnie zleconej zmiany konfiguracji, nigdy jako efekt uboczny testów.

## Commit i wersja

* Po weryfikacji utwórz lokalny commit obejmujący zmiany wykonane dla zadania.
* Ustal wersję według SemVer i zapisz ją w `APP_VERSION` w śledzonym `.env.example`.
* W podsumowaniu podaj krótki hash commita oraz wersję aplikacji w formacie SemVer.
