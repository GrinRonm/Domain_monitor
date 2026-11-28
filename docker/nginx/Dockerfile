FROM nginxinc/nginx-unprivileged:1.27-alpine

COPY app/public /var/www/app/public
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf

USER 101

EXPOSE 8080
