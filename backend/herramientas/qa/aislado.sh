#!/usr/bin/env bash
# Modo aislado de qa/e2e.sh (AISLADO=SI): la suite de navegador contra una instalación NUEVA y desechable hecha
# con el código de este repositorio, sin detener ni tocar producción. Lo carga e2e.sh con `source`, después de
# ventana_produccion.sh, y reemplaza lo que allí apunta a producción:
#
#   - proyecto compose propio (inventario-aislado), con su red, sus volúmenes y sus claves al azar;
#   - imágenes propias (inventario-php:e2e e inventario-frontend:e2e): nunca `latest`, que usa producción;
#   - abrir = base vacía + migrador; cerrar = borrar contenedores y volúmenes.
#
# No publica ningún puerto. Cada corrida empieza con la base vacía: borra la instalación aislada que haya quedado
# (los datos acumulados de corridas anteriores daban fallas falsas). MANTENER=SI la deja en pie al terminar, para
# revisarla; REUSAR=SI la reutiliza tal como quedó, para repetir rápido mientras se depura una prueba.
#
# Como producción (datos reales): RESPALDO=/ruta/inventario_AAAAMMDD_HHMMSS.dmp restaura esa copia de producción en
# la base aislada y luego corre el migrador, que le aplica las migraciones nuevas (así se prueban sobre datos reales).
# CLAVES_PRODUCCION=/ruta/archivo con las líneas FIELD_ENCRYPTION_KEY= y HMAC_KEYS= de producción: sin ellas, lo
# cifrado de la copia (documentos de identidad, credenciales de licencias, 2FA) no se puede leer. El archivo de claves
# solo se lee; las claves quedan en api/var/qa/aislado/deploy/.env (no versionado), que se borra al cerrar sin MANTENER.
PROYECTO=inventario-aislado
AISLADO_DIR="$HERRAMIENTAS/../api/var/qa/aislado"
mkdir -p "$AISLADO_DIR/deploy" "$AISLADO_DIR/herramientas" "$AISLADO_DIR/respaldos/oracle"
# Oracle escribe y lee ahí con su propio usuario (uid 54321), no con el de quien corre las pruebas. En Windows,
# Docker Desktop no aplica permisos a la carpeta montada; en Linux sí.
chmod 0777 "$AISLADO_DIR/respaldos/oracle"
AISLADO_DIR="$(cd "$AISLADO_DIR" && (pwd -W 2>/dev/null || pwd))"

leer() { grep -E "^$1=" "$AISLADO_DIR/deploy/.env" | head -1 | cut -d= -f2-; }
fijar() { sed -i "/^$1=/d" "$AISLADO_DIR/deploy/.env"; printf '%s=%s\n' "$1" "$2" >> "$AISLADO_DIR/deploy/.env"; }

if [ ! -f "$AISLADO_DIR/deploy/.env" ]; then
  cp "$DEPLOY/.env.example" "$DEPLOY/.env.php.example" "$AISLADO_DIR/deploy/"
  cp "$HERRAMIENTAS/generar_env.sh" "$AISLADO_DIR/herramientas/"
  bash "$AISLADO_DIR/herramientas/generar_env.sh" >/dev/null || { echo "!! No se pudieron generar las claves." >&2; exit 1; }
  fijar BACKUP_DIR "$AISLADO_DIR/respaldos"
  fijar COMPOSE_PROFILES ""
  fijar ORACLE_READ_USER ""
  fijar SUPER_ADMIN_PASSWORD "Qa$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')#7x"
fi
if [ -n "${CLAVES_PRODUCCION:-}" ]; then
  [ -r "$CLAVES_PRODUCCION" ] || { echo "!! No se puede leer CLAVES_PRODUCCION=$CLAVES_PRODUCCION." >&2; exit 1; }
  for clave in FIELD_ENCRYPTION_KEY HMAC_KEYS; do
    valor="$(grep -E "^$clave=" "$CLAVES_PRODUCCION" | head -1 | cut -d= -f2-)"
    [ -n "$valor" ] || { echo "!! Falta $clave en $CLAVES_PRODUCCION." >&2; exit 1; }
    fijar "$clave" "$valor"
  done
  unset valor clave
fi
DUENO="$(leer ORACLE_SCHEMA_OWNER)"; DUENO="${DUENO:-INVENTARIO}"
SERVICIO="$(leer ORACLE_SERVICE_NAME)"; SERVICIO="${SERVICIO:-XEPDB1}"

# El compose de producción fija el nombre de sus volúmenes: sin esto, esta instalación abriría los de producción.
{
  echo "volumes:"
  for v in oracle_data caddy_data caddy_config adjuntos_data minio_data ha_estado replica_estado replica_vacia; do
    printf '  %s:\n    name: %s_%s\n    external: false\n' "$v" "$PROYECTO" "$v"
  done
} > "$AISLADO_DIR/aislado.yml"
export IMAGEN_PHP=inventario-php:e2e IMAGEN_FRONTEND=inventario-frontend:e2e API_COPIAS=1
stack=(docker compose -p "$PROYECTO" --project-directory "$DEPLOY" --env-file "$AISLADO_DIR/deploy/.env" --env-file "$AISLADO_DIR/deploy/.env.php"
  -f "$DEPLOY/docker-compose.yml" -f "$AISLADO_DIR/aislado.yml")
if ! configuracion="$("${stack[@]}" config 2>&1)" || grep -qE 'name: inventario_|external: true' <<<"$configuracion"; then
  echo "!! La instalación aislada usaría volúmenes o redes de producción: no se sigue." >&2
  exit 1
fi
unset configuracion

construir_imagenes() {
  for img in caddy redis rclone agente; do
    docker build -q -f "$RAIZ/docker/servicios.Dockerfile" --target "$img" -t "inventario-$img:latest" "$RAIZ/docker" >/dev/null || return 1
  done
  docker build -q -t inventario-oracle:latest "$DEPLOY/oracle" >/dev/null || return 1
  docker build -q "${secreto[@]}" -f "$RAIZ/docker/Dockerfile" --target prod -t "$IMAGEN_PHP" "$RAIZ" >/dev/null \
    && docker build -q --build-arg VITE_API_URL=/api/v1 --build-arg VITE_SESSION_IDLE_TIMEOUT_MINUTES=120 \
      -t "$IMAGEN_FRONTEND" "${FRONTEND_CONTEXT:-$RAIZ/../frontend}" >/dev/null
}

abrir_ventana() {
  echo "==> Instalación aislada con el código actual (producción sigue atendiendo)…"
  construir_imagenes || { echo "!! No se pudieron construir las imágenes." >&2; return 1; }
  if [ "${REUSAR:-}" = SI ]; then
    echo "==> Se reutiliza la base aislada que haya quedado (REUSAR=SI): puede traer datos de corridas anteriores."
  else
    "${stack[@]}" --profile '*' down -v --remove-orphans >/dev/null 2>&1 || true
  fi
  fase=abierta
  "${stack[@]}" up -d --no-build --wait --wait-timeout 600 oracle mercure frontend >/dev/null 2>&1 \
    || { "${stack[@]}" logs --tail 20 oracle >&2; echo "!! La base aislada no quedó lista." >&2; return 1; }
  if [ -n "${RESPALDO:-}" ] && [ "${REUSAR:-}" != SI ]; then
    [[ "$(basename "$RESPALDO")" =~ ^inventario_[0-9_]+\.dmp$ ]] && [ -r "$RESPALDO" ] \
      || { echo "!! RESPALDO debe ser un inventario_AAAAMMDD_HHMMSS.dmp legible." >&2; return 1; }
    echo "==> Restaurando la copia de producción $(basename "$RESPALDO")…"
    install -m 0644 "$RESPALDO" "$AISLADO_DIR/respaldos/oracle/"
    "${stack[@]}" run --rm --no-deps -T --entrypoint /bin/bash -e CONFIRMAR=SI backup_db /backup/restaurar_db.sh "$(basename "$RESPALDO")" \
      > "$AISLADO_DIR/restauracion.log" 2>&1 || { tail -20 "$AISLADO_DIR/restauracion.log" >&2; echo "!! La restauración falló." >&2; return 1; }
    rm -f "$AISLADO_DIR/respaldos/oracle/$(basename "$RESPALDO")"
  fi
  "${stack[@]}" run --rm --no-deps migrador > "$AISLADO_DIR/migrador.log" 2>&1 \
    || { tail -20 "$AISLADO_DIR/migrador.log" >&2; echo "!! El migrador falló." >&2; return 1; }
  echo "==> Base migrada${REUSAR:+ (reutilizada)}${RESPALDO:+ (copia de producción)}."
}

cerrar_ventana() {
  fase=restaurada
  [ "${MANTENER:-}" = SI ] && { echo "==> La instalación aislada queda en pie (MANTENER=SI)."; return 0; }
  "${stack[@]}" --profile '*' down -v --remove-orphans >/dev/null 2>&1
  docker image rm "$IMAGEN_PHP" "$IMAGEN_FRONTEND" >/dev/null 2>&1 || true
  rm -rf "$AISLADO_DIR"
  echo "==> Instalación aislada borrada."
}
