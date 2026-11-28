FROM php:8.3-fpm-alpine

RUN apk add --no-cache sqlite-libs tzdata \
    && apk add --no-cache --virtual .build-deps sqlite-dev \
    && docker-php-ext-install pdo_sqlite opcache \
    && apk del .build-deps

RUN addgroup -g 1000 -S app \
    && adduser -u 1000 -S -G app -h /home/app app

WORKDIR /var/www

COPY app /var/www/app
COPY database /var/www/database
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p /data/sessions /home/app \
    && chown -R app:app /var/www /data /home/app

USER app

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
