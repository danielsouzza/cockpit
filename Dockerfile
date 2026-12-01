FROM php:8.3-apache

RUN apt-get update && apt-get install -y  \
    libfreetype6-dev \
    libjpeg-dev \
    libpng-dev \
    libwebp-dev \
    unzip \
    supervisor \
    git \
    --no-install-recommends \
    && docker-php-ext-enable opcache \
    && docker-php-ext-configure gd --enable-gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql -j$(nproc) gd \
    && apt-get autoclean -y \
    && rm -rf /var/lib/apt/lists/*

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

RUN install-php-extensions intl zip bcmath redis pcntl

COPY --from=composer:latest /usr/bin/composer /usr/local/bin/composer

# WorktreeInstanceService shells out to `docker compose up/down` on the
# HOST's daemon (via the bind-mounted socket, see
# docker-compose.override.yml) — just the CLI, no dockerd in here. Two
# separate files: `docker` is the base client, `compose` is a CLI plugin
# shipped alongside it, not bundled into the binary itself — missing it
# gets "unknown shorthand flag: 'd'" because bare `docker` doesn't know
# the `compose` subcommand exists at all.
COPY --from=docker:27-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker:27-cli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/lib/docker/cli-plugins/docker-compose

COPY docker/vhost.conf /etc/apache2/sites-available/000-default.conf
# Update apache conf to point to application public directory
ENV APACHE_DOCUMENT_ROOT=/var/www/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

RUN echo "file_uploads = On\n" \
         "memory_limit = 1024M\n" \
         "upload_max_filesize = 512M\n" \
         "post_max_size = 512M\n" \
         "max_execution_time = 1200\n" \
         > /usr/local/etc/php/conf.d/uploads.ini

RUN a2enmod rewrite headers

# Align www-data with the host user so bind-mounted storage/ (owned by the
# host uid via the ./:/var/www volume) stays writable by Apache.
# bin/cockpit install grava COCKPIT_UID/COCKPIT_GID (id -u / id -g).
ARG HOST_UID=1000
ARG HOST_GID=1000
RUN usermod -o -u ${HOST_UID} www-data && groupmod -o -g ${HOST_GID} www-data

# www-data needs to read/write /var/run/docker.sock (bind-mounted, see
# docker-compose.override.yml) to run `docker compose` against the
# HOST's daemon. DOCKER_GID = gid do socket visto pelos containers
# (bin/cockpit install grava no .env, compose passa como build arg).
# Pode ser um gid que já existe na imagem — no macOS (Docker Desktop,
# OrbStack) o socket aparece como root:root, gid 0 — então reaproveita
# o grupo existente em vez de criar outro com o mesmo gid.
ARG DOCKER_GID=989
RUN group="$(getent group ${DOCKER_GID} | cut -d: -f1)" \
    && if [ -z "$group" ]; then group=dockerhost && groupadd -g ${DOCKER_GID} "$group"; fi \
    && usermod -aG "$group" www-data

# WorktreeInstanceService runs `git` as www-data against repos owned by
# uid 1000 on the HOST (bind-mounted, see docker-compose.override.yml).
# Numerically that's the same uid this container's www-data has too, but
# git's "dubious ownership" check still trips on it (confirmed testing
# this feature for real). System-wide config (not --global under
# www-data's $HOME — /var/www is a bind-mount, empty/unwritable at build
# time and replaced at runtime anyway) — `*` because it needs to work
# across whatever project gets a worktree added, not one hardcoded path.
RUN git config --system --add safe.directory '*'

COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
