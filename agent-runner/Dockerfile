FROM node:22-bookworm

# node-pty is a native addon — build tools here so it compiles for THIS
# image's environment. Deliberately not reusing host-compiled
# node_modules the way the main app container reuses host vendor/ —
# node-pty's compiled binary isn't portable across host/container libc
# in general, whereas plain PHP/JS source is.
#
# php-cli/php-curl: `claude` itself runs INSIDE this container (that's
# the whole point of agent-runner), so every hook subprocess it spawns
# (scripts/cockpit-hook.php) also runs in here, not on the host. Missed
# this originally — "php: not found" in PostToolUse/etc hook errors is
# this exact gap.
# sox + libsox-fmt-pulse: voz nativa do `claude` grava via `rec`, pelo
# PulseAudio do host (PULSE_SERVER, ver docker-compose.yaml).
RUN apt-get update && apt-get install -y --no-install-recommends \
    python3 \
    make \
    g++ \
    git \
    php-cli \
    php-curl \
    php-mbstring \
    sox \
    libsox-fmt-pulse \
    && rm -rf /var/lib/apt/lists/*

# GitHub CLI: o `claude` cria repo, abre PR etc. com `gh`. Autentica
# pelas contas de Integrações → GitHub: um hosts.yml por sessão
# (githubAccounts.mjs, GH_CONFIG_DIR), ou GH_TOKEN sem a lista.
RUN mkdir -p -m 755 /etc/apt/keyrings \
    && curl -fsSL https://cli.github.com/packages/githubcli-archive-keyring.gpg -o /etc/apt/keyrings/githubcli-archive-keyring.gpg \
    && chmod go+r /etc/apt/keyrings/githubcli-archive-keyring.gpg \
    && echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/githubcli-archive-keyring.gpg] https://cli.github.com/packages stable main" > /etc/apt/sources.list.d/github-cli.list \
    && apt-get update && apt-get install -y --no-install-recommends gh \
    && rm -rf /var/lib/apt/lists/*

RUN npm install -g @anthropic-ai/claude-code
RUN npm install -g opencode-ai@1.19.6
RUN npm install -g @openai/codex@0.177.1

# For the raw-shell feature (Terminal.jsx's "Terminal" tab): runs
# `docker compose exec app bash` INTO the target project's own
# container, not a bare shell in here — agent-runner is generic
# node:22-bookworm, has none of any project's own toolchain (no
# php/composer, same gap the php-cli fix above closed for hooks). Just
# the CLI, no dockerd — talks to the HOST's daemon via the bind-mounted
# socket (see docker-compose.yaml, group_add: the socket's host GID).
COPY --from=docker:27-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker:27-cli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/lib/docker/cli-plugins/docker-compose

# O container roda com o uid/gid do host (user: no compose). O ssh acha
# ~/.ssh pelo /etc/passwd, então o usuário `node` precisa ter esse uid.
ARG HOST_UID=1000
ARG HOST_GID=1000
RUN groupmod -o -g ${HOST_GID} node && usermod -o -u ${HOST_UID} -g ${HOST_GID} node

WORKDIR /app
COPY package*.json ./
RUN npm install
COPY . .

CMD ["node", "src/server.mjs"]
