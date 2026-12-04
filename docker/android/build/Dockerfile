# Build de projetos Android nativo (Gradle). Fica parado (`sleep`): o
# Cockpit e o Claude rodam `./gradlew …` por `docker compose exec build`.
# SDK e cache do Gradle vão em volumes externos compartilhados entre
# projetos (cockpit-android-sdk, cockpit-gradle): o 1º projeto popula, os
# outros reaproveitam; componentes que o projeto pedir (outra platform,
# build-tools) o Gradle baixa sozinho nesse SDK gravável.

ARG JDK_VERSION=17
FROM eclipse-temurin:${JDK_VERSION}-jdk-jammy
ARG CMDLINE_TOOLS=11076708
ARG API_LEVEL=34
ARG BUILD_TOOLS=34.0.0
ENV ANDROID_HOME=/opt/android-sdk \
    ANDROID_SDK_ROOT=/opt/android-sdk \
    GRADLE_USER_HOME=/cache/gradle \
    HOME=/tmp
ENV PATH=$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$PATH
RUN apt-get update && apt-get install -y --no-install-recommends unzip curl git && rm -rf /var/lib/apt/lists/* \
 && curl -fsSL -o /tmp/tools.zip https://dl.google.com/android/repository/commandlinetools-linux-${CMDLINE_TOOLS}_latest.zip \
 && mkdir -p $ANDROID_HOME/cmdline-tools && unzip -q /tmp/tools.zip -d $ANDROID_HOME/cmdline-tools \
 && mv $ANDROID_HOME/cmdline-tools/cmdline-tools $ANDROID_HOME/cmdline-tools/latest && rm /tmp/tools.zip
# Licenças aceitas no build local da imagem (ver docs/plano-android-nativo.md, R7).
RUN yes | sdkmanager --licenses > /dev/null \
 && sdkmanager --install "platform-tools" "platforms;android-${API_LEVEL}" "build-tools;${BUILD_TOOLS}" > /dev/null \
 && mkdir -p /cache/gradle \
 && chmod -R a+rwX $ANDROID_HOME /cache
WORKDIR /app
CMD ["sleep", "infinity"]
