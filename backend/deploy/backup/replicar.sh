#!/bin/sh
# Replica BACKUP_DIR fuera del servidor (servicio `backup_replica`, perfil
# «replica» del compose). Gratis: rclone.
# Destinos (se usan los que estén configurados):
#   - /replica: carpeta del host en BACKUP_REPLICA_DIR (otro disco, unidad de red
#     SMB/NFS montada o carpeta sincronizada con otro equipo).
#   - BACKUP_REPLICA_REMOTE: remoto de rclone (sftp:, smb:, s3: compatible…)
#     definido en deploy/backup/rclone.conf (no se versiona).
# Cada BACKUP_REPLICA_INTERVAL_SECONDS (60): copia lo nuevo. Es `copy`, no `sync`:
# borrar o cifrar (ransomware) los respaldos del servidor no se propaga.
#
# Cifrado: con BACKUP_REPLICA_CRYPT_PASSWORD (la crea generar_env.sh o instalacion.sh verificar), la base
# y los adjuntos viajan cifrados (rclone crypt) a <destino>/cifrado/: quien lea la réplica no ve datos.
# configuracion/ va tal cual a <destino>/configuracion/: ya está cifrada con la clave de recuperación y
# es lo que trae la clave de la réplica en una recuperación (instalacion.sh recuperar la descifra sola).
#
# Poda: solo los respaldos de la base (oracle/) de más de BACKUP_REPLICA_RETENTION_DAYS, y solo cuando la
# copia de este ciclo salió bien y el origen tiene un respaldo reciente (un BACKUP_DIR desmontado o vacío
# no vacía la réplica). Los adjuntos no se podan: el espejo conserva su fecha original y se borrarían y
# volverían a subir cada hora.
set -eu
INTERVALO="${BACKUP_REPLICA_INTERVAL_SECONDS:-60}"
RETENCION="${BACKUP_REPLICA_RETENTION_DAYS:-30}"
CLAVE="${BACKUP_REPLICA_CRYPT_PASSWORD:-}"
# Solo respaldos terminados: expdp escribe *.parcial y lo renombra a .dmp al
# terminar (y *.tmp: temporales); --min-age 2m cubre además los adjuntos recién escritos.
OPCIONES="--min-age 2m --exclude restauracion_*.log --exclude *.parcial --exclude *.parcial.log --exclude *.tmp --transfers 2 --retries 5 --low-level-retries 10"
CONF="--config /config/rclone.conf"

if [ -n "$CLAVE" ]; then
  # La clave entra por el entorno (no en la línea de comandos); nombres de archivo legibles (.bin al final).
  RCLONE_CRYPT_PASSWORD="$(printf '%s' "$CLAVE" | rclone obscure -)"
  RCLONE_CRYPT_FILENAME_ENCRYPTION=off
  RCLONE_CRYPT_DIRECTORY_NAME_ENCRYPTION=false
  export RCLONE_CRYPT_PASSWORD RCLONE_CRYPT_FILENAME_ENCRYPTION RCLONE_CRYPT_DIRECTORY_NAME_ENCRYPTION
else
  echo "[replica] AVISO: sin BACKUP_REPLICA_CRYPT_PASSWORD la réplica va SIN cifrar (bash herramientas/instalacion.sh verificar la crea)." >&2
fi

destinos() {
  [ -d /replica ] && [ -w /replica ] && echo /replica
  [ -n "${BACKUP_REPLICA_REMOTE:-}" ] && echo "$BACKUP_REPLICA_REMOTE"
  return 0
}

# Ruta de rclone para los datos de un destino: cifrada (crypt al vuelo) o directa.
datos() { # datos <destino>
  if [ -n "$CLAVE" ]; then printf ':crypt,remote="%s/cifrado":' "${1%/}"; else printf '%s' "$1"; fi
}

copiar() { # copiar <destino>
  # shellcheck disable=SC2086
  if [ -n "$CLAVE" ]; then
    rclone copy /origen "$(datos "$1")" $OPCIONES --exclude "configuracion/**" $CONF 2>/tmp/rclone.err || return 1
    [ ! -d /origen/configuracion ] || rclone copy /origen/configuracion "${1%/}/configuracion" $OPCIONES $CONF 2>>/tmp/rclone.err
  else
    rclone copy /origen "$1" $OPCIONES $CONF 2>/tmp/rclone.err
  fi
}

podar() { # podar <destino>
  # Sin un respaldo de la base de menos de 2 días en el origen, algo anda mal aquí: no se borra nada allá.
  [ -n "$(find /origen/oracle -maxdepth 1 -name 'inventario_*.dmp' -mtime -2 2>/dev/null | head -n 1)" ] || {
    echo "[replica] sin respaldos recientes en el origen: no se poda la réplica" >&2; return 0; }
  # shellcheck disable=SC2086
  rclone delete "${1%/}/oracle" --min-age "${RETENCION}d" $CONF 2>/dev/null || true
  # shellcheck disable=SC2086
  [ -z "$CLAVE" ] || rclone delete "${1%/}/cifrado/oracle" --min-age "${RETENCION}d" $CONF 2>/dev/null || true
}

[ -n "$(destinos)" ] || { echo "[replica] sin destino: defina BACKUP_REPLICA_DIR o BACKUP_REPLICA_REMOTE" >&2; exit 1; }

ciclo=0
while true; do
  for d in $(destinos); do
    if copiar "$d"; then
      date -u +%s > /tmp/ultimo_ok
      # La poda corre una vez por hora, no en cada ciclo, y solo tras una copia correcta.
      if [ $((ciclo % (3600 / INTERVALO + 1))) -eq 0 ]; then podar "$d"; fi
    else
      echo "[replica] $(date -u +%FT%TZ) ERROR copiando a $d: $(tail -1 /tmp/rclone.err)" >&2
    fi
  done
  ciclo=$((ciclo + 1))
  sleep "$INTERVALO"
done
