FROM trafex/php-nginx:latest

USER root
RUN apk add --no-cache php85-pdo php85-pdo_sqlite rrdtool \
 && chmod 777 /run /run/nginx /tmp /var/lib/nginx /var/lib/nginx/tmp /var/log/nginx
# No USER directive — container UID set at runtime via docker run --user
