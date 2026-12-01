import asyncio

from fastapi.testclient import TestClient

from backend.config import settings
from backend.main import app, search_service
from backend.scraper.parser import _parse_price
from backend.services.search import SearchService
from backend.stores.registry import COUNTRY_INFO, is_reputable_store


def test_polish_country_and_prices():
    assert COUNTRY_INFO["PL"]["currency"] == "PLN"
    assert _parse_price("129,99 zł", "PL") == (129.99, "PLN")
    assert _parse_price("1 299,99 zł", "PL") == (1299.99, "PLN")
    assert _parse_price("$129.99", "US") == (129.99, "USD")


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
