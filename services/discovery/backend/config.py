"""Configuration of the product discovery service."""

from __future__ import annotations

from pydantic import Field, HttpUrl, field_validator
from pydantic_settings import BaseSettings, SettingsConfigDict
from pydantic_core import PydanticUseDefault


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=".env", env_file_encoding="utf-8", extra="ignore")

    REQUEST_TIMEOUT: int = Field(default=20, gt=0)
    SEARCH_TIMEOUT: float = Field(default=40, gt=0)
    COUNTRY_TIMEOUT: float = Field(default=30, gt=0)
    MAX_CONCURRENT_SCRAPES: int = Field(default=3, gt=0)
    SERPAPI_KEY: str | None = None
    SERPAPI_BASE_URL: HttpUrl = HttpUrl("https://serpapi.com")
    API_KEY: str | None = None
    API_ONLY: bool = False
    COUNTRIES_FILE: str | None = None
    STORES_FILE: str | None = None
    LOG_LEVEL: str = "INFO"
    BROWSER_STATE_DIR: str | None = None
    BROWSER_SANDBOX: bool = True
    BROWSER_CHANNEL: str = "chromium"
    BROWSER_CHALLENGE_COOLDOWN_SECONDS: int = Field(default=900, ge=0)

    @field_validator("REQUEST_TIMEOUT", "SEARCH_TIMEOUT", "COUNTRY_TIMEOUT", "MAX_CONCURRENT_SCRAPES", "BROWSER_CHALLENGE_COOLDOWN_SECONDS", "BROWSER_CHANNEL", "API_ONLY", "SERPAPI_BASE_URL", mode="before")
    @classmethod
    def empty_value_uses_default(cls, value: object) -> object:
        # Compose passes an empty string when an older .env lacks a newly added key.
        if isinstance(value, str) and not value.strip():
            raise PydanticUseDefault()
        return value

    @field_validator("SERPAPI_KEY", "API_KEY", "COUNTRIES_FILE", "STORES_FILE", "BROWSER_STATE_DIR", mode="before")
    @classmethod
    def empty_str_to_none(cls, value: object) -> object:
        return None if isinstance(value, str) and not value.strip() else value

    @field_validator("SERPAPI_BASE_URL")
    @classmethod
    def require_https(cls, value: HttpUrl) -> HttpUrl:
        if value.scheme != "https" or value.username or value.password or value.query or value.fragment:
            raise ValueError("SERPAPI_BASE_URL must be an HTTPS URL without credentials or query parameters")
        return value


settings = Settings()
