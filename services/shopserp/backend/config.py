"""Configuration of the search-only ShopSerp service."""

from __future__ import annotations

from pydantic import field_validator
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=".env", env_file_encoding="utf-8", extra="ignore")

    REQUEST_TIMEOUT: int = 30
    MAX_CONCURRENT_SCRAPES: int = 3
    SERPER_API_KEY: str | None = None
    SERPAPI_KEY: str | None = None
    DEFAULT_COUNTRIES: str = ""
    API_KEY: str | None = None
    COUNTRIES_FILE: str | None = None
    STORES_FILE: str | None = None
    LOG_LEVEL: str = "INFO"

    @property
    def default_countries_list(self) -> list[str]:
        return [code.strip().upper() for code in self.DEFAULT_COUNTRIES.split(",") if code.strip()]

    @field_validator("SERPER_API_KEY", "SERPAPI_KEY", "API_KEY", "COUNTRIES_FILE", "STORES_FILE", mode="before")
    @classmethod
    def empty_str_to_none(cls, value: object) -> object:
        return None if isinstance(value, str) and not value.strip() else value


settings = Settings()
