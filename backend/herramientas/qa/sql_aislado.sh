#!/usr/bin/env bash
# Consulta SQL en la instalación AISLADA de pruebas (la que levanta `AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh`).
# Nunca toca producción: usa el contenedor inventario-aislado-oracle-1 y las claves de api/var/qa/aislado/deploy/.env.
#
#   bash herramientas/qa/sql_aislado.sh "SELECT COUNT(*) FROM \"INV_ACTIVO\";"          # como dueño (INVENTARIO), sin VPD
#   COMO=APP bash herramientas/qa/sql_aislado.sh "EXEC INVENTARIO.INV_CTX.fijar_usuario('<USU_Usuario hex>')
#   SELECT COUNT(*) FROM INVENTARIO.\"INV_ACTIVO\";"                                  # como la aplicación, con VPD
#
# Ojo: «MAN_Mantenimiento», «ACT_Activo» y otros identificadores ya son texto hexadecimal (CHAR(32)): no se les aplica RAWTOHEX.
set -eu
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.." || exit 1
E=api/var/qa/aislado/deploy/.env
[ -f "$E" ] || { echo "No hay instalación aislada ($E). Levántela con AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh" >&2; exit 1; }
if [ "${COMO:-DUENO}" = APP ]; then
  USUARIO=INVENTARIO_APP; PW=$(grep -E '^ORACLE_APP_PASSWORD=' "$E" | cut -d= -f2-)
else
  USUARIO=INVENTARIO; PW=$(grep -E '^ORACLE_OWNER_PASSWORD=' "$E" | cut -d= -f2-)
fi
printf 'set pagesize 200 linesize 250 feedback on\n%s\nexit\n' "$1" \
  | docker exec -i inventario-aislado-oracle-1 sqlplus -s "$USUARIO/\"$PW\"@//localhost:1521/XEPDB1"
