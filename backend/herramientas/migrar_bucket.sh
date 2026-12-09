#!/usr/bin/env bash
# Migra los adjuntos de producción a otro bucket de MinIO sin perder ninguno (docs/MANUAL_OPERACION.md).
#
#   CONFIRMAR=SI OPERADOR="<quién>" bash herramientas/migrar_bucket.sh <bucket-nuevo>
#
# 1. Respaldo verificado de la base.
# 2. Detiene la API, el worker y el espejo de MinIO: nadie sube ni borra adjuntos durante la copia.
# 3. deploy/.env: S3_BUCKET=<nuevo> y S3_BUCKET_ANTERIOR=<actual> (copia previa del archivo al lado).
# 4. minio_init crea el bucket nuevo (privado, versionado, cifrado) y da a la API solo lectura sobre el anterior.
# 5. Copia los objetos con `mc mirror --preserve`.
# 6. app:adjuntos:cambiar-bucket compara el SHA-256 de cada archivo copiado y, si todos coinciden, apunta los
#    registros al bucket nuevo en una transacción auditada.
# 7. Levanta los servicios y corre la prueba de humo.
#
# Si algo falla antes del paso 6, todo vuelve solo como estaba (.env y política de MinIO); los registros no
# se tocaron. El bucket anterior queda intacto y de solo lectura: se borra a mano cuando ya no haga falta.
set -euo pipefail
export MSYS_NO_PATHCONV=1
AQUI="$(cd "$(dirname "$0")" && pwd)"
RAIZ="$(cd "$AQUI/.." && (pwd -W 2>/dev/null || pwd))"
DEPLOY="$RAIZ/deploy"
ENV="$DEPLOY/.env"
stack=(docker compose -p inventario --project-directory "$DEPLOY" --env-file "$DEPLOY/.env" --env-file "$DEPLOY/.env.php"
  -f "$DEPLOY/docker-compose.yml")

NUEVO="${1:-}"
[ "${CONFIRMAR:-}" = "SI" ] || { echo "Toca producción: confirme con CONFIRMAR=SI." >&2; exit 2; }
[ "${#OPERADOR}" -ge 3 ] 2>/dev/null || { echo "Indique quién lo ejecuta en OPERADOR (queda en la auditoría)." >&2; exit 2; }
[[ "$NUEVO" =~ ^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$ ]] || { echo "Nombre de bucket inválido: minúsculas, números, punto y guion (3 a 63)." >&2; exit 2; }
ACTUAL="$(sed -n 's/^S3_BUCKET=//p' "$ENV" | tail -1 | tr -d '"'"'"'\r')"
[ -n "$ACTUAL" ] || { echo "deploy/.env no tiene S3_BUCKET." >&2; exit 1; }
[ "$ACTUAL" != "$NUEVO" ] || { echo "Los adjuntos ya están en $NUEVO." >&2; exit 2; }
if ps -ef 2>/dev/null | grep -v grep | grep -q -E 'e2e\.sh|pruebas_produccion\.sh|restaurar_db\.sh'; then
  echo "Hay una prueba o una restauración en curso: espere a que termine." >&2; exit 1
fi

echo "Migración de adjuntos: $ACTUAL -> $NUEVO (operador: $OPERADOR)"
bash "$AQUI/desplegar.sh" respaldar

copia="$ENV.antes-bucket-$(date +%Y%m%d_%H%M%S)"
cp -p "$ENV" "$copia"
revertir() {
  echo "Falló: se vuelve a $ACTUAL (los registros no cambiaron)." >&2
  cp -p "$copia" "$ENV"
  "${stack[@]}" run --rm minio_init >/dev/null 2>&1 || echo "Revise la política de MinIO: minio_init no corrió." >&2
  "${stack[@]}" up -d --no-build --wait api_php worker_php backup_minio ha_agente || true
}
trap revertir ERR

# El agente de alta disponibilidad levantaría la API de nuevo en un minuto: se detiene con ella.
"${stack[@]}" stop ha_agente api_php worker_php backup_minio

# deploy/.env: bucket nuevo y el anterior de solo lectura (sin imprimir el archivo: tiene secretos).
sed -i "s|^S3_BUCKET=.*|S3_BUCKET=$NUEVO|" "$ENV"
if grep -q '^S3_BUCKET_ANTERIOR=' "$ENV"; then
  sed -i "s|^S3_BUCKET_ANTERIOR=.*|S3_BUCKET_ANTERIOR=$ACTUAL|" "$ENV"
else
  printf '# Bucket anterior a la migración del %s: la API solo lo lee (respaldos viejos de la base).\nS3_BUCKET_ANTERIOR=%s\n' "$(date +%F)" "$ACTUAL" >> "$ENV"
fi

"${stack[@]}" run --rm minio_init
"${stack[@]}" run --rm --no-deps -e ORIGEN="$ACTUAL" -e DESTINO="$NUEVO" --entrypoint /bin/sh minio_init -c '
  set -e
  mc alias set local http://minio:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null
  mc mirror --preserve --overwrite "local/$ORIGEN" "local/$DESTINO"
  echo "Origen:";  mc du "local/$ORIGEN"
  echo "Destino:"; mc du "local/$DESTINO"'

"${stack[@]}" run --rm --no-deps api_php php bin/console app:adjuntos:cambiar-bucket \
  --desde="$ACTUAL" --aplicar --operador="$OPERADOR"
trap - ERR

"${stack[@]}" up -d --no-build --wait api_php worker_php backup_minio ha_agente
bash "$AQUI/desplegar.sh" estado
echo "Listo: los adjuntos están en $NUEVO. $ACTUAL queda intacto y de solo lectura; copia de deploy/.env: $(basename "$copia")."
