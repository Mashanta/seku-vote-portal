

FROM php:8.2-cli

# Install required system libraries and tools
RUN apt-get update && apt-get install -y --no-install-recommends \
    libsqlite3-dev \
    libzip-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libwebp-dev \
    pkg-config \
    unzip \
    git \
    && rm -rf /var/lib/apt/lists/*

# Configure and install PHP extensions
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) \
       pdo_sqlite \
       pdo_mysql \
       mysqli \
       zip \
       gd

# Set application working directory
WORKDIR /app

# Install Composer 2
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Copy Composer dependency files
COPY composer.json composer.lock ./

# Install production dependencies
RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --optimize-autoloader

# Copy application files, including the SQLite database
COPY . .

# Create the directory used by the Railway persistent volume
RUN mkdir -p /app/data

# Railway application port
EXPOSE 8080

# Copy the original SQLite database into the persistent volume
# only when the volume does not already contain a database.
CMD ["sh", "-c", "mkdir -p /app/data && if [ ! -f /app/data/seku_voting.sqlite ] && [ -f /app/seku_voting.sqlite ]; then cp /app/seku_voting.sqlite /app/data/seku_voting.sqlite; fi && exec php -d upload_max_filesize=25M -d post_max_size=27M -S 0.0.0.0:${PORT:-8080} -t ."]

