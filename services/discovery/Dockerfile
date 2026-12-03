# check=skip=InvalidDefaultArgInFrom

ARG PYTHON_IMAGE
FROM ${PYTHON_IMAGE}
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 \
    PLAYWRIGHT_BROWSERS_PATH=/opt/playwright HOME=/home/discovery
WORKDIR /app
COPY requirements.txt ./
RUN apt-get update && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends libatomic1 \
    && python -m pip install --no-cache-dir --upgrade pip setuptools wheel \
    && python -m pip install --no-cache-dir -r requirements.txt \
    && python -m playwright install --with-deps chromium \
    && python -m pip check \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 10001 --shell /bin/bash discovery \
    && mkdir -p /app/browser-state \
    && chown -R discovery:discovery /app /opt/playwright
COPY --chown=discovery:discovery backend ./backend
COPY --chown=discovery:discovery scripts ./scripts
COPY --chown=discovery:discovery countries.json stores.json ./
USER discovery
EXPOSE 8000
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
  CMD python -c "import urllib.request; urllib.request.urlopen('http://localhost:8000/health')" || exit 1
CMD ["uvicorn", "backend.main:app", "--host", "0.0.0.0", "--port", "8000"]
