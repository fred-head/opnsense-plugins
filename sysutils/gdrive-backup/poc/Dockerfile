FROM php:8.3-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
    && docker-php-ext-install curl \
    && rm -rf /var/lib/apt/lists/*

RUN useradd --create-home --uid 10001 --shell /usr/sbin/nologin poc

WORKDIR /app
COPY --chown=poc:poc src/ /app/src/
COPY --chown=poc:poc bin/ /app/bin/
COPY --chown=poc:poc tests/ /app/tests/
COPY --chown=poc:poc data/ /app/data/
COPY --chown=poc:poc README.md .env.example /app/
RUN chmod 0700 /app/data

USER poc
CMD ["php", "bin/status.php"]
