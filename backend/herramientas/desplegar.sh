#!/usr/bin/env bash
# Despliegue de producción con el stack propio del repo PHP (deploy/docker-compose.yml,
# proyecto compose `inventario`).
#
#   bash herramientas/desplegar.sh                  # respaldo verificado, imagen nueva y stack completo
#   bash herramientas/desplegar.sh esquema          # verifica el esquema (migraciones y VPD) sin cambiar nada
#   bash herramientas/desplegar.sh estado           # contenedores, prueba de humo por el borde y worker
#   bash herramientas/desplegar.sh respaldar        # respaldo Data Pump ahora, verificado
#   CONFIRMAR=SI bash herramientas/desplegar.sh restaurar <archivo.dmp>   # respalda y reemplaza la base por ese respaldo
#   bash herramientas/desplegar.sh recargar         # recarga el Caddyfile sin cortar conexiones
#   bash herramientas/desplegar.sh preparar         # paquete: carga las imágenes de la versión sin desplegar
#   bash herramientas/desplegar.sh revertir         # vuelve a las imágenes de la última versión sana (desde el código)
#   bash herramientas/desplegar.sh emergencia <usuario> --confirmar=<usuario> --motivo="…" --operador="…"   # acceso de emergencia (auditado)
#   bash herramientas/desplegar.sh retirar-pruebas "<quién>"   # antes del uso real: desactiva las cuentas de prueba (auditado)
#
# Secretos: deploy/.env (stack; ver README) y deploy/.env.php (APP_SECRET), no versionados.
# Red con inspección TLS: CA_CORPORATIVA=<pem> se pasa al build como secreto (no queda en la imagen).
#
# Dos orígenes, según lo que haya junto a este script:
#   - código (este repositorio): construye las imágenes inventario-php:latest e inventario-frontend:latest;
#   - paquete de una versión (herramientas/publicar_version.sh, sin código): usa las imágenes de esa versión,
#     cargadas de imagenes/ o bajadas del registro privado (REGISTRO en deploy/.env, tras `docker login`),
#     y deja IMAGEN_PHP e IMAGEN_FRONTEND en deploy/.env. Actualizar o volver atrás es desplegar otro paquete.
set -euo pipefail
export MSYS_NO_PATHCONV=1
AQUI="$(cd "$(dirname "$0")" && pwd)"
RAIZ="$(cd "$AQUI/.." && (pwd -W 2>/dev/null || pwd))"
DEPLOY="$RAIZ/deploy"
secreto=()
[ -n "${CA_CORPORATIVA:-}" ] && secreto=(--secret "id=ca_corporativa,src=$CA_CORPORATIVA")
if [ -f "$RAIZ/docker/Dockerfile" ]; then ORIGEN=codigo; else ORIGEN=paquete; fi

for f in .env .env.php; do
  [ -f "$DEPLOY/$f" ] || { echo "Falta deploy/$f (ver README, «Producción»)." >&2; exit 1; }
done
stack=(docker compose -p inventario --project-directory "$DEPLOY" --env-file "$DEPLOY/.env" --env-file "$DEPLOY/.env.php"
  -f "$DEPLOY/docker-compose.yml")
# El agente de alta disponibilidad lee su script de deploy/ha al arrancar: con la huella en su entorno,
# compose lo recrea cuando el script cambia (si no, seguiría corriendo la versión anterior).
HA_AGENTE_HUELLA="$(sha256sum "$DEPLOY/ha/agente.sh" 2>/dev/null | cut -c1-16)"
export HA_AGENTE_HUELLA

# Copias de la API y del frontend que eligió el administrador del sistema (Configuración →
# Alta disponibilidad): el pedido vive en el volumen ha_estado. Sin pedido válido, una copia.
copias_elegidas() {
  local linea=""
  if docker volume inspect inventario_ha_estado >/dev/null 2>&1; then
    linea="$(docker run --rm --network none -v inventario_ha_estado:/ha:ro --entrypoint head caddy:2-alpine -n 1 /ha/deseado 2>/dev/null | tr -d '\r')" || linea=""
  fi
  if [[ "$linea" =~ ^copias=([1-4])\ pedido= ]]; then echo "${BASH_REMATCH[1]}"; else echo 1; fi
}
API_COPIAS="$(copias_elegidas)"
export API_COPIAS

# Entra por el borde de este equipo con la dirección configurada (la primera de DOMAIN), no con «localhost»: Caddy
# solo tiene certificado para los nombres de DOMAIN y por cualquier otro corta la conexión.
borde() {
  local puerto nombre
  puerto="$(sed -n 's/^HTTPS_PORT=//p' "$DEPLOY/.env" | tail -1 | tr -d '"\r')"
  nombre="$(sed -n 's/^DOMAIN=//p' "$DEPLOY/.env" | tail -1 | tr -d '" \r' | cut -d, -f1)"
  echo "https://${nombre:-localhost}:${puerto:-443}"
}
codigo_borde() { curl -sk --connect-to "::127.0.0.1:" -o /dev/null -w '%{http_code}' "$(borde)$1" || true; }

humo() {
  local ruta
  echo "Prueba de humo por el borde ($(borde)):"
  for ruta in / /health /api/v1/login/sso/providers /api/v1/me /api/v1/gov/config /api/v1/core/activos \
              /api/v1/directorio/estado /api/v1/no-existe /health/full /metrics; do
    printf '  %-32s %s\n' "$ruta" "$(codigo_borde "$ruta")"
  done
  printf '  %-32s %s\n' "worker_php" "$("${stack[@]}" ps --format '{{.Health}}' worker_php 2>/dev/null || echo '-')"
  # Dependencias vistas por la API (desde dentro: /health/full está cerrado en el borde).
  local salud
  salud="$("${stack[@]}" exec -T api_php php -r 'echo @file_get_contents("http://127.0.0.1:8000/health/full");' 2>/dev/null || true)"
  for c in database redis storage; do
    printf '  %-32s %s\n' "$c (API)" "$(echo "$salud" | grep -oE "\"$c\":\"[a-z]+\"" | cut -d'"' -f4 || true)"
  done
}

# Un despliegue con la API caída no termina en éxito (fase 8): /health debe responder 200.
exigir_salud() {
  local codigo
  for _ in $(seq 1 12); do
    codigo="$(codigo_borde /health)"
    [ "$codigo" = 200 ] && { echo "Salud verificada: /health 200."; return 0; }
    sleep 5
  done
  echo "La API no responde /health 200 (último código: ${codigo:-sin respuesta})." >&2
  trap - ERR
  guia_reversion
  exit 1
}

# Valor de una variable de deploy/.env, o lo escribe (sin imprimir el archivo: tiene secretos).
leer_env() { sed -n "s/^$1=//p" "$DEPLOY/.env" | tail -1 | tr -d '"'"'"'\r'; }
fijar_env() {
  if grep -q "^$1=" "$DEPLOY/.env"; then sed -i "s|^$1=.*|$1=$2|" "$DEPLOY/.env"; else printf '%s=%s\n' "$1" "$2" >> "$DEPLOY/.env"; fi
}

SERVICIOS="caddy redis rclone agente"
# Oracle se construye aquí y no viaja en el paquete: son 6 GB, y así toma los parches del día. Una etiqueta ya
# construida no se rehace; sin Internet en una actualización, se sigue con la imagen que está en uso.
imagen_oracle() {
  local nueva="inventario-oracle:$1" actual
  if ! docker image inspect "$nueva" >/dev/null 2>&1; then
    echo "Preparando Oracle con los parches del sistema operativo (unos minutos)…"
    if ! docker build -q --no-cache -t "$nueva" "$DEPLOY/oracle" >/dev/null; then
      actual="$(docker inspect -f '{{.Config.Image}}' inventario-oracle-1 2>/dev/null || true)"
      [ -n "$actual" ] || { echo "No se pudo preparar la imagen de Oracle: hace falta Internet en la primera instalación." >&2; exit 1; }
      echo "Aviso: no se pudieron bajar los parches de Oracle; sigue con $actual. Repita el despliegue con Internet." >&2
      nueva="$actual"
    fi
  fi
  fijar_env IMAGEN_ORACLE "$nueva"
}

# Paquete: imágenes de la versión de VERSION, desde imagenes/ (sin red) o del registro privado.
usar_version() {
  local version prefijo="" registro img anterior
  version="$(tr -d ' \r\n' < "$RAIZ/VERSION")"
  [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "VERSION no es una versión válida: '$version'." >&2; exit 1; }
  if compgen -G "$RAIZ/imagenes/*-$version.tar*" >/dev/null; then
    # shellcheck disable=SC2046
    docker image inspect "inventario-php:$version" "inventario-frontend:$version" $(printf "inventario-%s:$version " $SERVICIOS) >/dev/null 2>&1 || {
      echo "Cargando las imágenes de la versión $version…"
      for t in "$RAIZ"/imagenes/*-"$version".tar*; do docker load -q -i "$t" >/dev/null; done
    }
  else
    registro="$(leer_env REGISTRO)"
    [ -n "$registro" ] || { echo "El paquete no trae imagenes/ y deploy/.env no tiene REGISTRO." >&2; exit 1; }
    prefijo="$registro/"
    for img in inventario-php inventario-frontend $(printf "inventario-%s " $SERVICIOS); do docker pull -q "$prefijo$img:$version" >/dev/null; done
  fi
  for img in inventario-php inventario-frontend $(printf "inventario-%s " $SERVICIOS); do
    docker image inspect "$prefijo$img:$version" >/dev/null 2>&1 || { echo "Falta la imagen $prefijo$img:$version." >&2; exit 1; }
  done
  anterior="$(leer_env IMAGEN_PHP | sed 's/.*://')"
  echo "Versión $version${anterior:+ (antes: $anterior)}."
  fijar_env IMAGEN_PHP "${prefijo}inventario-php:$version"
  fijar_env IMAGEN_FRONTEND "${prefijo}inventario-frontend:$version"
  for img in $SERVICIOS; do fijar_env "IMAGEN_${img^^}" "${prefijo}inventario-$img:$version"; done
  imagen_oracle "$version"
}

# Tras reiniciar, cada proceso de la API abre su conexión a Oracle en la primera petición (~1 s):
# se hace aquí, en paralelo, para que la primera persona que entra no la espere.
calentar() {
  "${stack[@]}" exec -T api_php sh -c 'for i in 1 2 3 4 5 6 7 8; do php -r "@file_get_contents(\"http://127.0.0.1:8000/health/full\");" & done; wait' >/dev/null 2>&1 || true
  echo "API en caliente: conexiones a la base abiertas."
}

# Cuenta de consulta de Oracle (ORACLE_READ_USER, p. ej. INVENTARIO_LECTURA): solo CREATE SESSION. El migrador
# le concede SELECT sin secretos (App\Esquema\PermisosLectura). Se crea aquí, como sysdba, porque el dueño
# del esquema no puede crear usuarios; si ya existe, toma la clave de deploy/.env (la fuente de verdad).
# La clave viaja por stdin a sqlplus: no aparece en la lista de procesos. Sin las dos variables, no hace nada.
cuenta_consulta() {
  local usuario clave servicio existe sql
  usuario="$(leer_env ORACLE_READ_USER)"; clave="$(leer_env ORACLE_READ_PASSWORD)"
  [ -n "$usuario" ] && [ -n "$clave" ] || return 0
  [[ "$usuario" =~ ^[A-Za-z][A-Za-z0-9_]{0,29}$ ]] || { echo "Aviso: ORACLE_READ_USER no es un nombre válido de Oracle; no se crea la cuenta de consulta." >&2; return 0; }
  [[ "$clave" =~ ^[A-Za-z][A-Za-z0-9]{11,29}$ ]] || { echo "Aviso: ORACLE_READ_PASSWORD debe tener de 12 a 30 letras y números y empezar con letra; no se crea la cuenta de consulta." >&2; return 0; }
  servicio="$(leer_env ORACLE_SERVICE_NAME)"; servicio="${servicio:-XEPDB1}"
  existe="$(printf 'set heading off feedback off pagesize 0\nalter session set container=%s;\nselect count(*) from dba_users where username = upper(%s);\nexit\n' \
    "$servicio" "'$usuario'" | docker exec -i inventario-oracle-1 sqlplus -s / as sysdba | tr -d '[:space:]')" || existe=""
  [[ "$existe" =~ ^[0-9]+$ ]] || { echo "Aviso: Oracle no respondió; la cuenta de consulta se revisa en el próximo despliegue." >&2; return 0; }
  if [ "$existe" = 0 ]; then
    sql="create user $usuario identified by \"$clave\" profile INVENTARIO_SERVICIO;
grant create session to $usuario;"
  else
    sql="alter user $usuario identified by \"$clave\" account unlock;"
  fi
  if ! printf 'whenever sqlerror exit 1\nalter session set container=%s;\n%s\nexit\n' "$servicio" "$sql" \
      | docker exec -i inventario-oracle-1 sqlplus -s / as sysdba >/dev/null; then
    echo "Aviso: no se pudo crear o actualizar la cuenta de consulta $usuario." >&2; return 0
  fi
  if [ "$existe" = 0 ]; then
    # Recién creada: el migrador (idempotente) le concede los permisos ahora, no en el próximo despliegue.
    "${stack[@]}" run --rm --no-deps migrador 2>/dev/null | grep -E "Permisos de $usuario" || true
    echo "Cuenta de consulta $usuario creada (solo lectura, sin secretos). Para usarla: bash herramientas/instalacion.sh oracle consulta"
  else
    echo "Cuenta de consulta $usuario al día."
  fi
}

# Respaldo Data Pump inmediato con el servicio de respaldos en marcha, verificado por su log.
# Oracle escribe los respaldos como su usuario (uid 54321) en BACKUP_DIR/oracle. Docker Desktop ignora
# los dueños de las carpetas compartidas; Docker Engine en Linux no: sin esto, Data Pump no puede escribir
# el .dmp y el respaldo previo al despliegue falla. Idempotente; en Docker Desktop no hace nada.
permisos_respaldos() {
  case "$(docker info --format '{{.OperatingSystem}}' 2>/dev/null)" in *"Docker Desktop"*) return 0 ;; esac
  local dir; dir="$(leer_env BACKUP_DIR)"
  [ -n "$dir" ] || return 0
  mkdir -p "$dir/oracle" "$dir/minio"
  "${stack[@]}" run --rm --no-deps --user 0 --entrypoint chown backup_db 54321:54321 /opt/oracle/respaldos >/dev/null \
    || { echo "No se pudo dar a Oracle (uid 54321) la carpeta $dir/oracle: los respaldos fallarían." >&2; exit 1; }
}

# Estado de la base en el volumen de Oracle: nueva (sin volumen), lista (inicialización terminada: la marca
# que deja oracle/init/01_usuarios.sh) o incompleta (el primer arranque se cortó antes de terminar).
estado_base() {
  docker volume inspect inventario_oracle_data >/dev/null 2>&1 || { echo nueva; return 0; }
  local r
  r="$(docker run --rm --network none -v inventario_oracle_data:/d:ro --entrypoint sh caddy:2-alpine \
        -c 'if [ -f /d/.inventario_init_ok ]; then echo lista; else echo incompleta; fi' 2>/dev/null)" || r=""
  case "$r" in
    lista|incompleta) echo "$r" ;;
    *) echo "No se pudo leer el volumen de Oracle (inventario_oracle_data): no se continúa." >&2; exit 1 ;;
  esac
}

# Una primera instalación cortada (reinicio, corte de luz, tiempo de espera) deja el volumen de Oracle
# sin la marca de inicialización. La imagen de Oracle no vuelve a correr sus scripts sobre una base ya
# creada, así que nunca quedaría sana: se descarta ese volumen (no tiene datos: los usuarios del sistema
# se crean después de la marca) y la instalación empieza de nuevo.
reiniciar_base_incompleta() {
  echo "La instalación anterior no terminó de preparar Oracle: se descarta esa base vacía y se prepara de nuevo."
  "${stack[@]}" rm -sf oracle backup_db migrador >/dev/null 2>&1 || true
  docker volume rm inventario_oracle_data >/dev/null
}

respaldar() {
  local salida
  permisos_respaldos
  # Sin el servicio de respaldos en marcha (p. ej. el migrador falló en el despliegue anterior y backup_db
  # nunca arrancó), el respaldo se hace con un contenedor de un solo uso contra Oracle.
  if [ "$(docker inspect -f '{{.State.Running}}' inventario-backup_db-1 2>/dev/null)" != true ]; then
    "${stack[@]}" up -d --no-deps --no-build --wait --wait-timeout 600 oracle
    salida="$(timeout "${RESPALDO_TIEMPO_MAX:-1800}" "${stack[@]}" run --rm --no-deps -T --entrypoint /bin/bash backup_db \
      /backup/respaldo_db.sh --una-vez 2>&1)" || true
    echo "$salida"
    grep -q '^\[backup_db\] OK' <<<"$salida" || { echo "El respaldo previo NO se verificó: no se continúa." >&2; exit 1; }
    registrar_respaldo "$salida"
    return 0
  fi
  # Dos expdp a la vez sobre el mismo directorio fallan: se espera al que esté en curso
  # (el de arranque de un backup_db recién creado, o el periódico).
  for _ in $(seq 1 90); do
    docker exec inventario-backup_db-1 sh -c 'ls /opt/oracle/respaldos/*.parcial' >/dev/null 2>&1 || break
    sleep 10
  done
  # Con una falla el script sale con 1: se captura igual y decide la verificación de abajo (con su mensaje).
  # Con tope de tiempo: un Data Pump trabado no deja el despliegue esperando para siempre.
  salida="$(timeout "${RESPALDO_TIEMPO_MAX:-1800}" docker exec inventario-backup_db-1 bash /backup/respaldo_db.sh --una-vez 2>&1)" || true
  echo "$salida"
  # Se exige el OK de ESTE respaldo (respaldo_db.sh solo lo imprime si el log de expdp
  # termina «successfully completed», el .dmp quedó en su lugar y se pudo leer completo).
  grep -q '^\[backup_db\] OK' <<<"$salida" || { echo "El respaldo previo NO se verificó (o superó ${RESPALDO_TIEMPO_MAX:-1800} s): no se continúa." >&2; exit 1; }
  registrar_respaldo "$salida"
}

# El nombre del respaldo previo queda en deploy/.ultimo_respaldo_previo: los mensajes de vuelta atrás lo citan.
registrar_respaldo() {
  local dmp
  dmp="$(echo "$1" | sed -n 's/.*-> \(inventario_[0-9_]*\.dmp\).*/\1/p' | tail -1)"
  echo "Respaldo verificado: $dmp"
  [ -n "$dmp" ] && printf '%s\n' "$dmp" > "$DEPLOY/.ultimo_respaldo_previo"
  return 0
}

# Qué hacer si un despliegue falla a mitad: lo imprime la trampa de errores de `subir`.
guia_reversion() {
  local dmp=""
  [ -f "$DEPLOY/.ultimo_respaldo_previo" ] && dmp="$(cat "$DEPLOY/.ultimo_respaldo_previo")"
  if [ -f "$DEPLOY/.instalacion_en_curso" ]; then
    { echo; echo "La instalación no terminó. Corrija la causa (detalle: docker compose -p inventario logs --tail 50 oracle migrador api_php)"
      echo "y vuelva a ejecutar bash herramientas/desplegar.sh: como la base nunca entró en servicio, se prepara de cero."; } >&2
    return 0
  fi
  {
    echo
    echo "El despliegue no terminó. Lo que corría antes no se borró."
    if [ "$ORIGEN" = codigo ]; then
      echo "  1. Volver a la imagen anterior:   bash herramientas/desplegar.sh revertir"
    else
      echo "  1. Volver a la versión anterior:  extraiga aquí el paquete anterior y ejecute bash herramientas/desplegar.sh"
    fi
    if [ -n "$dmp" ]; then
      echo "  2. Si el migrador ya cambió el esquema, devolver la base al respaldo previo:"
      echo "     CONFIRMAR=SI bash herramientas/desplegar.sh restaurar $dmp"
    fi
    echo "  Detalle: docker compose -p inventario logs --tail 50 migrador api_php"
  } >&2
}

case "${1:-subir}" in
  subir)
    # Lo que haría fallar el arranque (nombres, puertos, carpetas, secretos, memoria) se detiene aquí, antes de tocar nada.
    # Una ventana de pruebas sin cerrar (el proceso murió) deja datos de prueba en la base: primero se cierra.
    if [ -f "$DEPLOY/.ventana_abierta" ]; then
      echo "Hay una ventana de pruebas sin cerrar. Ciérrela antes de desplegar: bash herramientas/ventana_produccion.sh cerrar" >&2
      exit 1
    fi
    bash "$AQUI/instalacion.sh" verificar
    # errtrace: la trampa también salta si falla un comando dentro de una función.
    set -E
    trap 'trap - ERR; guia_reversion' ERR
    if [ "$ORIGEN" = codigo ]; then
      # La imagen en uso queda como inventario-php:anterior (reversión de imagen sin reconstruir), pero solo
      # si está sana: al reintentar tras un despliegue fallido, «anterior» sigue siendo la última buena.
      if [ "$(codigo_borde /health)" = 200 ]; then
        for img in inventario-php inventario-frontend; do
          docker image inspect "$img:latest" >/dev/null 2>&1 && docker tag "$img:latest" "$img:anterior"
        done
      elif docker image inspect inventario-php:anterior >/dev/null 2>&1; then
        echo "La versión en marcha no está sana: se conserva inventario-php:anterior (la última que sí lo estuvo)."
      fi
      docker build -q "${secreto[@]}" -f "$RAIZ/docker/Dockerfile" --target prod -t inventario-php:latest "$RAIZ" >/dev/null
      # El frontend también: `up --no-build` no lo reconstruye y quedaría el anterior sin avisar.
      docker build -q --build-arg VITE_API_URL=/api/v1 \
        --build-arg VITE_SESSION_IDLE_TIMEOUT_MINUTES="$(leer_env SESSION_IDLE_TIMEOUT_MINUTES | grep . || echo 120)" \
        -t inventario-frontend:latest "${FRONTEND_CONTEXT:-$RAIZ/../frontend}" >/dev/null
      for img in $SERVICIOS; do
        docker build -q -f "$RAIZ/docker/servicios.Dockerfile" --target "$img" -t "inventario-$img:latest" "$RAIZ/docker" >/dev/null
      done
      imagen_oracle latest
    else
      usar_version
    fi
    # Instalación nueva (sin el volumen de Oracle, o con uno cuya preparación se cortó): no hay datos que respaldar.
    case "$(estado_base)" in
      lista)
        # Una instalación nueva que falló después de preparar Oracle (p. ej. en el migrador) deja la marca
        # .instalacion_en_curso: esa base nunca entró en servicio, así que se empieza de cero en vez de
        # quedar atascados en una migración a medias.
        if [ -f "$DEPLOY/.instalacion_en_curso" ]; then
          echo "La instalación anterior no terminó (la base nunca entró en servicio)."
          reiniciar_base_incompleta; nueva=1
        else
          nueva=0
        fi ;;
      incompleta) reiniciar_base_incompleta; nueva=1 ;;
      *) nueva=1 ;;
    esac
    # Los volúmenes son externos (compose nunca los borra): se crean aquí; si ya existen, no se tocan.
    for v in oracle_data caddy_data caddy_config adjuntos_data minio_data; do
      docker volume inspect "inventario_$v" >/dev/null 2>&1 || docker volume create "inventario_$v" >/dev/null
    done
    "${stack[@]}" config -q
    permisos_respaldos
    if [ "$nueva" = 0 ]; then
      respaldar
    else
      echo "Instalación nueva: no hay base que respaldar. El migrador crea el esquema y la cuenta raíz."
      : > "$DEPLOY/.instalacion_en_curso"
    fi
    # Recrea lo que cambió (Oracle se reinicia si cambia su definición); el migrador
    # corre antes que la API y aborta el despliegue si el esquema no queda completo.
    "${stack[@]}" up -d --no-build --wait --wait-timeout 900
    "${stack[@]}" exec -T caddy caddy reload --config /etc/caddy/Caddyfile >/dev/null 2>&1 \
      || echo "Aviso: Caddy no recargó el Caddyfile (sigue con la configuración anterior). Revise: bash herramientas/desplegar.sh recargar" >&2
    "${stack[@]}" logs --no-log-prefix migrador | tail -12
    # Desde aquí lo que decide es exigir_salud (que da la guía si falla): la prueba de humo solo informa, y
    # con la trampa activa sus subcomandos (curl a rutas que responden 401 o 404) la disparaban en falso.
    trap - ERR
    humo
    exigir_salud
    rm -f "$DEPLOY/.instalacion_en_curso"
    calentar
    cuenta_consulta
    # Entra por cada nombre de DOMAIN como un equipo de la red (avisa; no revierte un despliegue sano).
    bash "$AQUI/instalacion.sh" red || true
    # Claves, ajustes y CA privada, cifrados junto a los respaldos: con ellos se recupera en otro servidor.
    bash "$AQUI/instalacion.sh" guardar-config || true
    ;;
  estado)
    [ ! -f "$DEPLOY/.ventana_abierta" ] || echo "!! Hay una ventana de pruebas sin cerrar: bash herramientas/ventana_produccion.sh cerrar" >&2
    "${stack[@]}" ps
    humo
    ;;
  respaldar)
    respaldar
    ;;
  esquema)
    # Solo lectura: migraciones pendientes y diferencias de la capa de seguridad (VPD, disparadores, kardex).
    "${stack[@]}" run --rm --no-deps migrador php bin/console app:esquema:actualizar --verificar --no-ansi 2>/dev/null
    ;;
  recargar)
    "${stack[@]}" exec caddy caddy reload --config /etc/caddy/Caddyfile
    ;;
  restaurar)
    # Reemplaza la base completa por un respaldo de BACKUP_DIR/oracle. Antes respalda la actual, por si el
    # archivo no era el correcto; al terminar, el migrador repone VPD, disparadores y permisos.
    archivo="${2:-}"
    [[ "$archivo" =~ ^inventario_[0-9_]+\.dmp$ ]] && [ "${CONFIRMAR:-}" = SI ] || {
      echo "Uso: CONFIRMAR=SI $0 restaurar inventario_AAAAMMDD_HHMMSS.dmp (reemplaza la base completa)" >&2; exit 2; }
    respaldar
    previo="$(cat "$DEPLOY/.ultimo_respaldo_previo" 2>/dev/null || true)"
    # El agente de alta disponibilidad levantaría la API de nuevo en un minuto, sobre una base a medio restaurar.
    "${stack[@]}" stop ha_agente api_php worker_php
    # Si la restauración falla, la API queda detenida a propósito (la base puede estar a medias): se dice
    # cómo seguir, en vez de terminar en silencio.
    if ! "${stack[@]}" run --rm --no-deps -T --entrypoint /bin/bash -e CONFIRMAR=SI backup_db /backup/restaurar_db.sh "$archivo"; then
      {
        echo
        echo "La restauración de $archivo falló. La API y el worker quedaron DETENIDOS para no trabajar sobre una base a medias."
        [ -n "$previo" ] && echo "  Volver a la base de antes de restaurar:  CONFIRMAR=SI bash herramientas/desplegar.sh restaurar $previo"
        echo "  Reanudar sin cambiar la base (solo si sabe que quedó bien):  bash herramientas/desplegar.sh"
      } >&2
      exit 1
    fi
    "${stack[@]}" up -d --no-build --wait --wait-timeout 900
    humo
    exigir_salud
    ;;
  emergencia)
    # Acceso de emergencia de un SUPER_ADMIN (app:acceso-emergencia). La auditoría guarda además quién lo
    # ejecutó en el servidor (usuario y equipo), que no depende de lo que se escriba en --operador.
    shift
    [ "$#" -ge 1 ] || { echo "Uso: $0 emergencia <usuario> --confirmar=<usuario> --motivo=\"…\" --operador=\"…\" [--contrasena-temporal]" >&2; exit 2; }
    "${stack[@]}" exec -T -e "OPERADOR_SO=${SUDO_USER:-${USER:-${USERNAME:-desconocido}}}@$(hostname)" api_php \
      php bin/console app:acceso-emergencia "$@"
    ;;
  retirar-pruebas)
    # Último paso antes de dar los accesos: las cuentas de prueba comparten clave y una es SUPER_ADMIN.
    [ -n "${2:-}" ] || { echo "Uso: $0 retirar-pruebas \"<quién lo ejecuta>\"" >&2; exit 2; }
    "${stack[@]}" exec -T -e "OPERADOR_SO=${SUDO_USER:-${USER:-${USERNAME:-desconocido}}}@$(hostname)" api_php \
      php bin/console app:test-accounts:retire --operador="$2"
    ;;
  revertir)
    # Vuelve a las imágenes «anterior» (la última versión que estuvo sana). No toca la base: si el migrador
    # ya la cambió, restaure además el respaldo previo (lo indica al terminar).
    [ "$ORIGEN" = codigo ] || { echo "En el paquete de una versión se vuelve atrás desplegando el paquete anterior." >&2; exit 2; }
    for img in inventario-php inventario-frontend; do
      docker image inspect "$img:anterior" >/dev/null 2>&1 || { echo "No hay $img:anterior a la cual volver." >&2; exit 1; }
    done
    for img in inventario-php inventario-frontend; do docker tag "$img:anterior" "$img:latest"; done
    "${stack[@]}" up -d --no-build --wait --wait-timeout 900
    humo
    exigir_salud
    if [ -f "$DEPLOY/.ultimo_respaldo_previo" ]; then
      echo "Imágenes anteriores en marcha. Si el despliegue fallido alcanzó a migrar el esquema y algo no cuadra:"
      echo "  CONFIRMAR=SI bash herramientas/desplegar.sh restaurar $(cat "$DEPLOY/.ultimo_respaldo_previo")"
    fi
    ;;
  preparar)
    # Paquete: carga o baja las imágenes de la versión antes de la ventana, sin tocar lo que corre.
    [ "$ORIGEN" = paquete ] || { echo "preparar es para el paquete de una versión; desde el código use subir." >&2; exit 2; }
    usar_version
    "${stack[@]}" config -q
    echo "Imágenes listas. Se aplican con: bash herramientas/desplegar.sh"
    ;;
  *)
    echo "Uso: $0 [subir|revertir|emergencia|retirar-pruebas|preparar|esquema|estado|respaldar|restaurar <archivo>|recargar]" >&2
    exit 2
    ;;
esac
