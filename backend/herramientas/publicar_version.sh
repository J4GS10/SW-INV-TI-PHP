#!/usr/bin/env bash
# Arma una versión para instalar en un cliente sin entregarle el código (docs/PUBLICAR_VERSION.md).
#
#   bash herramientas/publicar_version.sh 1.0.0                     # imágenes + paquete dist/inventario-1.0.0.tar.gz
#   REGISTRO=ghcr.io/<cuenta> SUBIR=SI bash herramientas/publicar_version.sh 1.0.0
#                                                                  # además sube las imágenes al registro privado
#                                                                  # (antes: docker login <registro>)
#   SIN_IMAGENES=SI ...                                            # paquete liviano: el cliente baja las imágenes
#                                                                  # del registro (REGISTRO en su deploy/.env)
#
# 1. Exige un árbol limpio en backend/ y frontend/: la versión sale de un commit (queda en las etiquetas).
# 2. Construye inventario-php:<versión> (target prod: sin pruebas, docs ni herramientas) e
#    inventario-frontend:<versión> (compilado, sin mapas de fuente), y comprueba que no lleven código de más.
# 3. Arma dist/inventario-<versión>/: compose, Caddyfile, plantillas de .env, scripts de Oracle y respaldos,
#    desplegar.sh, generar_env.sh, migrar_bucket.sh, LEEME.md (docs/INSTALACION_CLIENTE.md), VERSION,
#    imagenes/*.tar y SHA256SUMS. Ni el repositorio, ni el código fuente, ni secretos.
# Una versión publicada no se reescribe: si dist/inventario-<versión> ya existe, se usa otro número.
set -euo pipefail
export MSYS_NO_PATHCONV=1
AQUI="$(cd "$(dirname "$0")" && pwd)"
RAIZ="$(cd "$AQUI/.." && (pwd -W 2>/dev/null || pwd))"
REPO="$(cd "$AQUI/../.." && (pwd -W 2>/dev/null || pwd))"
VERSION="${1:-}"
secreto=()
[ -n "${CA_CORPORATIVA:-}" ] && secreto=(--secret "id=ca_corporativa,src=$CA_CORPORATIVA")

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Uso: $0 <versión>, por ejemplo 1.0.0" >&2; exit 2; }
DIST="$REPO/dist"
PAQ="$DIST/inventario-$VERSION"
[ ! -e "$PAQ" ] && [ ! -e "$PAQ.tar.gz" ] || { echo "La versión $VERSION ya se armó ($PAQ): use otro número." >&2; exit 1; }
if [ -n "$(git -C "$REPO" status --porcelain -- backend frontend)" ]; then
  echo "Hay cambios sin commit en backend/ o frontend/: la versión debe salir de un commit." >&2; exit 1
fi
COMMIT="$(git -C "$REPO" rev-parse --short HEAD)"
etiquetas=(--label "org.opencontainers.image.version=$VERSION" --label "org.opencontainers.image.revision=$COMMIT"
  --label "org.opencontainers.image.title=Inventario TI")

IMAGENES="inventario-php inventario-frontend inventario-caddy inventario-redis inventario-rclone inventario-agente"
echo "Versión $VERSION (commit $COMMIT)"
echo "==> Imagen de la API"
# --pull: una versión para clientes sale con las imágenes base al día (parches), no con las de la caché.
# --no-cache-filter prod: los parches de Debian se instalan de nuevo, no los del día en que se guardó la capa.
docker build -q --pull --no-cache-filter prod "${secreto[@]}" "${etiquetas[@]}" -f "$RAIZ/docker/Dockerfile" --target prod \
  --build-arg "APP_VERSION=$VERSION" \
  -t "inventario-php:$VERSION" "$RAIZ" >/dev/null
echo "==> Imagen de la interfaz"
# El aviso de inactividad de la interfaz queda en 120 minutos (el valor por defecto de la API).
docker build -q --pull --no-cache-filter runtime "${etiquetas[@]}" --build-arg VITE_API_URL=/api/v1 --build-arg VITE_SESSION_IDLE_TIMEOUT_MINUTES=120 \
  -t "inventario-frontend:$VERSION" "$REPO/frontend" >/dev/null

echo "==> Imágenes de los servicios (Caddy, Redis, réplica y agente)"
for img in caddy redis rclone agente; do
  docker build -q --pull --no-cache-filter "$img" "${etiquetas[@]}" -f "$RAIZ/docker/servicios.Dockerfile" --target "$img" \
    -t "inventario-$img:$VERSION" "$RAIZ/docker" >/dev/null
done
# Oracle no viaja en el paquete (se construye en el cliente); aquí se comprueba que se construye y sale limpia.
docker build -q --no-cache -t "inventario-oracle:$VERSION" "$RAIZ/deploy/oracle" >/dev/null

echo "==> Revisión de lo que llevan las imágenes"
docker run --rm --entrypoint sh "inventario-php:$VERSION" -c '
  for p in /app/tests /app/.git /app/.env.local /repo /docs; do
    [ ! -e "$p" ] || { echo "La imagen lleva $p" >&2; exit 1; }
  done
  php -v | head -1'
docker run --rm --entrypoint sh "inventario-frontend:$VERSION" -c '
  if find /usr/share/nginx/html -name "*.map" -o -name "*.ts" -o -name "*.tsx" | grep -q .; then
    echo "La interfaz lleva mapas o código fuente" >&2; exit 1
  fi'

# Ninguna versión sale con vulnerabilidades altas o críticas que ya tengan corrección publicada.
# Sin acceso a la base de Trivy (red cerrada): SIN_ESCANEO=SI, y se escanea antes de entregarla.
if [ "${SIN_ESCANEO:-}" != SI ]; then
  echo "==> Vulnerabilidades (Trivy: HIGH y CRITICAL con corrección publicada)"
  for img in $(printf "%s:$VERSION " $IMAGENES) "inventario-oracle:$VERSION" $(grep -oE 'pgsty/[a-z]+@sha256:[0-9a-f]+' "$RAIZ/deploy/docker-compose.yml" | sort -u); do
    docker run --rm -v //var/run/docker.sock:/var/run/docker.sock -v inventario-trivy:/root/.cache \
      -v "$RAIZ/docker/trivyignore.yaml:/trivyignore.yaml:ro" aquasec/trivy:0.58.1 image --timeout 90m --ignorefile /trivyignore.yaml --quiet --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed --exit-code 3 "$img" \
      || case $? in
           # Hallazgos (código 3) y fallas del escáner (otro código, p. ej. tiempo agotado en Oracle, 6 GB) son distintos.
           3) echo "La imagen $img tiene vulnerabilidades corregibles: actualice la base o el paquete y use otro número." >&2; exit 1 ;;
           *) echo "Trivy no pudo revisar $img (ver el error de arriba): no es un hallazgo; repita con el mismo número." >&2; exit 1 ;;
         esac
  done
fi

echo "==> Paquete"
mkdir -p "$PAQ/herramientas" "$PAQ/deploy" "$PAQ/imagenes"
cp "$AQUI/desplegar.sh" "$AQUI/instalacion.sh" "$AQUI/generar_env.sh" "$AQUI/migrar_bucket.sh" "$PAQ/herramientas/"
cp "$RAIZ/deploy/docker-compose.yml" "$RAIZ/deploy/Caddyfile" "$RAIZ/deploy/.env.example" "$RAIZ/deploy/.env.php.example" "$PAQ/deploy/"
cp -R "$RAIZ/deploy/oracle" "$RAIZ/deploy/backup" "$RAIZ/deploy/ha" "$PAQ/deploy/"
# Lo que el compose monta de deploy/ tiene que ir en el paquete: si falta, en el cliente el servicio no arranca.
while IFS= read -r ruta; do
  [ -e "$PAQ/deploy/$ruta" ] || { echo "El paquete no lleva deploy/$ruta, que el compose usa." >&2; exit 1; }
done < <(sed -nE 's/^ *- \.\/([^:]+):.*/\1/p; s/.*"\/deploy\/([^"]+)".*/\1/p' "$RAIZ/deploy/docker-compose.yml")
cp "$REPO/docs/INSTALACION_CLIENTE.md" "$PAQ/LEEME.md"
printf '%s\n' "$VERSION" > "$PAQ/VERSION"
if [ "${SIN_IMAGENES:-}" = SI ]; then
  rmdir "$PAQ/imagenes"
else
  for img in $IMAGENES; do
    docker save -o "$PAQ/imagenes/$img-$VERSION.tar" "$img:$VERSION"
  done
fi
(cd "$PAQ" && find . -type f ! -name SHA256SUMS | sort | xargs sha256sum > SHA256SUMS)
(cd "$DIST" && tar -czf "inventario-$VERSION.tar.gz" "inventario-$VERSION")

if [ "${SUBIR:-}" = SI ]; then
  [ -n "${REGISTRO:-}" ] || { echo "SUBIR=SI necesita REGISTRO." >&2; exit 2; }
  for img in $IMAGENES; do
    docker tag "$img:$VERSION" "$REGISTRO/$img:$VERSION"
    docker push -q "$REGISTRO/$img:$VERSION"
  done
fi

echo "Listo: $(basename "$PAQ").tar.gz ($(du -h "$PAQ.tar.gz" | cut -f1)) en dist/."
echo "Sugerido: git tag -a v$VERSION -m \"Versión $VERSION\" y anotar los cambios en docs/VERSIONES.md."
