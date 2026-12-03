# check=skip=InvalidDefaultArgInFrom

ARG MYSQL_IMAGE
FROM ${MYSQL_IMAGE}

# The server and mysql client do not need MySQL Shell's embedded Python runtime.
# Use the distribution's native privilege switcher instead of a separate Go binary.
RUN microdnf -y update \
    && microdnf -y install util-linux \
    && microdnf -y remove mysql-shell \
    && microdnf clean all \
    && command -v setpriv \
    && grep -q 'exec gosu mysql ' /usr/local/bin/docker-entrypoint.sh \
    && sed -i 's/exec gosu mysql /exec setpriv --reuid=mysql --regid=mysql --init-groups /' /usr/local/bin/docker-entrypoint.sh \
    && rm -f /usr/local/bin/gosu
