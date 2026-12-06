FROM quay.io/keycloak/keycloak:26.7.0
COPY identity-start.sh /opt/keycloak/bin/pilot-start
COPY realm-template.json /opt/keycloak/pilot-realm.json
ENTRYPOINT ["/bin/bash","/opt/keycloak/bin/pilot-start"]
