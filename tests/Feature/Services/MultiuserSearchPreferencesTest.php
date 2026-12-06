<?php

namespace Tests\Feature\Services;

use App\Enums\Role;
use App\Enums\VariantSizeSystem;
use App\Filament\Pages\SearchPreferencesPage;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\ProductDiscoveryService;
use App\Services\ProductOfferMonitor;
use App\Services\SearchPreferences;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class MultiuserSearchPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Smartmi Humidifier 3 Lite';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.discovery.enabled' => false, 'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search']);
    }

    private function user(array $preferences = []): User
    {
        $user = User::factory()->create(['role' => Role::User]);
        $user->forceFill(['search_preferences' => $preferences])->save();
        return $user;
    }

    private function html(string $title = self::TITLE): string
    {
        return '<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => $title,
            'offers' => ['@type' => 'Offer', 'price' => '379', 'priceCurrency' => 'GBP', 'availability' => 'https://schema.org/InStock']]).'</script>';
    }

    private function fakeStores(): void
    {
        Http::fake(['searx.example.test/*' => Http::response(['results' => [
            ['title' => self::TITLE, 'url' => 'https://first.example.test/p/1'],
            ['title' => self::TITLE, 'url' => 'https://second.example.test/p/1'],
        ]]), 'first.example.test/*' => Http::response($this->html()),
            'second.example.test/*' => Http::response($this->html()), 'source.example.test/*' => Http::response($this->html())]);
    }

    public function test_default_preferences_do_not_impose_any_keyword_or_domain_blacklist(): void
    {
        $user = $this->user();
        $preferences = SearchPreferences::forUser($user->id);
        $this->assertSame([], $preferences->get('excluded_terms'));
        $this->assertSame([], $preferences->get('excluded_domains'));
        $this->assertTrue($preferences->allowsResult('Filtr do '.self::TITLE, 'https://facebook.com/p/1'));
        $this->assertTrue($preferences->allowsResult('Pokrowiec Case', 'https://ceneo.pl/p/1'));
    }

    public function test_a_regular_user_can_save_only_their_own_preferences(): void
    {
        $first = $this->user();
        $second = $this->user(['excluded_terms' => ['reserved']]);
        $this->actingAs($first);
        $this->get(SearchPreferencesPage::getUrl())->assertOk();
        Livewire::test(SearchPreferencesPage::class)->fillForm([
            'providers' => ['searxng'], 'countries' => ['PL', 'DE'], 'primary_country' => 'PL',
            'language' => 'pl-PL', 'excluded_terms' => ['filtr'], 'excluded_domains' => ['example.org'],
            'variant_size_system' => 'US',
            'monitoring_enabled' => true, 'monitoring_interval' => 7200,
        ])->set('data.user_id', $second->id)->call('save')->assertHasNoFormErrors();
        $this->assertSame(['filtr'], $first->fresh()->search_preferences['excluded_terms']);
        $this->assertSame(['reserved'], $second->fresh()->search_preferences['excluded_terms']);
        $this->assertSame(VariantSizeSystem::American, SearchPreferences::forUser($first->id)->variantSizeSystem());
        $this->assertNull(SearchPreferences::forUser($second->id)->variantSizeSystem());
        $this->assertArrayNotHasKey('user_id', $first->fresh()->search_preferences);
        $this->assertTrue(SearchPreferences::forUser($second->id)->allowsResult('Filtr do produktu', 'https://example.org/p/1'));
    }

    public function test_preference_validation_rejects_an_unknown_engine_and_country(): void
    {
        $this->actingAs($this->user());
        Livewire::test(SearchPreferencesPage::class)->fillForm(['providers' => ['untrusted-engine'], 'countries' => ['UNKNOWN']])
            ->call('save')->assertHasFormErrors();
        $this->assertSame([], auth()->user()->fresh()->search_preferences);
    }

    public function test_priority_must_belong_to_selected_countries(): void
    {
        $this->actingAs($this->user());
        Livewire::test(SearchPreferencesPage::class)->fillForm(['countries' => ['DE'], 'primary_country' => 'PL'])
            ->call('save')->assertHasFormErrors(['primary_country']);
    }

    public function test_size_system_suggestions_follow_the_market_and_leave_the_search_fingerprint_unchanged(): void
    {
        $this->assertSame(VariantSizeSystem::American, (new SearchPreferences(['countries' => ['US']]))->variantSizeSystem());
        $this->assertSame(VariantSizeSystem::European, (new SearchPreferences(['primary_country' => 'PL']))->variantSizeSystem());
        $this->assertSame(VariantSizeSystem::British, (new SearchPreferences(['language' => 'en-GB']))->variantSizeSystem());
        $this->assertSame((new SearchPreferences)->fingerprint(), (new SearchPreferences(['variant_size_system' => 'UK']))->fingerprint());
    }

    public function test_two_users_get_different_results_for_the_same_query_without_sharing_filters_or_cache(): void
    {
        $this->fakeStores();
        $first = $this->user(['providers' => ['searxng'], 'excluded_domains' => ['second.example.test'], 'language' => 'pl-PL']);
        $second = $this->user(['providers' => ['searxng'], 'excluded_domains' => ['first.example.test'], 'language' => 'en-US']);
        $this->actingAs($second);
        $a = SearchService::new()->forUser($first->id)->build(self::TITLE);
        $b = SearchService::new()->forUser($second->id)->build(self::TITLE);
        $this->assertSame(['https://first.example.test/p/1'], $a->getResults()->pluck('url')->all());
        $this->assertSame(['https://second.example.test/p/1'], $b->getResults()->pluck('url')->all());
        $this->assertSame($a->getCachedResultUrls(), SearchService::new(self::TITLE)->forUser($first->id)->getCachedResultUrls());
        $this->assertSame(['https://second.example.test/p/1'], UrlResearch::query()->searchQuery(self::TITLE)->pluck('url')->all());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'searx.example.test') && $request['language'] === 'pl-PL');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'searx.example.test') && $request['language'] === 'en-US');
    }

    public function test_country_choices_come_from_the_account_not_global_environment_configuration(): void
    {
        config(['services.discovery.enabled' => true, 'services.discovery.base_url' => 'https://discovery.example.test',
            'services.discovery.api_key' => 'fixture-key', 'services.discovery.countries' => 'US', 'services.discovery.primary_country' => 'US']);
        Http::fake(['discovery.example.test/*' => Http::response(['countries' => [], 'total_results' => 0])]);
        $first = $this->user(['countries' => ['PL'], 'primary_country' => 'PL']);
        $second = $this->user(['countries' => ['DE'], 'primary_country' => 'DE']);
        $service = new ProductDiscoveryService;
        $service->search(self::TITLE, SearchPreferences::forUser($first->id));
        $service->search(self::TITLE, SearchPreferences::forUser($second->id));
        Http::assertSent(fn ($request) => $request['countries'] === ['PL'] && $request['primary_country'] === 'PL');
        Http::assertSent(fn ($request) => $request['countries'] === ['DE'] && $request['primary_country'] === 'DE');
        Http::assertNotSent(fn ($request) => in_array('US', $request['countries'], true));
    }

    public function test_queue_uses_the_requesting_account_snapshot_even_without_its_login_session(): void
    {
        $this->fakeStores();
        $owner = $this->user(['providers' => ['searxng'], 'excluded_domains' => ['second.example.test']]);
        $this->actingAs($owner);
        $job = new CacheSearchResults(self::TITLE);
        $unique = $job->uniqueId();
        $this->actingAs($this->user(['providers' => ['discovery']]));
        $job->handle();
        $this->assertSame($unique, $job->uniqueId());
        $this->assertSame(['https://first.example.test/p/1'], SearchService::new(self::TITLE)->forUser($owner->id)->getCachedResultUrls());
        $this->assertSame([], SearchService::new(self::TITLE)->getCachedResultUrls());
    }

    public function test_changed_preferences_invalidate_only_that_users_results_and_queue_identity(): void
    {
        $this->fakeStores();
        $owner = $this->user(['providers' => ['searxng']]);
        $this->actingAs($owner);
        $firstJob = new CacheSearchResults(self::TITLE);
        SearchService::new()->build(self::TITLE);
        $this->assertCount(2, SearchService::new(self::TITLE)->getCachedResultUrls());
        $owner->forceFill(['search_preferences' => ['providers' => ['searxng'], 'excluded_terms' => ['filtr']]])->save();
        $secondJob = new CacheSearchResults(self::TITLE);
        $this->assertNotSame($firstJob->uniqueId(), $secondJob->uniqueId());
        $this->assertSame([], SearchService::new(self::TITLE)->getCachedResultUrls());
    }

    public function test_offer_url_is_resolved_and_its_product_name_is_sent_to_the_search_engines(): void
    {
        $this->fakeStores();
        $this->actingAs($this->user(['providers' => ['searxng']]));
        $source = 'https://source.example.test/p/1';
        $service = SearchService::new()->build($source);
        $this->assertSame(self::TITLE, $service->getLookupQuery());
        $this->assertCount(3, $service->getResults());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'searx.example.test') && $request['q'] === self::TITLE);
        $this->assertCount(3, UrlResearch::query()->searchQuery($source)->get());
        $this->assertSame(0, Product::count(), 'Searching must not automatically create a watched product.');
    }

    public function test_blocked_offer_url_does_not_send_the_url_as_a_product_name_to_other_engines(): void
    {
        $this->actingAs($this->user());
        Http::fake(['source.example.test/*' => Http::response('Blocked', 403)]);
        $service = SearchService::new()->build('https://source.example.test/p/1');
        $this->assertCount(0, $service->getResults());
        $this->assertTrue($service->hasProviderFailure());
        Http::assertSentCount(1);
    }

    public function test_monitoring_uses_the_product_owner_preferences_without_any_authenticated_user(): void
    {
        $this->fakeStores();
        config(['product_discovery.enabled' => true]);
        $owner = $this->user(['providers' => ['searxng'], 'excluded_domains' => ['second.example.test'], 'monitoring_interval' => 7200]);
        $product = Product::factory()->for($owner)->create(['title' => self::TITLE, 'auto_discovery_enabled' => true]);
        Auth::logout();
        $result = app(ProductOfferMonitor::class)->run($product);
        $this->assertSame(1, $result['added']);
        $this->assertSame('https://first.example.test/p/1', $product->urls()->sole()->url);
        $this->assertSame(7200, $product->refresh_interval);
    }

    public function test_monitoring_defaults_are_owned_by_the_account_and_existing_products_keep_their_schedule(): void
    {
        config(['product_discovery.enabled' => true]);
        $first = $this->user(['monitoring_enabled' => false]);
        $second = $this->user(['monitoring_enabled' => true, 'monitoring_interval' => 7200]);
        $a = Product::factory()->for($first)->create();
        $b = Product::factory()->for($second)->create();
        $this->assertFalse($a->auto_discovery_enabled);
        $this->assertTrue($b->auto_discovery_enabled);
        $this->assertSame(7200, $b->refresh_interval);
        $second->forceFill(['search_preferences' => ['monitoring_interval' => 3600]])->save();
        $this->assertSame(7200, $b->fresh()->refresh_interval);
    }
}
