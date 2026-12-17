#!/bin/sh
# Réplica de BACKUP_DIR fuera del servidor (servicio `backup_replica` del compose). Gratis: rclone.
#
# Destinos (se usan todos los que estén configurados; sin ninguno, espera):
#   - carpeta:  BACKUP_REPLICA_DIR con COMPOSE_PROFILES=replica (otro disco, unidad de red montada). La elige la
#               instalación, porque montar una carpeta del servidor exige recrear el contenedor.
#   - remoto:   BACKUP_REPLICA_REMOTE, un remoto de rclone definido en deploy/backup/rclone.conf (no se versiona).
#   - pantalla: el destino de red que el administrador del sistema define en «Estado del sistema» (SFTP, SMB o S3).
# Cada BACKUP_REPLICA_INTERVAL_SECONDS (60): copia lo nuevo. Es `copy`, no `sync`:
# borrar o cifrar (ransomware) los respaldos del servidor no se propaga.
#
# Intercambio con la API, en el volumen replica_estado (/estado). La API nunca se conecta al destino:
#   pendiente  lo escribe la API: un destino por probar. Líneas clave=base64; `pedido` es su identificador.
#   destino    el último que pasó la prueba (mismo formato). La API lo borra para quitarlo.
#   resultado  pedido=<uuid> resultado=OK|ERROR error=<código|-> fecha=<epoch>
#   estado     latido<TAB><epoch>
#              <carpeta|remoto|pantalla><TAB><copiando|ok|falla><TAB><último correcto|0><TAB><código|->
#   huella     huella de la llave del servidor SFTP; known_hosts, la llave: se fija al probar y, si cambia, no se copia.
#
# Cifrado: con BACKUP_REPLICA_CRYPT_PASSWORD (la crea generar_env.sh o instalacion.sh verificar), la base
# y los adjuntos viajan cifrados (rclone crypt) a <destino>/cifrado/: quien lea la réplica no ve datos.
# configuracion/ va tal cual a <destino>/configuracion/: ya está cifrada con la clave de recuperación y
# es lo que trae la clave de la réplica en una recuperación (instalacion.sh recuperar la descifra sola).
# Al destino de la pantalla no se envía nada sin esa clave.
#
# Poda: solo los respaldos de la base (oracle/) de más de BACKUP_REPLICA_RETENTION_DAYS, y solo cuando la
# copia de este ciclo salió bien y el origen tiene un respaldo reciente (un BACKUP_DIR desmontado o vacío
# no vacía la réplica). Los adjuntos no se podan: el espejo conserva su fecha original y se borrarían y
# volverían a subir cada hora.
set -u
ESTADO=/estado
TRABAJO=/tmp/replica
INTERVALO="${BACKUP_REPLICA_INTERVAL_SECONDS:-60}"
RETENCION="${BACKUP_REPLICA_RETENTION_DAYS:-30}"
CLAVE="${BACKUP_REPLICA_CRYPT_PASSWORD:-}"
# Un corte de red breve no es una falla: se avisa cuando pasa este tiempo sin una copia correcta.
TOLERANCIA=900
# Solo respaldos terminados: expdp escribe *.parcial y lo renombra a .dmp al
# terminar (y *.tmp: temporales); --min-age 2m cubre además los adjuntos recién escritos.
OPCIONES="--min-age 2m --exclude restauracion_*.log --exclude *.parcial --exclude *.parcial.log --exclude *.tmp --transfers 2 --retries 5 --low-level-retries 10 --contimeout 20s --timeout 2m"
PRUEBA="--retries 1 --low-level-retries 2 --contimeout 10s --timeout 20s"

# La API (usuario sin privilegios) debe poder dejar su pedido. Lo de este contenedor, con las credenciales, en memoria.
umask 077
mkdir -p "$TRABAJO"
chown "${REPLICA_UID:-1001}" "$ESTADO" 2>/dev/null || true
chmod 0755 "$ESTADO" 2>/dev/null || true

if [ -n "$CLAVE" ]; then
  # La clave entra por el entorno (no en la línea de comandos); nombres de archivo legibles (.bin al final).
  RCLONE_CRYPT_PASSWORD="$(printf '%s' "$CLAVE" | rclone obscure -)"
  RCLONE_CRYPT_FILENAME_ENCRYPTION=off
  RCLONE_CRYPT_DIRECTORY_NAME_ENCRYPTION=false
  export RCLONE_CRYPT_PASSWORD RCLONE_CRYPT_FILENAME_ENCRYPTION RCLONE_CRYPT_DIRECTORY_NAME_ENCRYPTION
else
  echo "[replica] AVISO: sin BACKUP_REPLICA_CRYPT_PASSWORD la réplica va SIN cifrar (bash herramientas/instalacion.sh verificar la crea)." >&2
fi

escribir() { # escribir <archivo> <contenido>: reemplazo atómico, legible por la API
  printf '%s\n' "$2" > "$ESTADO/.$1.tmp" && chmod 0644 "$ESTADO/.$1.tmp" && mv -f "$ESTADO/.$1.tmp" "$ESTADO/$1"
}

# ---- El destino de la pantalla ------------------------------------------------------------------

campo() { # campo <archivo> <clave>: nunca trae saltos de línea, así que no puede agregar opciones a rclone.conf
  sed -n "s/^$2=//p" "$1" 2>/dev/null | head -n 1 | base64 -d 2>/dev/null | tr -d '\r\n\000'
}
ocultar() { campo "$1" "$2" | rclone obscure -; }

configurar() { # configurar <archivo> <known_hosts>: escribe el rclone.conf del destino en la salida
  echo "[destino]"
  case "$(campo "$1" type)" in
    sftp)
      printf 'type = sftp\nhost = %s\nport = %s\nuser = %s\npass = %s\nknown_hosts_file = %s\nshell_type = none\n' \
        "$(campo "$1" host)" "$(campo "$1" port)" "$(campo "$1" user)" "$(ocultar "$1" secret)" "$2" ;;
    smb)
      printf 'type = smb\nhost = %s\nport = %s\nuser = %s\npass = %s\n' \
        "$(campo "$1" host)" "$(campo "$1" port)" "$(campo "$1" user)" "$(ocultar "$1" secret)"
      [ -z "$(campo "$1" domain)" ] || printf 'domain = %s\n' "$(campo "$1" domain)" ;;
    s3)
      printf 'type = s3\nprovider = Other\nendpoint = %s\nregion = %s\naccess_key_id = %s\nsecret_access_key = %s\nno_check_bucket = true\n' \
        "$(campo "$1" endpoint)" "$(campo "$1" region)" "$(campo "$1" user)" "$(campo "$1" secret)" ;;
    *) return 1 ;;
  esac
}

raiz_de() { # raiz_de <archivo>: la ruta dentro del destino; en SMB empieza por el recurso compartido y en S3 por el bucket
  r="$(campo "$1" path)"; c="$(campo "$1" container)"
  printf 'destino:%s' "${c:+$c${r:+/}}$r"
}

codigo_error() { # codigo_error <archivo con la salida de rclone>: de su mensaje a uno que la pantalla traduce
  # SMB y S3 dicen «denegado» tanto al entrar como al escribir: primero lo que solo puede ser del acceso.
  if grep -qiE 'knownhosts|host key' "$1"; then echo HOST_KEY_CHANGED
  elif grep -qiE 'unable to authenticate|logon (is invalid|failure)|bad username|LOGON_FAILURE|InvalidAccessKeyId|SignatureDoesNotMatch|account.*(locked|disabled)' "$1"; then echo ACCESS_DENIED
  elif grep -qiE 'x509|certificate|tls:' "$1"; then echo TLS_ERROR
  elif grep -qiE 'NoSuchBucket|BAD_NETWORK_NAME|network name not found|share name cannot be found|directory not found|no such file' "$1"; then echo PATH_NOT_FOUND
  elif grep -qiE 'no space|quota|disk (is )?full' "$1"; then echo NO_SPACE
  elif grep -qiE 'no such host|connection refused|i/o timeout|deadline exceeded|unreachable|no route|lookup |connection reset|EOF' "$1"; then echo UNREACHABLE
  elif grep -qiE 'permission denied|AccessDenied|access (is )?denied|403|read-only' "$1"; then echo NOT_WRITABLE
  else echo FAILED
  fi
}

probar() { # probar <archivo>: conecta, escribe, lee lo escrito y lo borra; deja el código en $error
  error=-
  [ -n "$CLAVE" ] || { error=NO_ENCRYPTION_KEY; return 1; }
  : > "$TRABAJO/known_hosts"; rm -f "$TRABAJO/huella" "$TRABAJO/prueba.err"
  if [ "$(campo "$1" type)" = sftp ]; then
    timeout 20 ssh-keyscan -T 10 -p "$(campo "$1" port)" "$(campo "$1" host)" > "$TRABAJO/known_hosts" 2>/dev/null
    [ -s "$TRABAJO/known_hosts" ] || { error=UNREACHABLE; return 1; }
    ssh-keygen -lf "$TRABAJO/known_hosts" 2>/dev/null | awk '{print $2, $NF}' | sort -u > "$TRABAJO/huella"
  fi
  configurar "$1" "$TRABAJO/known_hosts" > "$TRABAJO/prueba.conf" || { error=FAILED; return 1; }
  base="$(raiz_de "$1")"; archivo="$base/.prueba-$(date +%s)-$$"; texto="inventario-$(head -c 12 /dev/urandom | base64)"
  # shellcheck disable=SC2086
  if [ "$(campo "$1" type)" != s3 ]; then
    timeout 60 rclone mkdir "$base" --config "$TRABAJO/prueba.conf" $PRUEBA 2> "$TRABAJO/prueba.err" || { error="$(codigo_error "$TRABAJO/prueba.err")"; return 1; }
  fi
  # shellcheck disable=SC2086
  printf '%s' "$texto" | timeout 60 rclone rcat "$archivo" --config "$TRABAJO/prueba.conf" $PRUEBA 2> "$TRABAJO/prueba.err" \
    || { error="$(codigo_error "$TRABAJO/prueba.err")"; return 1; }
  # shellcheck disable=SC2086
  [ "$(timeout 60 rclone cat "$archivo" --config "$TRABAJO/prueba.conf" $PRUEBA 2> "$TRABAJO/prueba.err")" = "$texto" ] || { error=NOT_READABLE; return 1; }
  # Un destino que no deja borrar es válido, y más seguro: ahí los respaldos viejos los retira su dueño.
  # shellcheck disable=SC2086
  timeout 60 rclone deletefile "$archivo" --config "$TRABAJO/prueba.conf" $PRUEBA >/dev/null 2>&1 || true
}

atender_pedidos() { # en paralelo con la copia, que la primera vez puede tardar horas
  while :; do
    if [ -f "$ESTADO/pendiente" ] && cp "$ESTADO/pendiente" "$TRABAJO/pendiente" 2>/dev/null; then
      pedido="$(campo "$TRABAJO/pendiente" pedido)"
      if probar "$TRABAJO/pendiente"; then
        # Pudo llegar otro pedido, o quitarse el destino, durante la prueba: solo vale el que sigue pendiente.
        # El resultado va antes de retirar el pedido: la pantalla nunca lee el de la prueba anterior como si fuera este.
        if cmp -s "$TRABAJO/pendiente" "$ESTADO/pendiente" && cp "$TRABAJO/known_hosts" "$ESTADO/known_hosts" \
          && escribir huella "$(cat "$TRABAJO/huella" 2>/dev/null)" && escribir resultado "pedido=$pedido resultado=OK error=- fecha=$(date +%s)" \
          && mv -f "$ESTADO/pendiente" "$ESTADO/destino"; then
          echo "[replica] destino de la pantalla aceptado ($(campo "$TRABAJO/pendiente" type))"
          rm -f "$TRABAJO/ultimo_pantalla"; touch "$TRABAJO/despertar"
        fi
      elif cmp -s "$TRABAJO/pendiente" "$ESTADO/pendiente"; then
        escribir resultado "pedido=$pedido resultado=ERROR error=$error fecha=$(date +%s)"
        rm -f "$ESTADO/pendiente"
        echo "[replica] destino de la pantalla rechazado: $error $(tail -n 1 "$TRABAJO/prueba.err" 2>/dev/null)" >&2
      fi
      rm -f "$TRABAJO/pendiente" "$TRABAJO/prueba.conf"
    fi
    publicar
    sleep 2
  done
}

# ---- La copia -----------------------------------------------------------------------------------

destinos() { # una línea por destino: <nombre>
  case ",${REPLICA_PERFILES:-}," in *,replica,*) [ -n "${REPLICA_CARPETA:-}" ] && echo carpeta ;; esac
  [ -n "${BACKUP_REPLICA_REMOTE:-}" ] && echo remoto
  [ -f "$ESTADO/destino" ] && echo pantalla
  return 0
}

preparar() { # preparar <nombre>: deja en $raiz y $conf a dónde copiar y con qué configuración
  conf=/config/rclone.conf
  case "$1" in
    carpeta) raiz=/replica; [ -d /replica ] && [ -w /replica ] ;;
    remoto) raiz="$BACKUP_REPLICA_REMOTE" ;;
    pantalla)
      conf="$TRABAJO/pantalla.conf"
      [ -n "$CLAVE" ] && cp "$ESTADO/destino" "$TRABAJO/pantalla" 2>/dev/null \
        && configurar "$TRABAJO/pantalla" "$ESTADO/known_hosts" > "$conf" && raiz="$(raiz_de "$TRABAJO/pantalla")" ;;
  esac
}

# Ruta de rclone para los datos de un destino: cifrada (crypt al vuelo) o directa.
datos() { if [ -n "$CLAVE" ]; then printf ':crypt,remote="%s/cifrado":' "${raiz%/}"; else printf '%s' "$raiz"; fi; }

copiar() {
  # shellcheck disable=SC2086
  if [ -n "$CLAVE" ]; then
    rclone copy /origen "$(datos)" $OPCIONES --exclude "configuracion/**" --config "$conf" 2>"$TRABAJO/rclone.err" || return 1
    [ ! -d /origen/configuracion ] || rclone copy /origen/configuracion "${raiz%/}/configuracion" $OPCIONES --config "$conf" 2>>"$TRABAJO/rclone.err"
  else
    rclone copy /origen "$raiz" $OPCIONES --config "$conf" 2>"$TRABAJO/rclone.err"
  fi
}

podar() {
  # Sin un respaldo de la base de menos de 2 días en el origen, algo anda mal aquí: no se borra nada allá.
  [ -n "$(find /origen/oracle -maxdepth 1 -name 'inventario_*.dmp' -mtime -2 2>/dev/null | head -n 1)" ] || {
    echo "[replica] sin respaldos recientes en el origen: no se poda la réplica" >&2; return 0; }
  rclone delete "${raiz%/}/oracle" --min-age "${RETENCION}d" --config "$conf" 2>/dev/null || true
  [ -z "$CLAVE" ] || rclone delete "${raiz%/}/cifrado/oracle" --min-age "${RETENCION}d" --config "$conf" 2>/dev/null || true
}

anotar() { printf '%s\t%s\t%s\t%s' "$1" "$2" "$(cat "$TRABAJO/ultimo_$1" 2>/dev/null || echo 0)" "$3" > "$TRABAJO/.linea_$1" && mv -f "$TRABAJO/.linea_$1" "$TRABAJO/linea_$1"; }

publicar() {
  lineas="$(for n in $(destinos); do [ -f "$TRABAJO/linea_$n" ] && { cat "$TRABAJO/linea_$n"; echo; }; done)"
  escribir estado "$(printf 'latido\t%s\n%s' "$(date +%s)" "$lineas")"
}

atender_pedidos &

[ -n "$(destinos)" ] || echo "[replica] sin destino todavía: defínalo en «Estado del sistema» o con instalacion.sh instalar"
ciclo=0
while :; do
  rm -f "$TRABAJO/despertar"
  for d in $(destinos); do
    inicio="$(date +%s)"
    [ -f "$TRABAJO/desde_$d" ] || echo "$inicio" > "$TRABAJO/desde_$d"
    # Solo la primera copia se anuncia: las siguientes son de segundos y no cambian lo que ya se sabe.
    [ -f "$TRABAJO/ultimo_$d" ] || grep -q 'falla' "$TRABAJO/linea_$d" 2>/dev/null || anotar "$d" copiando -
    : > "$TRABAJO/rclone.err"
    if preparar "$d" && copiar; then
      date +%s > "$TRABAJO/ultimo_$d"; anotar "$d" ok -
      # La poda corre una vez por hora, no en cada ciclo, y solo tras una copia correcta.
      if [ $((ciclo % (3600 / INTERVALO + 1))) -eq 0 ]; then podar; fi
    elif [ "$d" = pantalla ] && [ ! -f "$ESTADO/destino" ]; then
      : # lo quitaron durante la copia
    else
      codigo="$(codigo_error "$TRABAJO/rclone.err")"
      [ "$d" != carpeta ] || [ -w /replica ] || codigo=PATH_NOT_FOUND
      echo "[replica] $(date -u +%FT%TZ) ERROR copiando a «$d» ($codigo): $(tail -n 1 "$TRABAJO/rclone.err")" >&2
      referencia="$(cat "$TRABAJO/ultimo_$d" 2>/dev/null || cat "$TRABAJO/desde_$d")"
      if [ ! -f "$TRABAJO/ultimo_$d" ] || [ $(($(date +%s) - referencia)) -ge "$TOLERANCIA" ]; then anotar "$d" falla "$codigo"; fi
    fi
  done
  [ -f "$ESTADO/destino" ] || rm -f "$TRABAJO/pantalla" "$TRABAJO/pantalla.conf" "$TRABAJO/linea_pantalla" "$TRABAJO/ultimo_pantalla" "$TRABAJO/desde_pantalla"
  ciclo=$((ciclo + 1))
  espera=0
  while [ "$espera" -lt "$INTERVALO" ] && [ ! -f "$TRABAJO/despertar" ]; do sleep 2; espera=$((espera + 2)); done
done
