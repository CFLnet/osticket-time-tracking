# osTicket test copy. Never used for the live system.
FROM php:8.2-apache

ARG OSTICKET_VERSION=1.18.3

RUN apt-get update \
 && apt-get install -y --no-install-recommends curl unzip libpng-dev libjpeg-dev \
      libfreetype6-dev libicu-dev libzip-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install gd intl mysqli zip opcache \
 && rm -rf /var/lib/apt/lists/*

# osTicket relies on .htaccess files (e.g. scp/apps/ rewrites to the app dispatcher,
# which plugin admin pages use), as on a standard Apache install.
RUN a2enmod rewrite \
 && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

RUN curl -fsSL -o /tmp/ost.zip \
      "https://github.com/osTicket/osTicket/releases/download/v${OSTICKET_VERSION}/osTicket-v${OSTICKET_VERSION}.zip" \
 && unzip -q /tmp/ost.zip -d /tmp/ost \
 && cp -a /tmp/ost/upload/. /var/www/html/ \
 && cp /var/www/html/include/ost-sampleconfig.php /var/www/html/include/ost-config.php \
 && chown -R www-data:www-data /var/www/html \
 && chmod 0666 /var/www/html/include/ost-config.php \
 && rm -rf /tmp/ost /tmp/ost.zip
