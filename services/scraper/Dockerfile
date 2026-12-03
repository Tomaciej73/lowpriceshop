# check=skip=InvalidDefaultArgInFrom

ARG PYTHON_IMAGE
FROM ${PYTHON_IMAGE}

ARG TARGETARCH
ARG API_VERSION
ARG TZ
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PYTHONIOENCODING=UTF-8 \
    API_VERSION=${API_VERSION} TZ=${TZ} HOME=/home/scraper

WORKDIR /SeleniumBase
COPY scripts/apt-get-retry /usr/local/bin/apt-get-retry
RUN chmod +x /usr/local/bin/apt-get-retry \
    && echo 'Acquire::Retries "5";' > /etc/apt/apt.conf.d/80-retries \
    && apt-get update && apt-get upgrade -y \
    && apt-get-retry install -y --no-install-recommends \
        ca-certificates curl unzip xvfb xauth fonts-liberation \
        libasound2t64 libatk-bridge2.0-0t64 libatk1.0-0t64 libatspi2.0-0t64 \
        libcups2t64 libdbus-1-3 libdrm2 libgbm1 libgtk-3-0t64 libnspr4 libnss3 \
        libvulkan1 libxcomposite1 libxdamage1 libxfixes3 libxkbcommon0 libxrandr2 \
    && if [ "$TARGETARCH" = "arm64" ]; then \
        apt-get-retry install -y --no-install-recommends chromium chromium-driver; \
    else \
        curl --fail --location --retry 5 https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb -o /tmp/chrome.deb \
        && apt-get-retry install -y --no-install-recommends /tmp/chrome.deb \
        && rm /tmp/chrome.deb; \
    fi \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 10001 --shell /bin/bash scraper

COPY requirements.txt ./
COPY patches/enable_browser_sandbox.py /tmp/enable_browser_sandbox.py
RUN python -m pip install --no-cache-dir --upgrade pip setuptools wheel \
    && python -m pip install --no-cache-dir -r requirements.txt \
    && python /tmp/enable_browser_sandbox.py \
    && rm /tmp/enable_browser_sandbox.py \
    && python -m pip check

COPY --chown=scraper:scraper api ./api
COPY --chown=scraper:scraper scripts ./scripts
RUN mkdir -p api/cache api/screenshots api/user_scripts \
    && chown -R scraper:scraper /SeleniumBase \
    && chmod +x api/docker-entrypoint-api.sh

RUN if [ "$TARGETARCH" != "arm64" ]; then seleniumbase get chromedriver --path; fi \
    && python -c "import pathlib, seleniumbase, shutil; shutil.chown(pathlib.Path(seleniumbase.__file__).parent / 'drivers', user='scraper', group='scraper')"
USER scraper
EXPOSE 3000
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD python -c "import os, urllib.request; urllib.request.urlopen('http://127.0.0.1:' + os.environ['API_PORT'] + '/health', timeout=3)" || exit 1
ENTRYPOINT ["/SeleniumBase/api/docker-entrypoint-api.sh"]
