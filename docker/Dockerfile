# Stage 1: Build stage
FROM php:8.4-fpm AS builder

ENV DEBIAN_FRONTEND=noninteractive
ENV APP_NAME=Investbrain
ENV VITE_APP_NAME=Investbrain

# Set the working directory
WORKDIR /var/app

# Install required packages
RUN apt-get update && apt-get upgrade -y \
    && apt-get install -y \
        libfreetype-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        zlib1g-dev \
        libzip-dev \
        libicu-dev \
        libpq-dev \
        binutils libc6-dev \
        unzip curl git \
        nodejs npm \
    && apt-get -y autoremove \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

# Install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd zip intl

# Copy application files
COPY . .

# Install Composer and Node.js Install PHP dependencies and build front end assets
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer \
    && composer install --no-scripts --optimize-autoloader \
    && npm install && npm run build \
    && rm -rf node_modules

# Stage 2: Fetch libcurl-impersonate (musl build, to match the Alpine production stage)
FROM alpine:3 AS curl-impersonate

ARG TARGETARCH
ARG CURL_IMPERSONATE_VERSION=2.3.3
ARG CURL_IMPERSONATE_SHA256_AMD64=e18a6f634c5588ab75e4bfe9a971beae08b494283c62800d6b077a1f7c500b08
ARG CURL_IMPERSONATE_SHA256_ARM64=9ffc8d94f9eef1c483002b9b4d9a83dea0868a3525cb32d59694858ddab33337

WORKDIR /tmp/curl-impersonate

# Download, verify, and rename the shared library's SONAME to libcurl.so.4 so PHP's curl extension loads it in place of the system libcurl
RUN set -eux; \
    case "$TARGETARCH" in \
        amd64) arch=x86_64; sha256="$CURL_IMPERSONATE_SHA256_AMD64" ;; \
        arm64) arch=aarch64; sha256="$CURL_IMPERSONATE_SHA256_ARM64" ;; \
        *) echo "Unsupported architecture for curl-impersonate: $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    apk add --no-cache patchelf; \
    wget -q -O libcurl-impersonate.tar.gz "https://github.com/lexiforest/curl-impersonate/releases/download/v${CURL_IMPERSONATE_VERSION}/libcurl-impersonate-v${CURL_IMPERSONATE_VERSION}.${arch}-linux-musl.tar.gz"; \
    echo "$sha256  libcurl-impersonate.tar.gz" | sha256sum -c -; \
    tar -xzf libcurl-impersonate.tar.gz; \
    mkdir -p /out; \
    cp -L libcurl-impersonate.so /out/libcurl.so.4; \
    cp LICENSE* /out/; \
    patchelf --set-soname libcurl.so.4 /out/libcurl.so.4

# Stage 3: Production stage
FROM php:8.4-fpm-alpine

# Set the working directory
WORKDIR /var/app

ARG VERSION=dev
ENV VERSION=$VERSION

# Copy necessary files from the builder stage
COPY --from=builder /var/app /var/app
COPY --from=builder /usr/local/etc/php/conf.d /usr/local/etc/php/conf.d
COPY --from=builder /usr/local/bin/composer /usr/local/bin/composer

# Bundle libcurl-impersonate and impersonate this browser by default (see entrypoint.sh). Set CURL_IMPERSONATE=false
# to turn it off. When bumping CURL_IMPERSONATE_VERSION, check this browser is still supported.
COPY --from=curl-impersonate /out /usr/local/lib/curl-impersonate
ENV CURL_IMPERSONATE=chrome152

# Install required Alpine packages
RUN apk add --no-cache \
        nginx \
        supervisor \
        libpng-dev \
        libzip-dev \
        icu-dev \
        postgresql-dev \
        freetype-dev \
        libjpeg-turbo-dev \
        bash \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        gd pgsql zip pdo_mysql pdo_pgsql mysqli intl 

# Remove default nginx config
RUN rm -rf /var/www/html \
    && ln -s /var/app /var/www/app

# Create required directories
RUN mkdir -p /var/log/supervisor /var/run/supervisor /var/run/nginx

# Copy over configs
COPY ./docker/nginx.conf /etc/nginx/http.d/default.conf
COPY ./docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Set permissions and link storage
RUN php artisan storage:link \
    && chown -R www-data:www-data . \
    && chmod +x ./docker/entrypoint.sh

# Serve on port 80
EXPOSE 80

# Set up healthcheck
HEALTHCHECK --interval=30s --timeout=10s --retries=3 CMD curl -f http://localhost/up || exit 1

# Run everything else
ENTRYPOINT ["/bin/sh", "./docker/entrypoint.sh"]
