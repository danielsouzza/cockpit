# Emulador Android headless + ws-scrcpy (tela no navegador), pro preview
# de projetos Android nativo. Uma imagem pra todos os projetos e APIs: o
# projeto monta a pasta dele (somente leitura) pra instalar o APK e o
# volume do SDK compartilhado, onde fica a system image da API escolhida
# (AndroidImages::ensureSystemImage baixa sob demanda).
# Versões vêm de build args (config/cockpit.php android.*).

ARG NODE_VERSION=16

# --- SDK: emulador e platform-tools -------------------------------------
FROM eclipse-temurin:17-jdk-jammy AS android-tools
ARG CMDLINE_TOOLS=11076708
ENV ANDROID_HOME=/opt/android-sdk
RUN apt-get update && apt-get install -y --no-install-recommends unzip curl && rm -rf /var/lib/apt/lists/* \
 && curl -fsSL -o /tmp/tools.zip https://dl.google.com/android/repository/commandlinetools-linux-${CMDLINE_TOOLS}_latest.zip \
 && mkdir -p $ANDROID_HOME/cmdline-tools && unzip -q /tmp/tools.zip -d $ANDROID_HOME/cmdline-tools \
 && mv $ANDROID_HOME/cmdline-tools/cmdline-tools $ANDROID_HOME/cmdline-tools/latest && rm /tmp/tools.zip
# Licenças aceitas no build local da imagem (ver docs/plano-android-nativo.md, R7).
RUN yes | $ANDROID_HOME/cmdline-tools/latest/bin/sdkmanager --licenses > /dev/null

FROM android-tools AS sdk
RUN $ANDROID_HOME/cmdline-tools/latest/bin/sdkmanager --install \
      "platform-tools" "emulator" > /dev/null \
 && rm -rf $ANDROID_HOME/cmdline-tools

FROM node:${NODE_VERSION}-bullseye AS scrcpy-source
ARG SCRCPY_SERVER_COMMIT=a965ae33362d061ac83b697ba6b7df25d1dc00fc
COPY scrcpy-clipboard.patch /tmp/
RUN git init /src \
 && git -C /src fetch --depth 1 https://github.com/NetrisTV/scrcpy.git "${SCRCPY_SERVER_COMMIT}" \
 && git -C /src checkout --detach FETCH_HEAD \
 && git -C /src apply /tmp/scrcpy-clipboard.patch

FROM android-tools AS scrcpy-server
RUN $ANDROID_HOME/cmdline-tools/latest/bin/sdkmanager --install \
      "platforms;android-34" "build-tools;34.0.0" > /dev/null
COPY --from=scrcpy-source /src/server/src/main /src
COPY build-scrcpy-server.sh /tmp/
RUN sh /tmp/build-scrcpy-server.sh

# --- ws-scrcpy ---------------------------------------------------------
FROM node:${NODE_VERSION}-bullseye AS screen
ARG WS_SCRCPY_REF=v0.8.1
# ws-scrcpy.patch: teclado, colagem e stream até 1600 px
# (o padrão, 720, fica borrado na tela cheia). cockpit.css: sem a
# barra deles e tela preenchendo a página. Patch que não aplica quebra o
# build de propósito.
COPY ws-scrcpy.patch cockpit.css /tmp/
RUN git clone --depth 1 --branch ${WS_SCRCPY_REF} https://github.com/NetrisTV/ws-scrcpy.git /src \
 && cd /src && git apply /tmp/ws-scrcpy.patch \
 && npm ci && npm run dist \
 && cat /tmp/cockpit.css >> dist/public/main.css \
 && cd dist && npm install --omit=dev
COPY --from=scrcpy-server /tmp/scrcpy-server.jar /src/dist/vendor/Genymobile/scrcpy/scrcpy-server.jar

# --- runtime ------------------------------------------------------------
# Node vem do estágio `screen` (mesma versão dos módulos nativos do ws-scrcpy).
FROM debian:bookworm-slim
ENV ANDROID_HOME=/opt/android-sdk \
    ANDROID_AVD_HOME=/data/avd \
    ANDROID_EMULATOR_HOME=/data \
    SHARED_SDK=/opt/shared-sdk
ENV PATH=$ANDROID_HOME/platform-tools:$ANDROID_HOME/emulator:$PATH
RUN apt-get update && apt-get install -y --no-install-recommends \
      libpulse0 libgl1 libnss3 libxcomposite1 libxcursor1 libxdamage1 libxi6 libxtst6 \
      libxrandr2 libasound2 libdbus-1-3 libstdc++6 libxkbfile1 libbsd0 libfontconfig1 libx11-xcb1 \
      ca-certificates procps \
 && rm -rf /var/lib/apt/lists/*
COPY --from=sdk /opt/android-sdk /opt/android-sdk
COPY --from=screen /src/dist /opt/ws-scrcpy
COPY --from=screen /usr/local/bin/node /usr/local/bin/node
COPY entrypoint.sh /usr/local/bin/cockpit-emulator
RUN chmod +x /usr/local/bin/cockpit-emulator && mkdir -p /data && chmod 777 /data
EXPOSE 8000
HEALTHCHECK --interval=10s --timeout=5s --start-period=180s \
  CMD [ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = "1" ]
ENTRYPOINT ["cockpit-emulator"]
