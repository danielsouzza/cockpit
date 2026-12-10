#!/bin/sh
# Build the WebSocket fork with the same wire protocol as ws-scrcpy.
set -eu

tools="$ANDROID_HOME/build-tools/34.0.0"
platform="$ANDROID_HOME/platforms/android-34"
mkdir -p /tmp/scrcpy-build
cd /tmp/scrcpy-build

for dependency in org/java-websocket/Java-WebSocket/1.4.0/Java-WebSocket-1.4.0 \
                  org/slf4j/slf4j-api/1.7.25/slf4j-api-1.7.25; do
    curl -fsSL "https://repo.maven.apache.org/maven2/$dependency.jar" -o "${dependency##*/}.jar"
done

src=/src
find "$src/aidl" -name '*.aidl' -exec "$tools/aidl" -I"$src/aidl" -p"$platform/framework.aidl" -ogenerated {} \;
cat > BuildConfig.java <<'JAVA'
package com.genymobile.scrcpy;

final class BuildConfig {
    static final boolean DEBUG = false;
    static final String VERSION_NAME = "1.19-ws9";
}
JAVA
find "$src/java" generated -name '*.java' > sources
javac --release 8 -cp "$platform/android.jar:Java-WebSocket-1.4.0.jar:slf4j-api-1.7.25.jar" -d classes @sources BuildConfig.java
jar cf server-classes.jar -C classes .
"$tools/d8" --lib "$platform/android.jar" --min-api 21 --output /tmp/scrcpy-server.jar \
    server-classes.jar Java-WebSocket-1.4.0.jar slf4j-api-1.7.25.jar
