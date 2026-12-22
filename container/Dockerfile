# Multi-stage Dockerfile for PHP with Apache and MongoDB support
# Stage 1: Builder - Install dependencies and extensions
FROM php:8.5-apache AS builder

# Install system dependencies
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    unzip \
    git \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libssl-dev \
    libcurl4-openssl-dev \
    pkg-config \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
    pdo \
    pdo_mysql \
    mysqli \
    zip \
    gd \
    exif

# Install a pinned MongoDB PHP extension compatible with mongodb/mongodb 2.x
RUN pecl install mongodb-2.5.10 \
    && docker-php-ext-enable mongodb

# Install Composer
COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy composer files
COPY composer.json composer.lock ./

# Install PHP dependencies
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN composer install --no-dev --no-scripts --optimize-autoloader --no-interaction --no-progress --prefer-dist

# Stage 2: Production - Final lightweight image
FROM php:8.5-apache AS production

# OCI image metadata. The source label is what links the published package
# to this repository on GitHub Packages (ghcr.io).
LABEL org.opencontainers.image.source="https://github.com/RashiMrBRD/Inventory-System" \
      org.opencontainers.image.description="Inventory System - PHP/MongoDB inventory management"

# Install runtime dependencies only
RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip5 \
    libpng16-16 \
    libjpeg62-turbo \
    libfreetype6 \
    libssl3t64 \
    libcurl4t64 \
    curl \
    && rm -rf /var/lib/apt/lists/*

# Copy PHP extensions from builder
COPY --from=builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

# Enable Apache modules. Deployment-specific ServerName and trusted proxy
# configuration is generated safely by the entrypoint from environment variables.
RUN a2enmod rewrite headers expires deflate remoteip

# Copy custom Apache configuration
COPY container/docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf

# Copy PHP configuration
COPY container/docker/php/php.ini /usr/local/etc/php/php.ini

# Copy entrypoint script
COPY container/docker/scripts/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# Set working directory
WORKDIR /var/www/html

# Copy application files
COPY --chown=www-data:www-data . /var/www/html/

# Copy vendor from builder stage
COPY --from=builder --chown=www-data:www-data /var/www/html/vendor /var/www/html/vendor

# Create necessary directories and set permissions
RUN mkdir -p /var/www/html/var/cache /var/www/html/var/logs /var/www/html/var/sessions \
    && chown -R www-data:www-data /var/www/html/var \
    && chmod -R 775 /var/www/html/var/logs \
    && chmod -R 775 /var/www/html/var/sessions \
    && chmod -R 755 /var/www/html/var/cache

# Expose port 80
EXPOSE 80

# Health check
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

# Set entrypoint to run permission fixes
ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]

# Start Apache in foreground
CMD ["apache2-foreground"]
