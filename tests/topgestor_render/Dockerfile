FROM php:8.2-cli-alpine

RUN apk add --no-cache curl-dev postgresql-dev \
    && docker-php-ext-install curl pdo pdo_pgsql

WORKDIR /workspace
COPY . /workspace

RUN chmod 0555 /workspace/tests/topgestor_render/run.sh

EXPOSE 10000
CMD ["/workspace/tests/topgestor_render/run.sh"]
