ARG PHP_VERSION=8.4

FROM php:${PHP_VERSION}-cli-alpine

RUN apk add --no-cache \
        bash \
        bubblewrap \
        ca-certificates \
        curl \
        fd \
        git \
        icu-data-full \
        icu-dev \
        jq \
        linux-headers \
        make \
        nodejs \
        npm \
        oniguruma-dev \
        openssl \
        openssh-client \
        procps \
        python3 \
        ripgrep \
        unzip \
        zip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && docker-php-ext-install \
        intl \
        mbstring \
        pcntl \
        pdo_mysql \
    && printf "\n\n\n\n\n\n" | pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

RUN npm install -g @openai/codex

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --chmod=0755 docker/php/serve-skeleton /usr/local/bin/serve-skeleton
COPY --chmod=0755 docker/php/serve-cms /usr/local/bin/serve-cms

WORKDIR /workspace

EXPOSE 8000

CMD ["sh", "-lc", "if [ ! -f vendor/autoload.php ]; then composer install --no-interaction --prefer-dist; fi; exec tail -f /dev/null"]
