FROM wordpress:php8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends mariadb-server ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && curl --fail --silent --show-error --location https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /usr/local/bin/wp \
    && chmod 755 /usr/local/bin/wp \
    && sed -i 's/Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/\*:80>/*:8080>/' /etc/apache2/sites-available/000-default.conf \
    && a2enmod rewrite
COPY forus-identity /usr/src/wordpress/wp-content/plugins/forus-identity
COPY shop-start.sh /usr/local/bin/pilot-shop-start
COPY seed.php /opt/seed.php
COPY shop-safety.php /opt/shop-safety.php
RUN wp --allow-root --path=/usr/src/wordpress core version && \
    mkdir -p /usr/src/wordpress/wp-content/mu-plugins && cp /opt/shop-safety.php /usr/src/wordpress/wp-content/mu-plugins/shop-safety.php && \
    curl -fsSL --retry 3 https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip -o /tmp/wc.zip && \
    curl -fsSL --retry 3 https://downloads.wordpress.org/plugin/daggerhart-openid-connect-generic.3.11.7.zip -o /tmp/oidc.zip && \
    php -r 'foreach (["wc","oidc"] as $name) { $z=new ZipArchive(); if($z->open("/tmp/$name.zip")!==true || !$z->extractTo("/usr/src/wordpress/wp-content/plugins")) exit(1); }' && \
    rm /tmp/wc.zip /tmp/oidc.zip
ENTRYPOINT ["/bin/bash","/usr/local/bin/pilot-shop-start"]
