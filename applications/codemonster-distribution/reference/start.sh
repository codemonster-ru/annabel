#!/bin/sh
set -eu
getent group distribution-ipc >/dev/null || groupadd -g 2200 distribution-ipc
getent group distribution-signing >/dev/null || groupadd -g 2201 distribution-signing
for pair in gateway:2101 issuer:2102 publisher:2103 commercial:2104 authorized:2105 witness:2106 recovery:2107; do
    role=${pair%:*}
    uid=${pair#*:}
    getent passwd "distribution-$role" >/dev/null || useradd -M -u "$uid" -g 2200 -s /usr/sbin/nologin "distribution-$role"
    test -r "/g5/config/$role.json"
done
for role in issuer commercial authorized; do usermod -a -G 2201 "distribution-$role"; done
# Ingress mounts /g5/audit only. Commercial decisions stay in its private sibling.
test ! -L /g5/operation-audit
install -d -m 0700 -o 2104 -g 2200 /g5/operation-audit
install -d -m 0755 /run/distribution
install -d -m 2750 -o 2106 -g 2200 /run/distribution/witness
install -d -m 2750 -o 2105 -g 2200 /run/distribution/authorizer
# Socket files are on this container's private runtime filesystem.
rm -f /run/distribution/witness/main.sock /run/distribution/authorizer/main.sock
install -d -m 0700 -o 2106 -g 2200 /g5-witness/snapshots /g5-witness/anchor
runuser -u distribution-witness -- env ANNABEL_DISTRIBUTION_CONFIG=/g5/config/witness.json php /srv/distribution/bin/witness serve &
runuser -u distribution-authorized -- env ANNABEL_DISTRIBUTION_CONFIG=/g5/config/authorized.json php /srv/distribution/bin/issuer serve-gateway &
exec php-fpm -y /profile/php-fpm.conf
