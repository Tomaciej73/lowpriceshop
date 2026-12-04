## Publiczna aplikacja dla wielu użytkowników

Złota zasada właściciela projektu: Cenowiec jest uniwersalną, publiczną aplikacją
dla klientów końcowych. Podstawowy przepływ to URL lub nazwa produktu, wyszukiwanie
przez kilka dostępnych silników, weryfikacja i prezentacja wyników.

* .env zawiera połączenia, klucze usług, parametry uruchomienia i techniczne limity serwera.
* .env nie definiuje osobistych słów, tagów, wykluczeń sklepów, rynków ani nazw produktów.
* Preferencje wyszukiwania zapisuj w bazie osobno dla konta i udostępniaj w interfejsie.
* Opcjonalne wykluczenia słów i sklepów są domyślnie puste. Nie narzucaj gotowej listy.
* Produkty, tagi, źródła, historia, alerty, wyniki i pamięć podręczna muszą respektować właściciela.
* Zadania w tle korzystają z kontekstu zlecającego użytkownika; nie z konta administratora.
* Zwykłe wyszukiwanie działa bez ręcznego konfigurowania reguł przez klienta.
* Weryfikacja danych oferty i zabezpieczenia techniczne pozostają niezależne od preferencji.
* Nie zamieniaj publicznej aplikacji w jedną prywatną konfigurację administratora.
