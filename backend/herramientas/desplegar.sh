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

humo() {
  local puerto url
  puerto="$(grep -E '^HTTPS_PORT=' "$DEPLOY/.env" | cut -d= -f2 || true)"
  url="https://localhost:${puerto:-443}"
  echo "Prueba de humo por el borde ($url):"
  for ruta in / /health /api/v1/login/sso/providers /api/v1/me /api/v1/gov/config /api/v1/core/activos \
              /api/v1/directorio/estado /api/v1/no-existe /health/full /metrics; do
    printf '  %-32s %s\n' "$ruta" "$(curl -sk -o /dev/null -w '%{http_code}' "$url$ruta")"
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
  local puerto codigo
  puerto="$(grep -E '^HTTPS_PORT=' "$DEPLOY/.env" | cut -d= -f2 || true)"
  for _ in $(seq 1 12); do
    codigo="$(curl -sk -o /dev/null -w '%{http_code}' "https://localhost:${puerto:-443}/health" || true)"
    [ "$codigo" = 200 ] && { echo "Salud verificada: /health 200."; return 0; }
    sleep 5
  done
  if [ "$ORIGEN" = codigo ]; then
    echo "La API no responde /health 200 (último código: ${codigo:-sin respuesta}). Revertir la imagen con: docker tag inventario-php:anterior inventario-php:latest" >&2
  else
    echo "La API no responde /health 200 (último código: ${codigo:-sin respuesta}). Para volver: extraiga el paquete de la versión anterior en esta carpeta y ejecute de nuevo herramientas/desplegar.sh." >&2
  fi
  exit 1
}

# Valor de una variable de deploy/.env, o lo escribe (sin imprimir el archivo: tiene secretos).
leer_env() { sed -n "s/^$1=//p" "$DEPLOY/.env" | tail -1 | tr -d '"'"'"'\r'; }
fijar_env() {
  if grep -q "^$1=" "$DEPLOY/.env"; then sed -i "s|^$1=.*|$1=$2|" "$DEPLOY/.env"; else printf '%s=%s\n' "$1" "$2" >> "$DEPLOY/.env"; fi
}

# Paquete: imágenes de la versión de VERSION, desde imagenes/ (sin red) o del registro privado.
usar_version() {
  local version prefijo="" registro img anterior
  version="$(tr -d ' \r\n' < "$RAIZ/VERSION")"
  [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "VERSION no es una versión válida: '$version'." >&2; exit 1; }
  if compgen -G "$RAIZ/imagenes/*-$version.tar*" >/dev/null; then
    docker image inspect "inventario-php:$version" "inventario-frontend:$version" >/dev/null 2>&1 || {
      echo "Cargando las imágenes de la versión $version…"
      for t in "$RAIZ"/imagenes/*-"$version".tar*; do docker load -q -i "$t" >/dev/null; done
    }
  else
    registro="$(leer_env REGISTRO)"
    [ -n "$registro" ] || { echo "El paquete no trae imagenes/ y deploy/.env no tiene REGISTRO." >&2; exit 1; }
    prefijo="$registro/"
    for img in inventario-php inventario-frontend; do docker pull -q "$prefijo$img:$version" >/dev/null; done
  fi
  for img in inventario-php inventario-frontend; do
    docker image inspect "$prefijo$img:$version" >/dev/null 2>&1 || { echo "Falta la imagen $prefijo$img:$version." >&2; exit 1; }
  done
  anterior="$(leer_env IMAGEN_PHP | sed 's/.*://')"
  echo "Versión $version${anterior:+ (antes: $anterior)}."
  fijar_env IMAGEN_PHP "${prefijo}inventario-php:$version"
  fijar_env IMAGEN_FRONTEND "${prefijo}inventario-frontend:$version"
}

# Tras reiniciar, cada proceso de la API abre su conexión a Oracle en la primera petición (~1 s):
# se hace aquí, en paralelo, para que la primera persona que entra no la espere.
calentar() {
  "${stack[@]}" exec -T api_php sh -c 'for i in 1 2 3 4 5 6 7 8; do php -r "@file_get_contents(\"http://127.0.0.1:8000/health/full\");" & done; wait' >/dev/null 2>&1 || true
  echo "API en caliente: conexiones a la base abiertas."
}

# Respaldo Data Pump inmediato con el servicio de respaldos en marcha, verificado por su log.
respaldar() {
  local salida
  # Dos expdp a la vez sobre el mismo directorio fallan: se espera al que esté en curso
  # (el de arranque de un backup_db recién creado, o el periódico).
  for _ in $(seq 1 90); do
    docker exec inventario-backup_db-1 sh -c 'ls /opt/oracle/respaldos/*.parcial' >/dev/null 2>&1 || break
    sleep 10
  done
  # Con una falla el script sale con 1: se captura igual y decide la verificación de abajo (con su mensaje).
  salida="$(docker exec inventario-backup_db-1 bash /backup/respaldo_db.sh --una-vez 2>&1)" || true
  echo "$salida"
  # Se exige el OK de ESTE respaldo (respaldo_db.sh solo lo imprime si el log de expdp
  # termina «successfully completed» y el .dmp quedó en su lugar).
  echo "$salida" | grep -q '^\[backup_db\] OK' || { echo "El respaldo previo NO se verificó: no se continúa." >&2; exit 1; }
  echo "Respaldo verificado: $(echo "$salida" | sed -n 's/.*-> \(inventario_[0-9_]*\.dmp\).*/\1/p')"
}

case "${1:-subir}" in
  subir)
    # Lo que haría fallar el arranque (nombres, puertos, carpetas, secretos, memoria) se detiene aquí, antes de tocar nada.
    bash "$AQUI/instalacion.sh" verificar
    if [ "$ORIGEN" = codigo ]; then
      # La imagen en uso queda como inventario-php:anterior (reversión de imagen sin reconstruir).
      docker image inspect inventario-php:latest >/dev/null 2>&1 && docker tag inventario-php:latest inventario-php:anterior
      docker build -q "${secreto[@]}" -f "$RAIZ/docker/Dockerfile" --target prod -t inventario-php:latest "$RAIZ" >/dev/null
      # El frontend también: `up --no-build` no lo reconstruye y quedaría el anterior sin avisar.
      docker image inspect inventario-frontend:latest >/dev/null 2>&1 && docker tag inventario-frontend:latest inventario-frontend:anterior
      docker build -q --build-arg VITE_API_URL=/api/v1 \
        --build-arg VITE_SESSION_IDLE_TIMEOUT_MINUTES="$(leer_env SESSION_IDLE_TIMEOUT_MINUTES | grep . || echo 120)" \
        -t inventario-frontend:latest "${FRONTEND_CONTEXT:-$RAIZ/../frontend}" >/dev/null
    else
      usar_version
    fi
    "${stack[@]}" config -q
    # Instalación nueva (sin el volumen de Oracle): no hay datos que respaldar.
    if docker volume inspect inventario_oracle_data >/dev/null 2>&1; then
      respaldar
    else
      echo "Instalación nueva: no hay base que respaldar. El migrador crea el esquema y la cuenta raíz."
    fi
    # Recrea lo que cambió (Oracle se reinicia si cambia su definición); el migrador
    # corre antes que la API y aborta el despliegue si el esquema no queda completo.
    "${stack[@]}" up -d --no-build --wait --wait-timeout 900
    "${stack[@]}" exec -T caddy caddy reload --config /etc/caddy/Caddyfile >/dev/null 2>&1 || true
    "${stack[@]}" logs --no-log-prefix migrador | tail -12
    humo
    exigir_salud
    calentar
    # Entra por cada nombre de DOMAIN como un equipo de la red (avisa; no revierte un despliegue sano).
    bash "$AQUI/instalacion.sh" red || true
    ;;
  estado)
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
    "${stack[@]}" stop api_php worker_php
    "${stack[@]}" run --rm --no-deps --entrypoint /bin/bash -e CONFIRMAR=SI backup_db /backup/restaurar_db.sh "$archivo"
    "${stack[@]}" up -d --no-build --wait --wait-timeout 900
    humo
    exigir_salud
    ;;
  preparar)
    # Paquete: carga o baja las imágenes de la versión antes de la ventana, sin tocar lo que corre.
    [ "$ORIGEN" = paquete ] || { echo "preparar es para el paquete de una versión; desde el código use subir." >&2; exit 2; }
    usar_version
    "${stack[@]}" config -q
    echo "Imágenes listas. Se aplican con: bash herramientas/desplegar.sh"
    ;;
  *)
    echo "Uso: $0 [subir|preparar|esquema|estado|respaldar|restaurar <archivo>|recargar]" >&2
    exit 2
    ;;
esac
