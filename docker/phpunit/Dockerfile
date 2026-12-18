# Test runner: the WP-CLI image (PHP 8.3 + mysqli + curl + wp) plus Composer.
FROM composer:2 AS composer
FROM wordpress:cli-3.0.1-php8.3
USER root
COPY --from=composer /usr/bin/composer /usr/bin/composer
