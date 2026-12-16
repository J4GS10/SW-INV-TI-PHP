#!/bin/sh
# Agente de alta disponibilidad (servicio `ha_agente` del compose).
#
# La API no toca Docker: cuando el administrador del sistema elige en Configuración cuántas
# copias quiere, la API escribe el pedido en el volumen ha_estado y este agente lo aplica.
#
#   /ha/deseado   lo escribe la API:   copias=<1-4> pedido=<uuid>
#   /ha/aplicado  lo escribe el agente: pedido=<uuid> resultado=OK|ERROR copias=<n> fecha=<epoch> mensaje=<texto>
#   /ha/estado    lo escribe el agente cada pocos segundos (lo lee la pantalla):
#                   latido<TAB><epoch>
#                   equipo<TAB><cpus><TAB><memoria en bytes><TAB><motor (docker info: OperatingSystem)>
#                   uso<TAB><contenedor><TAB><cpu %><TAB><memoria en uso><TAB><tope>   (uno por contenedor, cada 15 s)
#                   <servicio><TAB><contenedor><TAB><estado><TAB><detalle>   (uno por contenedor)
#
# Solo acepta un pedido con esa forma exacta y lo aplica con un único comando fijo
# (docker compose up --scale de api_php y frontend). No tiene red: lo único que recibe es ese archivo.
set -u

HA=/ha
INTERVALO="${HA_INTERVALO:-5}"
PROYECTO=inventario
compose() {
  docker compose --project-directory /deploy -p "$PROYECTO" -f /deploy/docker-compose.yml \
    --env-file /deploy/.env --env-file /deploy/.env.php "$@"
}

# La API (usuario sin privilegios) debe poder dejar su pedido.
chown "${HA_UID:-1001}" "$HA" 2>/dev/null || true
chmod 0755 "$HA" 2>/dev/null || true

escribir() { # escribir <archivo> <contenido>: reemplazo atómico, legible por la API
  printf '%s\n' "$2" > "$HA/.$1.tmp" && chmod 0644 "$HA/.$1.tmp" && mv -f "$HA/.$1.tmp" "$HA/$1"
}

# Copias que caben en la memoria del equipo: Oracle, el resto del sistema y el sistema operativo ocupan
# unos 5 GiB; cada copia de la API (1,5 GiB de tope) y del frontend (256 MiB) suma ~1,75 GiB. Pedir más
# haría que el sistema operativo matara procesos (Oracle entre ellos) cuando todas llegaran a su tope.
maximo_copias() {
  mem="$(docker info --format '{{.MemTotal}}' 2>/dev/null | tr -dc '0-9')"
  [ -n "$mem" ] || { echo 4; return 0; }
  n=$(( (mem / 1048576 - 5120) / 1792 ))
  [ "$n" -lt 1 ] && n=1
  [ "$n" -gt 4 ] && n=4
  echo "$n"
}

aplicar() { # aplicar <copias> <pedido>
  maximo="$(maximo_copias)"
  if [ "$1" -gt "$maximo" ]; then
    escribir aplicado "pedido=$2 resultado=ERROR copias=$1 fecha=$(date +%s) mensaje=HA_INSUFFICIENT_MEMORY:$maximo"
    echo "[ha_agente] pedido $2: $1 copias rechazado (la memoria del equipo alcanza para $maximo)"
    return 0
  fi
  salida="$(API_COPIAS="$1" compose up -d --no-deps --no-recreate --no-build api_php frontend 2>&1)"
  codigo=$?
  mensaje="$(printf '%s' "$salida" | tr '\t\r\n' '   ' | sed 's/  */ /g' | tail -c 300)"
  if [ "$codigo" -eq 0 ]; then resultado=OK; else resultado=ERROR; fi
  escribir aplicado "pedido=$2 resultado=$resultado copias=$1 fecha=$(date +%s) mensaje=$mensaje"
  echo "[ha_agente] pedido $2: $1 copias -> $resultado"
}

# Consumo de cada contenedor. Medir tarda un par de segundos: se hace cada 15, con un tope para que el latido no se
# atrase si Docker no contesta.
uso=""
ultima_medicion=0
medir() {
  ahora="$(date +%s)"
  [ $((ahora - ultima_medicion)) -ge 15 ] || return 0
  ultima_medicion="$ahora"
  ids="$(docker ps -q --filter "label=com.docker.compose.project=$PROYECTO" 2>/dev/null | tr -d '\r')"
  [ -n "$ids" ] || { uso=""; return 0; }
  # Sin comillas: una palabra por contenedor (son identificadores de Docker).
  # shellcheck disable=SC2086
  uso="$(timeout 10 docker stats --no-stream --format 'uso	{{.Name}}	{{.CPUPerc}}	{{.MemUsage}}' $ids 2>/dev/null | tr -d '\r' | sed 's| / |	|')"
}

estado() {
  # El motor dice si Docker conserva la IP de origen: Docker Desktop la cambia por la de su puerta de enlace.
  equipo="$(docker info --format '{{.NCPU}}	{{.MemTotal}}	{{.OperatingSystem}}' 2>/dev/null | tr -d '\r' || printf '0\t0\t')"
  contenedores="$(docker ps -a --filter "label=com.docker.compose.project=$PROYECTO" \
    --format '{{.Label "com.docker.compose.service"}}	{{.Names}}	{{.State}}	{{.Status}}' 2>/dev/null | tr -d '\r')"
  escribir estado "$(printf 'latido\t%s\nequipo\t%s\n%s\n%s' "$(date +%s)" "$equipo" "$contenedores" "$uso")"
}

# Vigilancia: si corren menos copias de las elegidas (alguien detuvo una, o Docker no la reinició),
# las vuelve a levantar. Como mucho una vez por minuto, para no insistir sobre una que no arranca.
ultima_reparacion=0
# Contenedores «unhealthy»: Docker no los reinicia (solo a los que terminan). Una API o un worker trabados
# saldrían de servicio en silencio (el worker deja de enviar correos y de correr tareas): se reinician, cada
# uno como mucho una vez cada 5 minutos. Oracle no: tiene su propio vigilante y un reinicio a ciegas
# durante una recuperación larga la empeoraría.
reiniciar_enfermos() {
  ahora="$(date +%s)"
  docker ps --filter "label=com.docker.compose.project=$PROYECTO" --filter health=unhealthy \
    --format '{{.Names}} {{.Label "com.docker.compose.service"}}' 2>/dev/null | tr -d '\r' |
  while read -r nombre servicio; do
    case "$servicio" in api_php|worker_php|frontend|mercure) ;; *) continue ;; esac
    ultimo_reinicio="$(cat "/tmp/reinicio_$nombre" 2>/dev/null || echo 0)"
    [ $((ahora - ultimo_reinicio)) -ge 300 ] || continue
    echo "$ahora" > "/tmp/reinicio_$nombre"
    echo "[ha_agente] $nombre ($servicio) no responde a su verificación de salud: se reinicia"
    docker restart "$nombre" >/dev/null 2>&1 || echo "[ha_agente] no se pudo reiniciar $nombre" >&2
  done
}
reparar() { # reparar <copias>
  ahora="$(date +%s)"
  [ $((ahora - ultima_reparacion)) -ge 60 ] || return 0
  for servicio in api_php frontend; do
    corriendo="$(docker ps -q --filter "label=com.docker.compose.project=$PROYECTO" \
      --filter "label=com.docker.compose.service=$servicio" --filter status=running 2>/dev/null | wc -l)"
    if [ "$corriendo" -lt "$1" ]; then
      ultima_reparacion="$ahora"
      echo "[ha_agente] $servicio: $corriendo de $1 copias en marcha; se levantan de nuevo"
      API_COPIAS="$1" compose up -d --no-deps --no-recreate --no-build api_php frontend >/dev/null 2>&1 \
        || echo "[ha_agente] no se pudieron levantar las copias" >&2
      return 0
    fi
  done
}

ultimo="$(sed -n 's/^pedido=\([0-9a-f-]*\) .*/\1/p' "$HA/aplicado" 2>/dev/null)"
echo "[ha_agente] listo (último pedido aplicado: ${ultimo:-ninguno})"
while :; do
  linea="$(head -n 1 "$HA/deseado" 2>/dev/null | tr -d '\r')"
  if printf '%s' "$linea" | grep -Eq '^copias=[1-4] pedido=[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'; then
    copias="${linea#copias=}"; copias="${copias%% *}"
    pedido="${linea##*pedido=}"
    if [ "$pedido" != "$ultimo" ]; then
      aplicar "$copias" "$pedido"
      ultimo="$pedido"
    else
      reparar "$copias"
    fi
  elif [ -n "$linea" ]; then
    echo "[ha_agente] pedido con forma inválida: ignorado" >&2
  fi
  reiniciar_enfermos
  medir
  estado
  sleep "$INTERVALO"
done
