#!/bin/sh
# Sobe o emulador (AVD em /data — volume do projeto, com snapshot pra
# boot rápido) e o ws-scrcpy na porta 8000. Tela pelo EMULATOR_WIDTH/
# HEIGHT/DENSITY do override.
set -e

# API e system image: vêm do override; a imagem fica no volume do SDK
# compartilhado (montado em $SHARED_SDK), baixada pelo Cockpit antes.
API="${EMULATOR_API:?EMULATOR_API não definido}"
TAG="${EMULATOR_SYSTEM_IMAGE:-google_apis}"
SYSDIR="system-images/android-$API/$TAG/x86_64"
if [ ! -f "$SHARED_SDK/$SYSDIR/system.img" ]; then
    echo "cockpit-emulator: system image android-$API ($TAG) não está no volume do SDK." >&2
    exit 1
fi
ln -sfn "$SHARED_SDK/system-images" "$ANDROID_HOME/system-images"

# Um AVD por API (dados do Android de uma versão não servem pra outra);
# trocar de API apaga o AVD da anterior.
AVD="cockpit-$API"
CPUS="${EMULATOR_CPUS:-4}"
RAM="${EMULATOR_RAM_MB:-3072}"
# Tela: vem do override do projeto (definida no preview do Cockpit).
WIDTH="${EMULATOR_WIDTH:-1080}"
HEIGHT="${EMULATOR_HEIGHT:-2400}"
DENSITY="${EMULATOR_DENSITY:-420}"
AVD_DIR="$ANDROID_AVD_HOME/$AVD.avd"

mkdir -p "$ANDROID_AVD_HOME"
for old in "$ANDROID_AVD_HOME"/*.avd "$ANDROID_AVD_HOME"/*.ini; do
    case "$old" in "$AVD_DIR"|"$ANDROID_AVD_HOME/$AVD.ini") ;; *) rm -rf "$old" ;; esac
done
mkdir -p "$AVD_DIR"
cat > "$ANDROID_AVD_HOME/$AVD.ini" <<INI
avd.ini.encoding=UTF-8
path=$AVD_DIR
target=android-$API
INI

# Reescrito a cada start: trocar de aparelho no Cockpit só recria o
# container. Mudou o hardware → snapshot antigo não serve (cold boot).
DEVICE="${WIDTH}x${HEIGHT}@${DENSITY} ${CPUS}cpu ${RAM}mb"
if [ "$(cat "$AVD_DIR/cockpit-device" 2>/dev/null)" != "$DEVICE" ]; then
    rm -rf "$AVD_DIR/snapshots"
    echo "$DEVICE" > "$AVD_DIR/cockpit-device"
fi
cat > "$AVD_DIR/config.ini" <<INI
AvdId=$AVD
avd.ini.displayname=Cockpit
abi.type=x86_64
hw.cpu.arch=x86_64
hw.cpu.ncore=$CPUS
hw.ramSize=$RAM
hw.lcd.width=$WIDTH
hw.lcd.height=$HEIGHT
hw.lcd.density=$DENSITY
hw.keyboard=yes
hw.gpu.enabled=yes
hw.gpu.mode=swiftshader_indirect
disk.dataPartition.size=6G
image.sysdir.1=$SYSDIR/
tag.id=$TAG
fastboot.forceColdBoot=no
INI

if [ ! -r /dev/kvm ] || [ ! -w /dev/kvm ]; then
    echo "cockpit-emulator: /dev/kvm indisponível — habilite a virtualização aninhada no WSL (nestedVirtualization=true)." >&2
    exit 1
fi

# Travas de uma execução anterior que não fechou direito (container
# recriado/morto): sem limpar, o emulador acha que já tem outro rodando
# com este AVD e aborta. O volume é só deste container, então é seguro.
find "$ANDROID_AVD_HOME" -name '*.lock' -prune -exec rm -rf {} + 2>/dev/null || true

adb start-server

# Snapshot quebrado (parada abrupta) → cold boot em vez de travar.
emulator -avd "$AVD" -no-window -no-audio -no-boot-anim -gpu swiftshader_indirect \
    -cores "$CPUS" -memory "$RAM" -no-metrics -accel on &
EMULATOR_PID=$!

stop() {
    # Salva o snapshot no stop gracioso (docker stop manda SIGTERM).
    adb emu avd snapshot save default_boot >/dev/null 2>&1 || true
    adb emu kill >/dev/null 2>&1 || true
    wait "$EMULATOR_PID" 2>/dev/null || true
    exit 0
}
trap stop TERM INT

(
    adb wait-for-device
    until [ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = "1" ]; do sleep 2; done
    # Animações normais (1, como num aparelho): o app é preview, as
    # animações dele fazem parte do que se vê. Explícito porque o snapshot
    # pode trazer 0 de uma versão anterior deste script.
    for k in window_animation_scale transition_animation_scale animator_duration_scale; do
        adb shell settings put global "$k" 1 || true
    done
    echo "cockpit-emulator: pronto"
) &

cd /opt/ws-scrcpy && node index.js &

wait "$EMULATOR_PID"
