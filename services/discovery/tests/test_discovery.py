import asyncio
import pytest

from fastapi.testclient import TestClient

from backend.config import Settings, settings
from backend.countries import resolve_country_codes
from backend.main import app, search_service
from backend.scraper.parser import _parse_price
from backend.scraper.google_shopping import CaptchaError
from backend.services.search import SearchService
from backend.stores.registry import COUNTRY_INFO, is_reputable_store


@pytest.fixture(autouse=True)
def isolated_browser_circuit(monkeypatch):
    monkeypatch.setattr(search_service, '_browser_pause', None)


def test_polish_country_and_prices():
    assert COUNTRY_INFO["PL"]["currency"] == "PLN"
    assert _parse_price("129,99 zł", "PL") == (129.99, "PLN")
    assert _parse_price("1 299,99 zł", "PL") == (1299.99, "PLN")
    assert _parse_price("$129.99", "US") == (129.99, "USD")


def test_all_supported_countries_expand_from_local_metadata_with_poland_first():
    countries = resolve_country_codes(['ALL'], 'PL')
    assert countries[0] == 'PL'
    assert set(countries) == set(COUNTRY_INFO)
    assert len(countries) == len(set(countries))
    assert resolve_country_codes(['de', 'PL', 'DE'], 'PL') == ['PL', 'DE']
    with pytest.raises(ValueError):
        resolve_country_codes(['ALL', 'INVALID'], 'PL')


def test_all_country_search_finishes_the_primary_country_before_foreign_requests(monkeypatch):
    service = SearchService()
    calls = []

    async def country(_query, code, _limit):
        calls.append(('start', code))
        await asyncio.sleep(.001)
        calls.append(('end', code))
        return []

    monkeypatch.setattr(service, '_search_country', country)
    result = asyncio.run(service.search('Fixture', ['ALL'], primary_country='PL'))
    assert calls[:2] == [('start', 'PL'), ('end', 'PL')]
    assert set(result) == set(COUNTRY_INFO)
    assert list(result)[0] == 'PL'
    assert len([item for item in calls if item[0] == 'start']) == len(COUNTRY_INFO)


def test_country_deadlines_apply_after_entering_the_concurrency_slot(monkeypatch):
    monkeypatch.setattr(settings, 'COUNTRY_TIMEOUT', .02)
    monkeypatch.setattr(settings, 'MAX_CONCURRENT_SCRAPES', 1)
    service = SearchService()
    service._backend = 'playwright'
    started, cancelled = [], []

    async def slow(_query, code, _limit):
        started.append(code)
        try:
            await asyncio.sleep(10)
        finally:
            cancelled.append(code)

    monkeypatch.setattr(service, '_search_playwright', slow)
    diagnostics = []
    result = asyncio.run(service.search('Fixture', ['PL', 'DE'], diagnostics=diagnostics))
    assert set(started) == set(cancelled) == {'PL', 'DE'}
    assert result == {'PL': [], 'DE': []}
    assert [row['status'] for row in diagnostics] == ['timeout', 'timeout']


def test_total_deadline_keeps_finished_countries_and_identifies_only_the_unfinished_country(monkeypatch):
    monkeypatch.setattr(settings, 'API_KEY', 'test-key')
    monkeypatch.setattr(settings, 'SEARCH_TIMEOUT', .05)
    cancelled = []

    async def country(_query, code, _limit):
        if code == 'DE':
            try:
                await asyncio.sleep(10)
            finally:
                cancelled.append(code)
        return [{'title': 'Fixture product', 'price': 100, 'store_link': 'https://'+code.lower()+'.example.test/p/1'}]

    monkeypatch.setattr(search_service, '_search_country', country)
    with TestClient(app) as client:
        response = client.post('/api/v1/search', headers={'X-API-Key': 'test-key'},
            json={'query': 'Fixture product', 'countries': ['DE', 'PL', 'GB'], 'primary_country': 'PL'})
    result = response.json()
    assert response.status_code == 200
    assert result['status'] == 'partial'
    assert result['total_results'] == 2
    assert result['countries'][0]['country_code'] == 'PL'
    assert [row['country'] for row in result['providers'] if row['status'] == 'timeout'] == ['DE']
    assert cancelled == ['DE']


def test_a_primary_country_captcha_reports_paused_foreign_browser_markets(monkeypatch):
    monkeypatch.setattr(settings, 'API_KEY', 'test-key')

    async def country(_query, code, _limit):
        if code == 'PL':
            raise CaptchaError('Fixture challenge')
        return [{'title': 'Fixture product', 'price': 100, 'store_link': 'https://shop.example.test/p/1'}]

    monkeypatch.setattr(search_service, '_search_country', country)
    with TestClient(app) as client:
        result = client.post('/api/v1/search', headers={'X-API-Key': 'test-key'},
            json={'query': 'Fixture product', 'countries': ['GB', 'PL'], 'primary_country': 'PL'}).json()
    assert result['status'] == 'unavailable'
    assert result['total_results'] == 0
    assert result['providers'][0]['country'] == 'PL'
    assert result['providers'][0]['status'] == 'captcha'
    assert result['providers'][1]['status'] == 'captcha_paused'


def test_api_accepts_all_countries_and_status_reports_the_expanded_scope(monkeypatch):
    monkeypatch.setattr(settings, 'API_KEY', 'test-key')

    async def country(*_args):
        return []

    monkeypatch.setattr(search_service, '_search_country', country)
    with TestClient(app) as client:
        response = client.post('/api/v1/search', headers={'X-API-Key': 'test-key'},
            json={'query': 'Fixture', 'countries': ['ALL'], 'primary_country': 'PL'})
        status = client.get('/api/v1/status', headers={'X-API-Key': 'test-key'}).json()
    assert response.status_code == 200
    assert len(response.json()['countries']) == len(COUNTRY_INFO)
    assert response.json()['countries'][0]['country_code'] == 'PL'
    assert set(status['countries']) == set(COUNTRY_INFO)
    assert 'primary_country' not in status


def test_structured_partial_results_remain_filtered_when_the_deadline_expires(monkeypatch):
    monkeypatch.setattr(settings, 'API_KEY', 'test-key')
    monkeypatch.setattr(settings, 'SEARCH_TIMEOUT', .04)

    async def country(_query, code, _limit):
        if code == 'DE':
            await asyncio.sleep(10)
        return [{'title': 'Different brand and model', 'price': 100, 'store_link': 'https://shop.example.test/p/1'}]

    monkeypatch.setattr(search_service, '_search_country', country)
    with TestClient(app) as client:
        result = client.post('/api/v1/search', headers={'X-API-Key': 'test-key'},
            json={'brand': 'Samsung', 'model': 'Galaxy S24', 'countries': ['PL', 'DE'], 'primary_country': 'PL'}).json()
    assert result['status'] == 'unavailable'
    assert result['total_results'] == 0


def test_legacy_compose_env_with_empty_new_limits_still_starts():
    config = Settings(REQUEST_TIMEOUT="", SEARCH_TIMEOUT="", MAX_CONCURRENT_SCRAPES="")
    assert config.REQUEST_TIMEOUT > 0
    assert config.SEARCH_TIMEOUT > config.REQUEST_TIMEOUT
    assert config.MAX_CONCURRENT_SCRAPES > 0


def test_identifier_search_never_returns_unmatched_fallback(monkeypatch):
    service = SearchService()

    async def wrong_result(**_kwargs):
        return {"PL": [{"title": "Inny produkt", "url": "https://example.com/item"}]}

    monkeypatch.setattr(service, "search", wrong_result)
    result = asyncio.run(service.structured_search(
        query="Samsung Galaxy S24", brand="Samsung", model="Galaxy S24",
        countries=["PL"], max_results=10,
    ))
    assert result == {"PL": []}


def test_api_is_authenticated_and_returns_only_direct_priced_offers(monkeypatch):
    monkeypatch.setattr(settings, "API_KEY", "test-key")

    async def offers(**_kwargs):
        return {"PL": [
            {"title": "Telefon", "price": 1299.99, "store_link": "https://www.x-kom.pl/p/1", "store_name": "x-kom"},
            {"title": "Pośrednik", "price": 100, "store_link": "javascript:alert(1)"},
            {"title": "Bez ceny", "price": None, "store_link": "https://example.com/p"},
        ]}

    monkeypatch.setattr(search_service, "search", offers)
    with TestClient(app) as client:
        assert client.post("/api/v1/search", json={"query": "Telefon", "countries": ["PL"]}).status_code == 401
        countries = client.get("/api/v1/countries", headers={"X-API-Key": "test-key"})
        assert countries.status_code == 200
        assert any(country["code"] == "PL" for country in countries.json())
        response = client.post("/api/v1/search", headers={"X-API-Key": "test-key"},
                               json={"query": "Telefon", "countries": ["PL"]})
        assert response.status_code == 200
        assert response.json()["total_results"] == 1
        assert response.json()["countries"][0]["results"][0]["currency"] == "PLN"
        assert is_reputable_store("x-kom.pl", "PL")


def test_captcha_is_a_provider_failure_not_an_empty_success(monkeypatch):
    monkeypatch.setattr(settings, "API_KEY", "test-key")

    async def captcha(*_args, **_kwargs):
        raise CaptchaError("Google challenge")

    monkeypatch.setattr(search_service, "_search_country", captcha)
    with TestClient(app) as client:
        response = client.post("/api/v1/search", headers={"X-API-Key": "test-key"},
                               json={"query": "Giorgio Beverly Hills", "countries": ["PL"]})
        assert response.status_code == 200
        assert response.json()["status"] == "unavailable"
        assert response.json()["providers"][0]["status"] == "captcha"


def test_total_deadline_cancels_provider_and_returns_a_diagnostic(monkeypatch):
    monkeypatch.setattr(settings, "API_KEY", "test-key")
    monkeypatch.setattr(settings, "SEARCH_TIMEOUT", .03)
    cancelled = []

    async def slow(**_kwargs):
        try:
            await asyncio.sleep(10)
        finally:
            cancelled.append(True)

    monkeypatch.setattr(search_service, "search", slow)
    with TestClient(app) as client:
        response = client.post("/api/v1/search", headers={"X-API-Key": "test-key"},
                               json={"query": "Telefon", "countries": ["PL"]})
        assert response.status_code == 200
        assert response.json()["status"] == "unavailable"
        assert response.json()["providers"][0]["status"] == "timeout"
        assert cancelled == [True]


def test_provider_http_errors_do_not_log_api_keys(monkeypatch, caplog):
    import httpx
    service = SearchService()
    diagnostics = []

    async def denied(*_args):
        request = httpx.Request("GET", "https://example.test/search?api_key=SECRET_VALUE")
        raise httpx.HTTPStatusError("SECRET_VALUE", request=request, response=httpx.Response(403, request=request))

    monkeypatch.setattr(service, "_search_country", denied)
    assert asyncio.run(service.search("Telefon", ["PL"], diagnostics=diagnostics)) == {"PL": []}
    assert diagnostics[0]["status"] == "provider_access_denied"
    assert "SECRET_VALUE" not in caplog.text


def test_provider_status_is_authenticated_and_does_not_expose_keys(monkeypatch):
    monkeypatch.setattr(settings, "API_KEY", "test-key")
    monkeypatch.setattr(settings, "SERPAPI_KEY", "secret-serpapi")
    with TestClient(app) as client:
        assert client.get("/api/v1/status").status_code == 401
        response = client.get("/api/v1/status", headers={"X-API-Key": "test-key"})
        assert response.status_code == 200
        assert response.json()["serpapi_configured"] is True
        assert "secret-serpapi" not in response.text


def test_api_only_reports_missing_provider_without_opening_a_browser(monkeypatch):
    from backend.google_session import GoogleSessionStore

    monkeypatch.setattr(settings, "API_ONLY", True)
    monkeypatch.setattr(settings, "SERPAPI_KEY", None)
    monkeypatch.setattr(settings, "API_KEY", "test-key")
    monkeypatch.setattr(search_service, "_backend", SearchService()._backend)

    def unexpected_call(*args, **kwargs):
        pytest.fail("API-only mode accessed saved browser state or started a search")

    monkeypatch.setattr(GoogleSessionStore, "diagnostics", unexpected_call)
    monkeypatch.setattr(search_service, "_search_country", unexpected_call)
    with TestClient(app) as client:
        headers = {"X-API-Key": "test-key"}
        status = client.get("/api/v1/status", headers=headers).json()
        assert status["backend"] == "unavailable"
        assert status["api_only"] is True
        assert status["google_sessions"] == []

        response = client.post("/api/v1/search", headers=headers,
                               json={"brand": "Fixture", "model": "ABC", "upc": "1234567890123", "countries": ["ALL"]})
        assert response.status_code == 200
        result = response.json()
        assert result["status"] == "unavailable"
        assert {country["country_code"] for country in result["countries"]} == set(COUNTRY_INFO)
        assert result["providers"] == [{"provider": "discovery", "status": "provider_not_configured", "results": 0}]


def test_api_only_selects_a_configured_provider(monkeypatch):
    monkeypatch.setattr(settings, "API_ONLY", True)
    monkeypatch.setattr(settings, "SERPAPI_KEY", "test-serpapi")
    assert SearchService()._backend == "serpapi"

    monkeypatch.setenv("SERPER_API_KEY", "obsolete-key")
    assert SearchService()._backend == "serpapi"
    monkeypatch.setattr(settings, "SERPAPI_KEY", None)
    assert SearchService()._backend == "unavailable"


@pytest.mark.parametrize(("override", "expected"), [
    ({}, "ok"),
    ({"plan_monthly_price": 25}, "requires_free_plan"),
    ({"plan_monthly_price": False}, "requires_free_plan"),
    ({"plan_renewal_date": None}, "requires_free_plan"),
    ({"extra_credits": 10}, "requires_free_plan"),
    ({"plan_searches_left": 0}, "quota_exhausted"),
])
def test_serpapi_uses_only_the_available_renewable_free_allowance(monkeypatch, override, expected):
    import httpx

    monkeypatch.setattr(settings, "SERPAPI_KEY", "test-key")
    requests = []

    def respond(request):
        requests.append(request.url.path)
        if request.url.path == "/account.json":
            return httpx.Response(200, json={
                "plan_monthly_price": 0, "plan_renewal_date": "2027-01-01",
                "searches_per_month": 250, "plan_searches_left": 1, "extra_credits": 0,
            } | override)
        assert request.url.path == "/search.json"
        return httpx.Response(200, json={"shopping_results": []})

    client = httpx.AsyncClient
    monkeypatch.setattr(httpx, "AsyncClient", lambda **kwargs: client(
        transport=httpx.MockTransport(respond), **kwargs,
    ))
    diagnostics = []
    assert asyncio.run(SearchService().search("Telefon", ["PL"], diagnostics=diagnostics)) == {"PL": []}
    assert [entry["status"] for entry in diagnostics] == [expected]
    assert requests == (["/account.json", "/search.json"] if expected == "ok" else ["/account.json"])


@pytest.mark.parametrize(("remaining", "expected"), [(250, "ok"), (0, "quota_exhausted")])
def test_serpapi_account_tile_reads_quota_without_searching(monkeypatch, remaining, expected):
    import httpx

    monkeypatch.setattr(settings, "API_KEY", "internal-token")
    monkeypatch.setattr(settings, "SERPAPI_KEY", "private-provider-key")
    requests = []

    def respond(request):
        requests.append(request.url.path)
        assert request.method == "GET"
        assert request.url.params["api_key"] == "private-provider-key"
        return httpx.Response(200, json={
            "plan_monthly_price": 0.0, "searches_per_month": 250,
            "plan_searches_left": remaining, "extra_credits": 0, "plan_renewal_date": "2027-01-07",
            "api_key": "private-provider-key", "account_email": "private@example.test",
        })

    client = httpx.AsyncClient
    monkeypatch.setattr(httpx, "AsyncClient", lambda **kwargs: client(
        transport=httpx.MockTransport(respond), **kwargs,
    ))
    with TestClient(app) as web:
        assert web.get("/api/v1/providers/serpapi").status_code == 401
        result = web.get("/api/v1/providers/serpapi", headers={"X-API-Key": "internal-token"})

    assert result.status_code == 200
    assert result.json() == {
        "status": expected, "limit": 250, "remaining": remaining, "renewal_date": "2027-01-07",
    }
    assert requests == ["/account.json"]


def test_provider_status_includes_safe_google_session_diagnostics(tmp_path, monkeypatch):
    from backend.google_session import GoogleSessionStore
    monkeypatch.setattr(settings, "API_KEY", "test-key")
    monkeypatch.setattr(settings, "BROWSER_STATE_DIR", str(tmp_path))
    GoogleSessionStore(tmp_path).save('PL', 'private-agent', {
        'cookies': [{'name': 'private-cookie', 'value': 'PRIVATE_COOKIE', 'domain': '.google.pl', 'path': '/'}], 'origins': [],
    })
    with TestClient(app) as client:
        assert client.get('/api/v1/status').status_code == 401
        response = client.get('/api/v1/status', headers={'X-API-Key': 'test-key'})
        session = next(item for item in response.json()['google_sessions'] if item['country'] == 'PL')
        assert session['status'] == 'loaded'
        assert session['unexpired_cookies_count'] == 1
        assert 'PRIVATE_COOKIE' not in response.text
        assert 'private-cookie' not in response.text
        assert 'private-agent' not in response.text
