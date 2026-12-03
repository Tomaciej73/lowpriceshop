## Zasady zapisu myślników

* Nigdy nie używaj znaku Unicode U+2014 (EM DASH).
* Jako myślnika używaj wyłącznie zwykłego znaku ASCII `-` (U+002D).
* Stosuj tę zasadę w odpowiedziach dla użytkownika oraz w tekstach interfejsu,
  tytułach, wiadomościach e-mail, logach, komentarzach, dokumentacji i tłumaczeniach.
* Nie generuj zakazanego znaku również przez encje HTML lub sekwencje Unicode
  przeznaczone do wyświetlenia.
* Przy zamianach aktualizuj spójnie teksty źródłowe, klucze tłumaczeń i istniejące
  oczekiwania testów. Zachowuj kodowanie i zakończenia linii plików.
* W parserach danych zewnętrznych zachowuj obsługę różnych separatorów, na przykład
  przez klasę Unicode `\p{Pd}`, bez wprowadzania zakazanego znaku do wyników.
