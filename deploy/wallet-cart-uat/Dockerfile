FROM africa-south1-docker.pkg.dev/forus-staging-503017/forus/shop-signin-pilot-shop@sha256:90c3014da651bdeb2f351097165585cfb744176ddaf69f45587fc93316b20713
ARG SOURCE_COMMIT
LABEL org.opencontainers.image.revision="${SOURCE_COMMIT}"
COPY forus-woocommerce/ /usr/src/wordpress/wp-content/plugins/forus-woocommerce/
COPY wallet-pause.php /usr/src/wordpress/wp-content/mu-plugins/wallet-pause.php
COPY first-install.php /usr/src/wordpress/wp-content/mu-plugins/first-install.php
COPY install-wallet.php /opt/install-wallet.php
RUN printf '\nrequire "/opt/install-wallet.php";\n' >> /opt/seed.php
