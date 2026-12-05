FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends tesseract-ocr tesseract-ocr-hun && rm -rf /var/lib/apt/lists/*
RUN a2enmod rewrite headers remoteip \
 && { echo 'date.timezone = Europe/Budapest'; echo 'expose_php = Off'; } > /usr/local/etc/php/conf.d/arfigyelo.ini \
 && sed -ri 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && echo 'RemoteIPHeader X-Forwarded-For' > /etc/apache2/conf-enabled/remoteip.conf \
 && echo 'SetEnvIf X-Forwarded-Proto https HTTPS=on' > /etc/apache2/conf-enabled/proxy-https.conf
ENV ARF_DATA=/var/arfigyelo
