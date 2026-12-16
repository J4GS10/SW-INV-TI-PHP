#!/usr/bin/env bash
# Carga con muchas personas contra una instalación AISLADA completa (nunca producción), con las imágenes de una
# versión publicada y los topes de CPU y memoria de producción: Caddy, API, worker, Oracle, Redis y adjuntos.
#
#   bash herramientas/qa/carga.sh 1.1.2                        # 50 a 500 personas y, al final, estrés sin pausas
#   ESCALONES=20 MINUTOS=1 bash herramientas/qa/carga.sh 1.1.2  # una pasada corta
#
# Los límites de peticiones son los de producción, salvo el de ingresos por IP: aquí todos salen de un solo equipo.
# Al final compara la base con lo que la API confirmó. Evidencia: api/var/qa/evidencia/carga (no versionada).
set -euo pipefail
export MSYS_NO_PATHCONV=1
VERSION="${1:?Uso: $0 <versión, con sus imágenes cargadas>}"
AQUI="$(cd "$(dirname "$0")" && pwd)"
HERRAMIENTAS="$(cd "$AQUI/.." && pwd)"
RAIZ="$(cd "$AQUI/../.." && (pwd -W 2>/dev/null || pwd))"
DEPLOY="$RAIZ/deploy"
for img in php frontend caddy redis oracle; do
  docker image inspect "inventario-$img:$VERSION" >/dev/null 2>&1 || { echo "Falta inventario-$img:$VERSION." >&2; exit 1; }
done
set +e # aislado.sh lee claves opcionales con grep
# shellcheck source=aislado.sh
source "$AQUI/aislado.sh"
set -e
export IMAGEN_PHP="inventario-php:$VERSION" IMAGEN_FRONTEND="inventario-frontend:$VERSION" IMAGEN_CADDY="inventario-caddy:$VERSION" \
  IMAGEN_REDIS="inventario-redis:$VERSION" IMAGEN_ORACLE="inventario-oracle:$VERSION"
SITIO=carga.inventario.local
export HTTP_ESCUCHA=127.0.0.1 HTTP_PORT=18080 HTTPS_PORT=18443 DOMAIN="$SITIO" TLS_DEFAULT_SNI="$SITIO" \
  RATE_LIMIT_LOGIN_IP=100000/minute ACCESS_TOKEN_EXPIRE_MINUTES=60
EVID="$RAIZ/api/var/qa/evidencia/carga"
mkdir -p "$EVID"
medidor=""
cerrar() {
  [ -z "$medidor" ] || kill "$medidor" 2>/dev/null || true
  # cerrar_ventana borra las imágenes de la prueba: estas son las publicadas y se conservan.
  IMAGEN_PHP=inventario-php:e2e IMAGEN_FRONTEND=inventario-frontend:e2e cerrar_ventana
}
trap cerrar EXIT
sembrar() { "${stack[@]}" run --rm --no-deps -T -e CLAVE -v "$AQUI/sembrar_carga.php:/app/sembrar_carga.php:ro" -v "$EVID:/salida:ro" migrador php /app/sembrar_carga.php "$@"; }

echo "==> Instalación aislada $VERSION…"
"${stack[@]}" --profile '*' down -v --remove-orphans >/dev/null 2>&1 || true
# Sin ha_agente: actúa sobre el proyecto `inventario`, que es producción.
"${stack[@]}" up -d --no-build --wait --wait-timeout 900 api_php worker_php caddy > "$EVID/arranque.log" 2>&1 \
  || { tail -20 "$EVID/arranque.log" >&2; exit 1; }
docker network connect --alias "$SITIO" "${PROYECTO}_salida" "${PROYECTO}-caddy-1" 2>/dev/null \
  || { docker network disconnect "${PROYECTO}_salida" "${PROYECTO}-caddy-1"; docker network connect --alias "$SITIO" "${PROYECTO}_salida" "${PROYECTO}-caddy-1"; }

echo "==> Siembra…"
CLAVE="Carga$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')#7x"; export CLAVE
sembrar > "$EVID/datos.json"

( while true; do
    mapfile -t ids < <(docker ps -q --filter "label=com.docker.compose.project=$PROYECTO")
    docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' "${ids[@]}" 2>/dev/null | sed "s/^/$(date +%s) /"; sleep 4
  done ) > "$EVID/recursos.txt" &
medidor=$!

echo "==> Carga…"
docker run --rm --network "${PROYECTO}_salida" --ulimit nofile=65535:65535 --user "$(id -u):$(id -g)" -e CLAVE \
  -e ESCALONES="${ESCALONES:-50,100,200,300,500}" -e MINUTOS="${MINUTOS:-2}" -v "$AQUI:/scripts:ro" -v "$EVID:/salida" \
  grafana/k6:1.3.0 run --quiet /scripts/carga.js || echo "!! k6 terminó con error." >&2

echo "==> Lo que la API confirmó frente a la base (esperado / real)"
rc=0; sembrar verificar || rc=1
mapfile -t ids < <("${stack[@]}" ps -q)
docker inspect -f '{{.Name}} reinicios={{.RestartCount}} sin_memoria={{.State.OOMKilled}}' "${ids[@]}"
"${stack[@]}" logs --no-log-prefix api_php worker_php 2>/dev/null | grep -E '"level(_name)?":"?(ERROR|CRITICAL|error|critical|400|500)' > "$EVID/errores.log" || true
echo "Errores en el registro de la API y el worker: $(wc -l < "$EVID/errores.log")"
exit "$rc"
