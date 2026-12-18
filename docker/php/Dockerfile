FROM php:8.3-fpm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libzip-dev \
        libpng-dev \
        libonig-dev \
        libxml2-dev \
        libicu-dev \
    && docker-php-ext-configure intl \
    && docker-php-ext-install \
        pdo_mysql \
        mysqli \
        zip \
        gd \
        intl \
        bcmath \
        opcache \
        # php-amqplib, and so the RabbitMQ queue driver, requires it
        sockets \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php/php.ini /usr/local/etc/php/conf.d/app.ini

# The code is bind-mounted from the host, so the user inside has to own files
# the way the person running it does, or composer cannot write vendor/ and
# Laravel cannot write storage/. 1000 is the usual first user on Linux;
# setup.sh passes the real ids for anyone else.
ARG HOST_UID=1000
ARG HOST_GID=1000

RUN groupadd -o -g ${HOST_GID} www && useradd -o -u ${HOST_UID} -g www -m www

USER www
