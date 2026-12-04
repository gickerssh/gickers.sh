# ---- Stage 1: build the static gickers-ssh gateway (pure Go, no CGO) ----
FROM golang:1.26-bookworm AS ssh-build
WORKDIR /src
COPY cmd/gickers-ssh/go.mod cmd/gickers-ssh/go.sum ./
RUN go mod download
COPY cmd/gickers-ssh/ ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags='-s -w' -o /out/gickers-ssh .

# ---- Stage 2: runtime (FrankenPHP worker mode + git + PHP app) ----
# Debian base (glibc): most reliable combo for FFI + pcntl worker mode + git-lfs.
FROM dunglas/frankenphp:1-php8.4-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        git-lfs \
        gnupg \
        postgresql-client \
    && install -m 0755 -d /etc/apt/keyrings \
    && curl -fsSL https://download.docker.com/linux/debian/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg \
    && chmod a+r /etc/apt/keyrings/docker.gpg \
    && echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/debian bookworm stable" > /etc/apt/sources.list.d/docker.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        docker-ce-cli \
        docker-compose-plugin \
        docker-buildx-plugin \
    && ln -sf /usr/libexec/docker/cli-plugins/docker-compose /usr/local/bin/docker-compose \
    && git lfs install --system \
    && rm -rf /var/lib/apt/lists/*

# Extensions required by gickers.sh plus the Postgres / SQLite drivers.
# (pdo_sqlite powers `soft admin db:import-sqlite`; pdo_pgsql is the runtime DB.)
RUN install-php-extensions ev ffi gd mbstring pcntl posix pdo_pgsql pdo_sqlite intl opcache zip

WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG APP_ENV=prod
ENV APP_ENV=${APP_ENV}
ARG APP_VERSION=dev
ENV APP_VERSION=${APP_VERSION}

RUN if [ "$APP_ENV" != "prod" ]; then \
        printf "opcache.enable=0\nopcache.enable_cli=0\n" > /usr/local/etc/php/conf.d/opcache-dev.ini; \
    else \
        mkdir -p /tmp/opcache-cli \
        && chmod 1777 /tmp/opcache-cli \
        && printf "opcache.enable=1\nopcache.enable_cli=1\nopcache.jit=tracing\nopcache.jit_buffer_size=64M\nopcache.memory_consumption=192\nopcache.interned_strings_buffer=16\nopcache.max_accelerated_files=20000\nopcache.validate_timestamps=0\nopcache.file_cache=/tmp/opcache-cli\nopcache.file_cache_consistency_checks=0\n" > /usr/local/etc/php/conf.d/opcache-prod.ini; \
    fi

# Install PHP dependencies first so Docker caches this layer across source edits.
COPY composer.json composer.lock ./
RUN if [ "$APP_ENV" = "prod" ]; then \
        composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-autoloader; \
    else \
        composer install --no-scripts --no-interaction --prefer-dist --no-autoloader; \
    fi

# Application source + the freshly built Go gateway.
COPY . .
COPY --from=ssh-build /out/gickers-ssh /usr/local/bin/gickers-ssh
RUN ln -sf /usr/local/bin/gickers-ssh /app/bin/gickers-ssh \
    && if [ "$APP_ENV" = "prod" ]; then \
           composer dump-autoload --optimize --no-dev --no-scripts; \
       else \
           composer dump-autoload --optimize --no-scripts; \
       fi \
    && chmod +x bin/soft bin/console /usr/local/bin/gickers-ssh \
    && touch .env

# soft:serve prepares state and supervises the requested component(s).
# Compose overrides the command per service (--only=init|ssh|http|worker).
ENTRYPOINT ["php", "bin/soft"]
CMD ["serve"]
