import asyncio

from fastapi.testclient import TestClient

from backend.config import Settings, settings
from backend.main import app, search_service
from backend.scraper.parser import _parse_price
from backend.scraper.google_shopping import CaptchaError
from backend.services.search import SearchService
from backend.stores.registry import COUNTRY_INFO, is_reputable_store


def test_polish_country_and_prices():
    assert COUNTRY_INFO["PL"]["currency"] == "PLN"
    assert _parse_price("129,99 zł", "PL") == (129.99, "PLN")
    assert _parse_price("1 299,99 zł", "PL") == (1299.99, "PLN")
    assert _parse_price("$129.99", "US") == (129.99, "USD")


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
    monkeypatch.setattr(settings, "SERPER_API_KEY", "secret-serper")
    with TestClient(app) as client:
        assert client.get("/api/v1/status").status_code == 401
        response = client.get("/api/v1/status", headers={"X-API-Key": "test-key"})
        assert response.status_code == 200
        assert response.json()["serper_configured"] is True
        assert "secret-serper" not in response.text
