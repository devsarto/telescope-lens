FROM php:8.4-fpm-alpine
RUN apk add --no-cache nginx util-linux-misc
COPY nginx.conf /etc/nginx/nginx.conf
COPY fpm.conf /usr/local/etc/php-fpm.d/zz-trial.conf
COPY prepend.php /prepend.php
RUN printf 'opcache.enable=1\nopcache.memory_consumption=256\nopcache.max_accelerated_files=30000\nopcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/zz-trial.ini \
    && rm /usr/local/etc/php-fpm.d/www.conf /usr/local/etc/php-fpm.d/docker.conf /usr/local/etc/php-fpm.d/zz-docker.conf
