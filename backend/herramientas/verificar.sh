#!/usr/bin/env bash
# Verificación rápida del backend, sin base de datos (segundos a pocos minutos):
#   1. lista de capas (architecture-baseline: negocio sin HTTP ni SQL, dominio puro),
#   2. PHPStan nivel 8,
#   3. pruebas unitarias,
#   4. contenedor de servicios de Symfony (lint:container).
# Uso, desde backend/:  bash herramientas/verificar.sh [líneas de PHPStan a mostrar, 40 por omisión]
# Termina con error si PHPStan, una prueba o el contenedor fallan.
# Funciona en Linux y en Git Bash de Windows. No usa la red (--network none).
set -u
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.." || exit 1
docker image inspect inventario-php-dev >/dev/null 2>&1 \
  || docker build -q -f docker/Dockerfile --target dev -t inventario-php-dev . >/dev/null
cd api || exit 1
# En Git Bash, Docker Desktop necesita la ruta de Windows; en Linux basta pwd.
RAIZ=$(pwd -W 2>/dev/null || pwd)
R=(docker run --rm --user root --network none -v "$RAIZ:/repo/api" -w /repo/api --entrypoint php inventario-php-dev)
fallo=0
"${R[@]}" tests/Unit/architecture-baseline.php --write
"${R[@]}" -d memory_limit=2G vendor/bin/phpstan analyse --no-progress 2>&1 \
  | grep -vE "^\s*$|Note:|Learn more|efined-property|^ -+" | tail -"${1:-40}"
[ "${PIPESTATUS[0]}" -eq 0 ] || fallo=1
salida="$("${R[@]}" vendor/bin/phpunit --colors=never tests/Unit 2>&1)" || { fallo=1; printf '%s\n' "$salida" | sed -n '/^There w/,$p'; }
printf '%s\n' "$salida" | tail -3
docker run --rm --user root --network none -e APP_SECRET=x -v "$RAIZ:/repo/api" -w /repo/api --entrypoint php inventario-php-dev \
  bin/console lint:container --env=test 2>&1 | grep -E "OK|rror|Cannot|Invalid" | head -4
[ "${PIPESTATUS[0]}" -eq 0 ] || fallo=1
exit "$fallo"
