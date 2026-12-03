<?php

namespace App\Console\Commands;

use App\Services\Helpers\IntegrationHelper;
use App\Services\ProductDiscoveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class DiagnoseSearch extends Command
{
    protected $signature = 'cenowiec:diagnose-search {--query= : Opcjonalna fraza do rzeczywistej próby wyszukiwania}';

    protected $description = 'Sprawdza efektywną konfigurację i połączenia wyszukiwania bez ujawniania kluczy.';

    public function handle(): int
    {
        $discovery = config('services.discovery', []);
        $searx = IntegrationHelper::getSearchSettings();
        $this->table(['Ustawienie', 'Wartość'], [
            ['Discovery aktywne', ProductDiscoveryService::isEnabled() ? 'tak' : 'nie'],
            ['Discovery adres', $this->safeUrl((string) ($discovery['base_url'] ?? ''))],
            ['Klucz aplikacja → discovery', filled($discovery['api_key'] ?? null) ? 'ustawiony' : 'brak'],
            ['Limit aplikacji / całego discovery [s]', ($discovery['timeout'] ?? '?').' / '.($discovery['search_timeout'] ?? '?')],
            ['SearXNG aktywne', IntegrationHelper::isSearchEnabled() ? 'tak' : 'nie'],
            ['SearXNG adres', $this->safeUrl((string) ($searx['url'] ?? ''))],
            ['SearXNG język', $searx['language'] ?? 'domyślny'],
            ['Dodatkowe ustawienia SearXNG z bazy', filled(data_get(IntegrationHelper::getSettings(), 'searxng')) ? 'tak, mają pierwszeństwo przed domyślnymi z .env' : 'nie'],
        ]);
        $failed = false;
        if ((int) ($discovery['timeout'] ?? 0) <= (float) ($discovery['search_timeout'] ?? 0)) {
            $this->warn('DISCOVERY_TIMEOUT musi być większy niż DISCOVERY_SEARCH_TIMEOUT. Aplikacja może przerwać połączenie przed odpowiedzią discovery.');
            $failed = true;
        }
        $base = rtrim((string) ($discovery['base_url'] ?? ''), '/');
        if ($base !== '') {
            $failed = ! $this->probe('Discovery - proces', fn () => Http::timeout(5)->get($base.'/health')) || $failed;
            $failed = ! $this->probe('Discovery - uwierzytelnianie i dostawcy', function () use ($base, $discovery) {
                $response = Http::timeout(5)->withHeaders(['X-API-Key' => (string) ($discovery['api_key'] ?? '')])->get($base.'/api/v1/status');
                if ($response->successful()) {
                    $this->line('Dostawca: '.(string) $response->json('backend').'; Serper: '.($response->json('serper_configured') ? 'ustawiony' : 'brak').'; SerpAPI: '.($response->json('serpapi_configured') ? 'ustawiony' : 'brak').'.');
                    if ($response->json('backend') === 'playwright') {
                        $this->warn('Chromium korzysta bezpośrednio z Google. CAPTCHA lub ograniczenie dostawcy nie jest dowodem awarii sieci VPS.');
                    }
                } elseif ($response->status() === 404) {
                    $this->warn('Przebuduj obraz discovery: działająca wersja nie ma endpointu diagnostycznego.');
                }

                return $response;
            }) || $failed;
        }
        $scraper = rtrim((string) config('cenowiec.scraper_api_url'), '/');
        if ($scraper !== '') {
            $failed = ! $this->probe('Scraper - proces', fn () => Http::timeout(5)->get($scraper.'/health')) || $failed;
        }
        $query = trim((string) $this->option('query'));
        if ($query !== '') {
            if (ProductDiscoveryService::isEnabled()) {
                try {
                    $client = app(ProductDiscoveryService::class);
                    $this->line('Discovery - dopasowane oferty: '.$client->search($query)->count());
                    foreach ($client->diagnostics as $provider) {
                        if (($provider['status'] ?? 'ok') !== 'ok') {
                            $this->warn('Discovery: '.ProductDiscoveryService::failureLabel($provider['status']).'.');
                            $failed = true;
                        }
                    }
                } catch (Throwable $e) {
                    $this->error('Discovery - próba wyszukiwania nie powiodła się: '.$e::class);
                    $failed = true;
                }
            }
            if (IntegrationHelper::isSearchEnabled()) {
                $failed = ! $this->probe('SearXNG - wyszukiwanie JSON', function () use ($searx, $query) {
                    $response = Http::timeout(max(1, (int) ($searx['timeout'] ?? 15)))->get($searx['url'], ['q' => $query, 'format' => 'json', 'language' => $searx['language'] ?? null]);
                    if ($response->successful()) {
                        $this->line('SearXNG - wyniki: '.count($response->json('results', [])).'; niedostępne silniki: '.count($response->json('unresponsive_engines', [])));
                    }

                    return $response;
                }) || $failed;
            }
        } elseif (IntegrationHelper::isSearchEnabled()) {
            $this->line('Użyj --query="nazwa produktu", aby sprawdzić rzeczywiste wyniki dostawców. Sam status procesu nie potwierdza ich dostępności.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function probe(string $name, callable $request): bool
    {
        $started = microtime(true);
        try {
            $response = $request();
            $this->line($name.': HTTP '.$response->status().', '.round((microtime(true) - $started) * 1000).' ms');

            return $response->successful();
        } catch (Throwable $e) {
            $this->error($name.': brak poprawnej odpowiedzi ('.$e::class.').');

            return false;
        }
    }

    private function safeUrl(string $url): string
    {
        $parts = parse_url($url);

        return isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '') : 'brak';
    }
}
