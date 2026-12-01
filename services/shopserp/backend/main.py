"""Search-only ShopSerp service for LowPriceShop."""

from __future__ import annotations

import hmac
import json
from contextlib import asynccontextmanager
from pathlib import Path

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, Field, model_validator

from backend.config import settings
from backend.scraper.google_shopping import close_browser
from backend.services.search import SearchService
from backend.stores.registry import (
    COUNTRY_INFO,
    get_supported_countries,
    identify_store,
    is_reputable_store,
    register_custom_store,
)


class SearchRequest(BaseModel):
    query: str | None = Field(default=None, max_length=1024)
    upc: str | None = Field(default=None, max_length=64)
    part_number: str | None = Field(default=None, max_length=128)
    sku: str | None = Field(default=None, max_length=128)
    brand: str | None = Field(default=None, max_length=256)
    model: str | None = Field(default=None, max_length=256)
    condition: str | None = None
    countries: list[str] | None = None
    max_results: int = Field(default=30, ge=1, le=100)

    @model_validator(mode="after")
    def validate_request(self) -> "SearchRequest":
        if not any((self.query, self.upc, self.part_number, self.brand, self.model)):
            raise ValueError("Provide a query or product identifier")
        if self.condition not in (None, "new", "used", "refurbished", "any"):
            raise ValueError("Unsupported condition")
        if self.countries is not None and any(cc.upper() not in COUNTRY_INFO for cc in self.countries):
            raise ValueError("Unsupported country")
        return self


def require_api_key(x_api_key: str | None = Header(default=None)) -> None:
    if not settings.API_KEY:
        raise HTTPException(status_code=503, detail="API_KEY is not configured")
    if not x_api_key or not hmac.compare_digest(x_api_key, settings.API_KEY):
        raise HTTPException(status_code=401, detail="Invalid API key")


def load_stores() -> None:
    path = Path(settings.STORES_FILE) if settings.STORES_FILE else Path(__file__).resolve().parents[1] / "stores.json"
    stores = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(stores, list):
        raise ValueError("STORES_FILE must contain a list")
    for store in stores:
        register_custom_store(**store)


@asynccontextmanager
async def lifespan(_app: FastAPI):
    load_stores()
    yield
    await close_browser()


app = FastAPI(title="LowPriceShop Product Discovery", lifespan=lifespan)
search_service = SearchService()


@app.get("/health")
async def health() -> dict[str, str]:
    return {"status": "ok"}


@app.get("/api/v1/countries", dependencies=[Depends(require_api_key)])
async def countries() -> list[dict[str, str | int]]:
    return get_supported_countries()


@app.get("/api/v1/stores/check", dependencies=[Depends(require_api_key)])
async def check_store(domain: str, country_code: str) -> dict[str, str | bool]:
    if country_code.upper() not in COUNTRY_INFO:
        raise HTTPException(status_code=422, detail="Unsupported country")
    name, _ = identify_store(domain)
    return {"domain": domain, "country_code": country_code.upper(), "store_name": name,
            "is_reputable": is_reputable_store(domain, country_code)}


@app.post("/api/v1/search", dependencies=[Depends(require_api_key)])
async def search(body: SearchRequest) -> dict:
    requested_countries = body.countries if body.countries is not None else settings.default_countries_list
    country_codes = [cc.upper() for cc in requested_countries]
    if not country_codes or any(cc not in COUNTRY_INFO for cc in country_codes):
        raise HTTPException(status_code=422, detail="Unsupported country")

    if any((body.upc, body.part_number, body.brand, body.model)):
        grouped = await search_service.structured_search(
            query=body.query, upc=body.upc, part_number=body.part_number,
            sku=body.sku, brand=body.brand, model=body.model,
            condition=body.condition, countries=country_codes, max_results=body.max_results,
        )
    else:
        grouped = await search_service.search(
            query=body.query or "", countries=country_codes, max_results=body.max_results,
        )
        if body.condition and body.condition != "any":
            grouped = {cc: search_service.filter_results(items, condition=body.condition)
                       for cc, items in grouped.items()}

    countries_response = []
    for cc in country_codes:
        valid = []
        for item in grouped.get(cc, []):
            url = item.get("store_link") or item.get("product_link") or item.get("url")
            if not isinstance(url, str) or not url.startswith(("https://", "http://")):
                continue
            if item.get("price") is None or not item.get("title"):
                continue
            valid.append({**item, "url": url, "currency": item.get("currency") or COUNTRY_INFO[cc]["currency"]})
        countries_response.append({"country_code": cc, "country_name": COUNTRY_INFO[cc]["name"],
                                   "currency": COUNTRY_INFO[cc]["currency"],
                                   "results": valid, "result_count": len(valid)})

    return {"query": body.query or body.upc or body.part_number or "",
            "countries": countries_response,
            "total_results": sum(c["result_count"] for c in countries_response)}
