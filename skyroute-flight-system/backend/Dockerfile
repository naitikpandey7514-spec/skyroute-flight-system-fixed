# Demo API image. Build from the project root: docker build -f backend/Dockerfile -t skyroute-api .
FROM php:8.2-cli
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY backend/ /app/
COPY database/ /database/
EXPOSE 100000
# Development-grade server. In production put the API behind Apache or nginx with PHP-FPM and HTTPS.
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} -t public public/index.php"]
