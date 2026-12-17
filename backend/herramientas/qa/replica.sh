#!/usr/bin/env bash
# Prueba de la réplica de respaldos (deploy/backup/replicar.sh) contra servidores SFTP, SMB y S3 de verdad, en
# contenedores y volúmenes propios que se borran al terminar. No toca producción ni necesita la base.
#
#   bash herramientas/qa/replica.sh
#
# Comprueba, con cada tipo: que un destino correcto se acepta y recibe los respaldos cifrados, que se pueden descifrar;
# que una clave mala, un servidor caído o una ruta que no existe se rechazan con su código y sin perder el destino
# anterior; y que un servidor SFTP que cambia de llave deja de recibir copias.
set -uo pipefail
export MSYS_NO_PATHCONV=1
RAIZ="$(cd "$(dirname "$0")/../.." && (pwd -W 2>/dev/null || pwd))"
P=inv-qa-replica
IMG="${IMAGEN_RCLONE:-inventario-rclone:latest}"
CLAVE_CRYPT=clave-de-prueba-de-la-replica
CLAVE="cl'ave con \"espacios\" y \$ñ"
fallos=0
limpiar() {
  docker ps -aq --filter "name=^$P-" | xargs -r docker rm -f >/dev/null 2>&1
  docker volume ls -q --filter "name=^$P-" | xargs -r docker volume rm -f >/dev/null 2>&1
  docker network rm "$P" >/dev/null 2>&1
}
trap limpiar EXIT
limpiar
bien() { echo "  ✓ $1"; }
mal() { echo "  ✘ $1"; fallos=$((fallos + 1)); }
igual() { if [ "$2" = "$3" ]; then bien "$1"; else mal "$1: se esperaba «$2» y fue «$3»"; fi; }
b64() { printf '%s' "$1" | base64 -w0; }
en() { docker exec -i "$P-replica" sh -c "$1"; }

if ! docker image inspect "$IMG" >/dev/null 2>&1; then
  docker build -q -f "$RAIZ/docker/servicios.Dockerfile" --target rclone -t "$IMG" "$RAIZ/docker" >/dev/null || exit 1
fi
docker network create "$P" >/dev/null
for v in origen estado sftp s3; do docker volume create "$P-$v" >/dev/null; done

servidor_sftp() { # con una llave nueva cada vez que se crea
  docker rm -f "$P-sftp" >/dev/null 2>&1
  docker run -d --name "$P-sftp" --network "$P" --network-alias nas-sftp -v "$P-sftp:/datos" -e RCLONE_PASS="$CLAVE" --entrypoint sh "$IMG" -c \
    'apk add -q openssh-keygen; ssh-keygen -q -t ed25519 -N "" -f /tmp/k; exec rclone serve sftp /datos --addr :2022 --user respaldo --key /tmp/k --vfs-cache-mode writes' >/dev/null
}
servidor_sftp
docker run -d --name "$P-s3" --network "$P" --network-alias nas-s3 -v "$P-s3:/datos" --entrypoint sh "$IMG" -c \
  "mkdir -p /datos/respaldos; exec rclone serve s3 /datos --addr :9000 --auth-key 'AKIAPRUEBA,$(printf 'secreto-s3-de-prueba')' --vfs-cache-mode writes" >/dev/null
docker run -d --name "$P-smb" --network "$P" --network-alias nas-smb -e CLAVE="$CLAVE" alpine:3 sh -c '
  apk add -q samba && adduser -D respaldo && mkdir -p /datos && chown respaldo /datos
  printf "[global]\nserver min protocol = SMB3\nmap to guest = never\n[respaldos]\npath = /datos\nread only = no\nvalid users = respaldo\n" > /etc/samba/smb.conf
  printf "%s\n%s\n" "$CLAVE" "$CLAVE" | smbpasswd -s -a respaldo && exec smbd --foreground --no-process-group' >/dev/null

docker run --rm -v "$P-origen:/o" --entrypoint sh "$IMG" -c '
  mkdir -p /o/oracle /o/minio/adjuntos /o/configuracion
  echo respaldo-uno > /o/oracle/inventario_20260101_000000.dmp; echo foto > /o/minio/adjuntos/foto.jpg; echo cfg > /o/configuracion/configuracion_1.tar.enc
  echo medio > /o/oracle/inventario_20260102_000000.parcial
  find /o -type f -exec touch -d @$(($(date +%s) - 600)) {} +'
docker run -d --name "$P-replica" --network "$P" --tmpfs /tmp:mode=0700 -v "$P-origen:/origen:ro" -v "$P-estado:/estado" -v "$RAIZ/deploy/backup:/config:ro" \
  -e BACKUP_REPLICA_CRYPT_PASSWORD="$CLAVE_CRYPT" -e BACKUP_REPLICA_INTERVAL_SECONDS=4 --entrypoint /bin/sh "$IMG" /config/replicar.sh >/dev/null

n=0
pedir() { # pedir clave=valor…: deja el pedido como lo hace la API y espera la respuesta
  n=$((n + 1)); local id par texto; id="00000000-0000-4000-8000-$(printf '%012d' "$n")"
  texto="pedido=$(b64 "$id")"
  for par in "$@"; do texto+=$'\n'"${par%%=*}=$(b64 "${par#*=}")"; done
  printf '%s\n' "$texto" | docker exec -i -u 1001 "$P-replica" sh -c 'umask 077; cat > /estado/.p && mv /estado/.p /estado/pendiente'
  for _ in $(seq 90); do
    respuesta="$(en "grep -F pedido=$id /estado/resultado" 2>/dev/null)"
    [ -n "$respuesta" ] && break; sleep 1
  done
  respuesta="$(sed -E 's/.*resultado=(\S+) error=(\S+).*/\1 \2/' <<<"$respuesta")"
}
estado_pantalla() { en 'grep ^pantalla /estado/estado' 2>/dev/null | cut -f"$1"; }
esperar_estado() { for _ in $(seq 40); do [ "$(estado_pantalla 2)" = "$1" ] && break; sleep 1; done; igual "$2" "$1" "$(estado_pantalla 2)"; }
descifrado() { # descifrado <archivo>: lo que leería quien recupera con la clave
  docker exec -e RCLONE_CRYPT_PASSWORD="$(docker run --rm "$IMG" obscure "$CLAVE_CRYPT")" -e RCLONE_CRYPT_FILENAME_ENCRYPTION=off -e RCLONE_CRYPT_DIRECTORY_NAME_ENCRYPTION=false \
    "$P-replica" sh -c "rclone --config /tmp/replica/pantalla.conf cat ':crypt,remote=\"$1/cifrado\":oracle/inventario_20260101_000000.dmp'" 2>/dev/null
}
sleep 12 # samba se instala al arrancar
for _ in $(seq 60); do docker exec "$P-smb" sh -c 'pgrep smbd' >/dev/null 2>&1 && break; sleep 1; done

echo "Sin destino"
igual "el servicio late y no anuncia fallas" 1 "$(en 'wc -l < /estado/estado' | tr -d ' ')"
igual "la API puede escribir en la carpeta" 1001 "$(en 'stat -c %u /estado')"

echo "SFTP"
SFTP=(type=sftp host=nas-sftp port=2022 user=respaldo "secret=$CLAVE" "path=inventario/copias de seguridad")
pedir type=sftp host=nas-sftp port=2022 user=respaldo secret=mala path=x; igual "clave mala" "ERROR ACCESS_DENIED" "$respuesta"
pedir type=sftp host=nas-no-existe port=2022 user=respaldo secret=x path=x; igual "servidor que no existe" "ERROR UNREACHABLE" "$respuesta"
igual "un rechazo no deja destino ni credenciales" "" "$(en 'ls /estado | grep -E "^(destino|pendiente)$"')"
pedir "${SFTP[@]}"; igual "destino correcto, con una clave de caracteres especiales" "OK -" "$respuesta"
igual "las credenciales solo las lee su dueño" 600 "$(en 'stat -c %a /estado/destino')"
igual "muestra la huella del servidor" SHA256 "$(en 'cut -c1-6 /estado/huella | head -1')"
esperar_estado ok "copia"
R='destino:inventario/copias de seguridad'
igual "el respaldo se descifra con la clave" respaldo-uno "$(descifrado "$R")"
igual "en el destino va cifrado" 0 "$(docker exec "$P-sftp" sh -c 'grep -rl respaldo-uno /datos | wc -l' | tr -d ' ')"
igual "no copia respaldos a medio hacer ni deja archivos de prueba" 0 "$(docker exec "$P-sftp" sh -c 'find /datos -name "*parcial*" -o -name ".prueba*" | wc -l' | tr -d ' ')"
pedir type=sftp host=nas-sftp port=2022 user=respaldo secret=mala path=x
igual "un cambio rechazado conserva el destino anterior" "ERROR ACCESS_DENIED inventario/copias de seguridad" "$respuesta $(en "sed -n 's/^path=//p' /estado/destino | base64 -d")"
servidor_sftp; sleep 5
en 'rm -f /tmp/replica/ultimo_pantalla'
esperar_estado falla "un servidor con otra llave deja de recibir copias"
igual "y dice por qué" HOST_KEY_CHANGED "$(estado_pantalla 4)"

echo "SMB"
pedir type=smb host=nas-smb port=445 user=respaldo secret=mala container=respaldos path=; igual "clave mala" "ERROR ACCESS_DENIED" "$respuesta"
pedir type=smb host=nas-smb port=445 user=respaldo "secret=$CLAVE" container=nada path=; igual "recurso que no existe" "ERROR PATH_NOT_FOUND" "$respuesta"
pedir type=smb host=nas-smb port=445 user=respaldo "secret=$CLAVE" container=respaldos path=inventario; igual "destino correcto" "OK -" "$respuesta"
esperar_estado ok "copia"
igual "el respaldo se descifra con la clave" respaldo-uno "$(descifrado destino:respaldos/inventario)"

echo "S3"
S3=(type=s3 endpoint=http://nas-s3:9000 region=us-east-1 user=AKIAPRUEBA)
pedir "${S3[@]}" secret=mala container=respaldos path=; igual "clave mala" "ERROR ACCESS_DENIED" "$respuesta"
pedir "${S3[@]}" secret=secreto-s3-de-prueba container=nada path=; igual "bucket que no existe" "ERROR PATH_NOT_FOUND" "$respuesta"
pedir "${S3[@]}" secret=secreto-s3-de-prueba container=respaldos path=inventario; igual "destino correcto" "OK -" "$respuesta"
esperar_estado ok "copia"
igual "el respaldo se descifra con la clave" respaldo-uno "$(descifrado destino:respaldos/inventario)"

echo "Quitar el destino"
docker exec -u 1001 "$P-replica" rm -f /estado/destino /estado/known_hosts /estado/huella
sleep 8
igual "deja de copiar y borra las credenciales de la memoria" "" "$(estado_pantalla 2)$(en 'ls /tmp/replica | grep pantalla')"

if [ "$fallos" -gt 0 ]; then docker logs "$P-replica" 2>&1 | tail -30; echo "$fallos comprobaciones fallaron."; exit 1; fi
echo "Réplica de respaldos: todo correcto."
