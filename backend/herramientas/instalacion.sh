#!/usr/bin/env bash
# Red, verificación previa, respaldos para llevar y consulta de MinIO (docs/INSTALACION_CLIENTE.md).
#
#   bash herramientas/instalacion.sh verificar              # todo lo que hace fallar el arranque, antes de levantar
#                                                           # (desplegar.sh lo corre solo y no sigue si hay errores)
#   bash herramientas/instalacion.sh sitio <nombre> [<otro nombre o IP>…]
#                                                           # nombres por los que se entra: DOMAIN, CORS, enlaces y
#                                                           # certificado, coherentes de una vez
#   bash herramientas/instalacion.sh red                    # entra por cada nombre como lo haría un equipo de la red
#   bash herramientas/instalacion.sh certificado [archivo]  # raíz de la CA privada, para instalar en los equipos
#   bash herramientas/instalacion.sh exportar <carpeta>     # respaldo verificado de la base + adjuntos, para llevar
#   bash herramientas/instalacion.sh restaurar-adjuntos     # vuelve a subir los adjuntos desde BACKUP_DIR/minio
#   bash herramientas/instalacion.sh minio ver [ruta]       # adjuntos en MinIO, solo lectura (tamaño y archivos)
#   bash herramientas/instalacion.sh minio descargar <ruta> <carpeta>   # copia de adjuntos, solo lectura
#   CONFIRMAR=SI bash herramientas/instalacion.sh minio consola   # consola web con la cuenta raíz (soporte), 60 min
#   bash herramientas/instalacion.sh minio cerrar
#
# No imprime secretos.
set -euo pipefail
export MSYS_NO_PATHCONV=1
AQUI="$(cd "$(dirname "$0")" && pwd)"
RAIZ="$(cd "$AQUI/.." && (pwd -W 2>/dev/null || pwd))"
DEPLOY="$RAIZ/deploy"
ENV="$DEPLOY/.env"
stack=(docker compose -p inventario --project-directory "$DEPLOY" --env-file "$DEPLOY/.env" --env-file "$DEPLOY/.env.php"
  -f "$DEPLOY/docker-compose.yml")
EJEMPLO_DOMINIO="inventario.empresa.local"

# Solo quita las comillas que envuelven el valor: BACKEND_CORS_ORIGINS es JSON y conserva las suyas.
leer_env() {
  [ -f "$ENV" ] && sed -n "s/^$1=//p" "$ENV" | tail -1 | tr -d '\r' | sed -E "s/^\"(.*)\"\$/\\1/; s/^'(.*)'\$/\\1/" || true
}
fijar_env() {
  if grep -q "^$1=" "$ENV"; then sed -i "s|^$1=.*|$1=$2|" "$ENV"; else printf '%s=%s\n' "$1" "$2" >> "$ENV"; fi
}
nombres() { leer_env DOMAIN | tr ',' '\n' | tr -d ' \t' | grep . || true; }
es_ip() { [[ "$1" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]]; }
es_nombre() { [[ "$1" =~ ^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$ ]]; }
puerto_https() { local p; p="$(leer_env HTTPS_PORT)"; echo "${p:-443}"; }
sufijo_puerto() { [ "$(puerto_https)" = 443 ] && echo "" || echo ":$(puerto_https)"; }
en_windows() { command -v ipconfig >/dev/null 2>&1 || command -v ipconfig.exe >/dev/null 2>&1; }

# IPv4 de este equipo (sin 127.x).
ips_locales() {
  if en_windows; then ipconfig | grep -a 'IPv4' | sed 's/.*: *//'
  else hostname -I 2>/dev/null | tr ' ' '\n'
  fi | tr -d '\r ' | grep -E '^([0-9]{1,3}\.){3}[0-9]{1,3}$' | grep -v '^127\.' || true
}
# IPv4 a las que el DNS de este equipo resuelve un nombre.
resolver() {
  if command -v getent >/dev/null 2>&1; then
    getent ahostsv4 "$1" 2>/dev/null | awk '{print $1}' | sort -u
  else
    nslookup "$1" 2>/dev/null | awk 'f{print} /^(Name|Nombre):/{f=1}' | grep -oE '([0-9]{1,3}\.){3}[0-9]{1,3}' | sort -u
  fi || true
}

ERR=0; AV=0
ok() { echo "  [ok] $*"; }
aviso() { echo "  [!!] $*"; AV=$((AV + 1)); }
error() { echo "  [XX] $*"; ERR=$((ERR + 1)); }

verificar() {
  echo "Verificación previa:"
  docker info >/dev/null 2>&1 || { error "Docker no responde: arránquelo (en Windows, Docker Desktop)."; resumen; }
  docker compose version >/dev/null 2>&1 || error "Falta Docker Compose v2 (docker compose)."
  for f in .env .env.php; do [ -f "$DEPLOY/$f" ] || error "Falta deploy/$f: créelo con bash herramientas/generar_env.sh."; done
  [ "$ERR" = 0 ] || resumen

  # Secretos: sin ellos el compose no arranca.
  local faltan=() v
  for v in ORACLE_SYS_PASSWORD ORACLE_OWNER_PASSWORD ORACLE_APP_PASSWORD REDIS_PASSWORD MINIO_ROOT_USER MINIO_ROOT_PASSWORD \
           MINIO_APP_USER MINIO_APP_PASSWORD MINIO_KMS_SECRET_KEY SECRET_KEY HMAC_KEYS FIELD_ENCRYPTION_KEY MERCURE_JWT_SECRET; do
    [ -n "$(leer_env "$v")" ] || faltan+=("$v")
  done
  grep -qE '^APP_SECRET=.+' "$DEPLOY/.env.php" || faltan+=("APP_SECRET (deploy/.env.php)")
  if [ "${#faltan[@]}" -gt 0 ]; then error "Secretos vacíos: ${faltan[*]}."; else ok "Secretos completos."; fi

  # Nombres y su coherencia: un nombre fuera de CORS deja la pantalla de inicio sin poder entrar.
  local lista=() n cors base sni sufijo
  mapfile -t lista < <(nombres)
  sufijo="$(sufijo_puerto)"
  if [ "${#lista[@]}" = 0 ]; then
    error "DOMAIN está vacío: bash herramientas/instalacion.sh sitio <nombre> [<IP>]."
  else
    for n in "${lista[@]}"; do
      if [ "$n" = "$EJEMPLO_DOMINIO" ]; then error "DOMAIN sigue con el ejemplo ($n): bash herramientas/instalacion.sh sitio <nombre>."
      elif ! es_ip "$n" && ! es_nombre "$n"; then error "«$n» en DOMAIN no es un nombre ni una IP válidos."
      fi
    done
    cors="$(leer_env BACKEND_CORS_ORIGINS)"; base="$(leer_env FRONTEND_BASE_URL)"; sni="$(leer_env TLS_DEFAULT_SNI)"
    local incoherente=0 base_ok=0
    for n in "${lista[@]}"; do
      [[ "$cors" == *"\"https://$n$sufijo\""* ]] || { error "BACKEND_CORS_ORIGINS no incluye https://$n$sufijo: desde ese nombre no se podría iniciar sesión."; incoherente=1; }
      [ "$base" = "https://$n$sufijo" ] && base_ok=1
    done
    [ "$base_ok" = 1 ] || { error "FRONTEND_BASE_URL ($base) no es https:// con uno de los nombres de DOMAIN: los enlaces de los correos no abrirían."; incoherente=1; }
    printf '%s\n' "${lista[@]}" | grep -qxF "$sni" || { error "TLS_DEFAULT_SNI ($sni) no está en DOMAIN: quien entra por IP recibiría un certificado equivocado."; incoherente=1; }
    local ip_dominio
    ip_dominio="$(printf '%s\n' "${lista[@]}" | grep -E '^([0-9]{1,3}\.){3}[0-9]{1,3}$' || true)"
    if [ -n "$ip_dominio" ] && ! grep -qxF "$sni" <<<"$ip_dominio"; then
      aviso "Se entra por IP ($(echo $ip_dominio)) pero TLS_DEFAULT_SNI es $sni: por IP el navegador verá un certificado de otro nombre. Use instalacion.sh sitio."
    elif [ "$(grep -c . <<<"$ip_dominio")" -gt 1 ]; then
      aviso "Hay varias IP en DOMAIN: solo $sni recibe su certificado; por las demás el navegador avisará. Mejor un nombre en el DNS."
    fi
    [ "$incoherente" = 1 ] && echo "       Arréglelo de una vez: bash herramientas/instalacion.sh sitio ${lista[*]}"
    [ "$incoherente" = 0 ] && ok "Nombres coherentes: ${lista[*]}."
  fi

  local emisor; emisor="$(leer_env TLS_EMISOR)"
  case "${emisor:-internal}" in
    internal) ok "Certificado de la CA privada (instale su raíz en los equipos: instalacion.sh certificado)." ;;
    *@*) aviso "TLS_EMISOR=$emisor (Let's Encrypt): exige que los nombres estén en el DNS público y el puerto 80 abierto desde Internet. En una red interna use internal." ;;
    *) error "TLS_EMISOR debe ser internal o un correo." ;;
  esac

  # Red: cada IP debe ser de este equipo y cada nombre debe resolver a una de ellas.
  local locales; locales="$(ips_locales)"
  for n in "${lista[@]}"; do
    [ "$n" = localhost ] && continue
    if es_ip "$n"; then
      if grep -qxF "$n" <<<"$locales"; then ok "$n es una IP de este equipo."
      else aviso "$n no es una IP de este equipo (tiene: $(echo $locales)). Nadie entraría por ella: reserve la IP en el DHCP o corrija con instalacion.sh sitio."
      fi
    else
      local ips; ips="$(resolver "$n")"
      if [ -z "$ips" ]; then
        aviso "$n no resuelve en el DNS: cree el registro A hacia la IP de este equipo (LEEME.md, «Red y DNS»)."
      elif grep -qxF -f <(echo "$locales") <<<"$ips"; then ok "$n resuelve a este equipo ($(echo $ips))."
      else aviso "$n resuelve a $(echo $ips), que no es de este equipo (tiene: $(echo $locales)): corrija el registro DNS."
      fi
    fi
  done

  # Puertos: si otro programa (IIS, otro servidor web) los ocupa, Caddy no arranca.
  local p
  for p in "$(leer_env HTTP_PORT)" "$(puerto_https)"; do
    p="${p:-80}"
    if docker ps --filter name=^inventario-caddy-1$ --format '{{.Ports}}' | grep -q ":$p->"; then ok "Puerto $p: lo atiende este sistema."
    elif docker run --rm -p "$p:$p" --entrypoint true caddy:2-alpine >/dev/null 2>&1; then ok "Puerto $p libre."
    else error "El puerto $p está ocupado por otro programa: deténgalo o cambie HTTP_PORT/HTTPS_PORT en deploy/.env."
    fi
  done

  # Respaldos: sin su carpeta, el servicio de respaldos no arranca.
  local dir; dir="$(leer_env BACKUP_DIR)"
  if [ -z "$dir" ]; then error "BACKUP_DIR está vacío."
  elif [[ ! "$dir" =~ ^(/|[A-Za-z]:[/\\]) ]]; then error "BACKUP_DIR debe ser una ruta absoluta ($dir)."
  elif ! mkdir -p "$dir/oracle" "$dir/minio" 2>/dev/null || ! touch "$dir/.prueba" 2>/dev/null; then error "No se puede escribir en BACKUP_DIR ($dir)."
  else
    rm -f "$dir/.prueba"
    local libre; libre="$(df -Pk "$dir" | awk 'NR==2{print int($4/1048576)}')"
    if [ "${libre:-0}" -lt 20 ]; then aviso "BACKUP_DIR tiene ${libre} GB libres: los respaldos de 14 días pueden llenarlo."; else ok "BACKUP_DIR escribible (${libre} GB libres)."; fi
  fi
  if [[ ",$(leer_env COMPOSE_PROFILES)," == *",replica,"* ]] && [ -z "$(leer_env BACKUP_REPLICA_REMOTE)" ]; then
    local rep; rep="$(leer_env BACKUP_REPLICA_DIR)"
    if [ -z "$rep" ]; then error "COMPOSE_PROFILES=replica sin BACKUP_REPLICA_DIR."
    elif [ ! -d "$rep" ]; then error "BACKUP_REPLICA_DIR ($rep) no existe: conecte o monte ese disco (no se crea solo, para no copiar en el disco principal por error)."
    elif ! touch "$rep/.prueba" 2>/dev/null; then error "No se puede escribir en BACKUP_REPLICA_DIR ($rep)."
    else rm -f "$rep/.prueba"; ok "Réplica de respaldos en $rep."
    fi
  else
    aviso "Sin réplica de respaldos: si se daña este disco se pierden también los respaldos (COMPOSE_PROFILES=replica y BACKUP_REPLICA_DIR)."
  fi

  # Recursos y arranque automático.
  local mem cpu; read -r mem cpu < <(docker info --format '{{.MemTotal}} {{.NCPU}}')
  mem=$((mem / 1073741824))
  if [ "$mem" -lt 6 ]; then error "Docker tiene ${mem} GB de memoria: hacen falta al menos 8 (Oracle usa hasta 3)."
  elif [ "$mem" -lt 7 ]; then aviso "Docker tiene ${mem} GB de memoria: se recomiendan 8."
  else ok "Memoria para Docker: ${mem} GB, ${cpu} CPU."
  fi
  [ "$cpu" -ge 2 ] || error "Docker tiene $cpu CPU: hacen falta al menos 2."
  if en_windows; then
    local ajustes="${APPDATA:-}/Docker/settings-store.json"
    [ -f "$ajustes" ] || ajustes="${APPDATA:-}/Docker/settings.json"
    if grep -qiE '"AutoStart"[[:space:]]*:[[:space:]]*true' "$ajustes" 2>/dev/null; then ok "Docker Desktop arranca al iniciar sesión."
    else aviso "Docker Desktop no arranca solo: active Settings > General > Start Docker Desktop when you sign in, o tras un reinicio el sistema queda caído."
    fi
  elif command -v systemctl >/dev/null 2>&1; then
    [ "$(systemctl is-enabled docker 2>/dev/null)" = enabled ] && ok "Docker arranca con el servidor." \
      || aviso "Docker no arranca con el servidor: sudo systemctl enable docker."
  fi
  resumen
}

resumen() {
  echo "Resultado: $ERR error(es), $AV aviso(s)."
  [ "$ERR" = 0 ] || exit 1
}

sitio() {
  [ "$#" -ge 1 ] || { echo "Uso: $0 sitio <nombre principal> [<otro nombre o IP>…]" >&2; exit 2; }
  local n sufijo cors="" locales sni=""
  sufijo="$(sufijo_puerto)"
  for n in "$@"; do
    es_ip "$n" || es_nombre "$n" || { echo "«$n» no es un nombre ni una IP válidos." >&2; exit 2; }
    cors+="${cors:+,}\"https://$n$sufijo\""
    # Quien entra por IP no manda nombre: recibe el certificado de TLS_DEFAULT_SNI, así que va la (primera) IP.
    [ -z "$sni" ] && es_ip "$n" && sni="$n"
  done
  [ -f "$ENV" ] || { echo "Falta deploy/.env: bash herramientas/generar_env.sh." >&2; exit 1; }
  fijar_env DOMAIN "$(IFS=,; echo "$*")"
  fijar_env BACKEND_CORS_ORIGINS "[$cors]"
  fijar_env FRONTEND_BASE_URL "https://$1$sufijo"
  fijar_env TLS_DEFAULT_SNI "${sni:-$1}"
  echo "Sitio: https://$1$sufijo (también: ${*:2})"
  echo "  DOMAIN, BACKEND_CORS_ORIGINS, FRONTEND_BASE_URL y TLS_DEFAULT_SNI quedaron coherentes en deploy/.env."
  locales="$(ips_locales)"
  echo "  IP de este equipo: $(echo $locales). Cada nombre necesita su registro DNS A hacia la IP con la que va a quedar el servidor."
  echo "Siguiente: bash herramientas/desplegar.sh (verifica, aplica y prueba la red). Después, en Configuración, revise la «Dirección del sistema» de las etiquetas QR."
}

cert_valido() { # <nombre> <IP destino> <puerto> <raíz>
  local ca="$4" verif=(-verify_hostname "$1") sni=(-servername "$1")
  command -v cygpath >/dev/null 2>&1 && ca="$(cygpath -m "$4")"
  es_ip "$1" && { verif=(-verify_ip "$1"); sni=(); }
  echo | openssl s_client -connect "$2:$3" "${sni[@]}" -CAfile "$ca" "${verif[@]}" -verify_return_error 2>/dev/null \
    | grep -q 'Verify return code: 0 (ok)'
}

red() {
  echo "Prueba de red (como un equipo de la oficina):"
  local n destino codigo raiz p sufijo
  p="$(puerto_https)"; sufijo="$(sufijo_puerto)"
  raiz="$(mktemp)"; trap 'rm -f "$raiz"' RETURN
  docker exec inventario-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > "$raiz" 2>/dev/null || : > "$raiz"
  while read -r n; do
    [ -n "$n" ] || continue
    if es_ip "$n" || [ "$n" = localhost ]; then destino="$n"; [ "$n" = localhost ] && destino=127.0.0.1
    else destino="$(resolver "$n" | head -1)"
    fi
    if [ -z "$destino" ]; then aviso "$n: no resuelve en el DNS de este equipo; desde la red tampoco abriría."; continue; fi
    codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 --resolve "$n:$p:$destino" "https://$n$sufijo/health" -k || true)"
    if [ "$codigo" != 200 ]; then aviso "https://$n$sufijo/health por $destino respondió ${codigo:-nada}."; continue; fi
    if [ "$(leer_env TLS_EMISOR)" != internal ] && [ -n "$(leer_env TLS_EMISOR)" ]; then ok "https://$n$sufijo responde (por $destino)."; continue; fi
    # Certificado como lo ve un navegador que confía en la raíz: por nombre manda SNI; por IP no manda nada
    # y Caddy entrega el de TLS_DEFAULT_SNI, que debe ser esa IP.
    if [ ! -s "$raiz" ] || ! command -v openssl >/dev/null 2>&1; then
      ok "https://$n$sufijo responde por $destino (certificado sin validar aquí: falta openssl)."
    elif cert_valido "$n" "$destino" "$p" "$raiz"; then
      ok "https://$n$sufijo responde por $destino con un certificado válido para ese nombre."
    else
      aviso "https://$n$sufijo responde, pero el certificado no corresponde a «$n»: el navegador avisará.$(es_ip "$n" && echo " Por IP se entrega el de TLS_DEFAULT_SNI ($(leer_env TLS_DEFAULT_SNI)); use instalacion.sh sitio.")"
    fi
  done < <(nombres)
  echo "  Confirme desde otro equipo o un teléfono en la misma red: abrir $(leer_env FRONTEND_BASE_URL)/health debe mostrar «ok»."
  echo "  Si no abre allí pero sí aquí: el firewall del servidor bloquea el puerto $p o el equipo está en otra red/VLAN."
  [ "$ERR" = 0 ]
}

certificado() {
  local destino="${1:-$RAIZ/caddy-raiz.crt}"
  docker exec inventario-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > "$destino" \
    || { echo "Caddy no está en marcha: despliegue primero." >&2; exit 1; }
  echo "Raíz de la CA privada en $destino."
  command -v openssl >/dev/null 2>&1 && openssl x509 -in "$destino" -noout -fingerprint -sha256 | sed 's/^/  Huella: /'
  echo "  Instálela en los equipos (GPO: Entidades de certificación raíz de confianza; teléfonos: certificado de CA)."
}

exportar() {
  local carpeta="${1:-}" fecha dir dmp bucket destino
  [ -n "$carpeta" ] && [ -d "$carpeta" ] || { echo "Uso: $0 exportar <carpeta existente, por ejemplo un disco externo>" >&2; exit 2; }
  dir="$(leer_env BACKUP_DIR)"; bucket="$(leer_env S3_BUCKET)"; bucket="${bucket:-inventario-adjuntos}"
  fecha="$(date +%Y%m%d_%H%M%S)"; destino="$carpeta/inventario-respaldo-$fecha"
  dmp="$(bash "$AQUI/desplegar.sh" respaldar | tee /dev/stderr | sed -n 's/^Respaldo verificado: //p')"
  [ -n "$dmp" ] && [ -f "$dir/oracle/$dmp" ] || { echo "No se encontró el respaldo de la base en $dir/oracle." >&2; exit 1; }
  echo "Adjuntos: espejo al día…"
  "${stack[@]}" run --rm --no-deps --entrypoint /bin/sh backup_minio /backup/respaldo_minio.sh --una-vez | tail -1
  mkdir -p "$destino/base" "$destino/adjuntos"
  cp -p "$dir/oracle/$dmp" "$destino/base/"
  [ -f "$dir/oracle/${dmp%.dmp}.log" ] && cp -p "$dir/oracle/${dmp%.dmp}.log" "$destino/base/"
  [ -d "$dir/minio/$bucket" ] && cp -rp "$dir/minio/$bucket" "$destino/adjuntos/"
  cat > "$destino/LEEME.txt" <<EOF
Respaldo de Inventario TI del $fecha ($(leer_env IMAGEN_PHP | grep . || echo "instalación desde el código")).
  base/$dmp           base de datos completa (Data Pump, verificado)
  adjuntos/$bucket/   archivos adjuntos (cifrados por MinIO al volver a subirlos)
Para restaurar en este servidor o en uno nuevo con el MISMO deploy/.env y deploy/.env.php (sin sus claves
los datos cifrados no se leen):
  1. Copie base/$dmp a BACKUP_DIR/oracle/ y adjuntos/$bucket a BACKUP_DIR/minio/.
  2. CONFIRMAR=SI bash herramientas/desplegar.sh restaurar $dmp
  3. bash herramientas/instalacion.sh restaurar-adjuntos
EOF
  (cd "$destino" && find . -type f ! -name SHA256SUMS | sort | xargs sha256sum > SHA256SUMS)
  echo "Listo: $destino ($(du -sh "$destino" | cut -f1)). Guarde aparte deploy/.env y deploy/.env.php (gestor de contraseñas)."
}

restaurar_adjuntos() {
  "${stack[@]}" run --rm --no-deps --entrypoint /bin/sh backup_minio /backup/restaurar_minio.sh
}

# Usuario de solo lectura de MinIO (lo crea minio_init): ve y descarga, no sube ni borra.
asegurar_consulta() {
  if [ -z "$(leer_env MINIO_CONSULTA_USER)" ] || [ -z "$(leer_env MINIO_CONSULTA_PASSWORD)" ]; then
    fijar_env MINIO_CONSULTA_USER "consulta-$(tr -dc 'a-z0-9' </dev/urandom | head -c 8)"
    fijar_env MINIO_CONSULTA_PASSWORD "$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 32)"
    echo "Creado el usuario de consulta de MinIO en deploy/.env (MINIO_CONSULTA_USER / MINIO_CONSULTA_PASSWORD)."
    "${stack[@]}" run --rm minio_init | tail -1
  fi
}
# mc (la misma imagen fijada del compose) con el usuario de consulta, en la red interna.
mc_consulta() {
  local imagen; imagen="$(grep -oE 'pgsty/mc@sha256:[0-9a-f]+' "$DEPLOY/docker-compose.yml" | head -1)"
  docker run --rm --network inventario_internal -e U="$(leer_env MINIO_CONSULTA_USER)" -e P="$(leer_env MINIO_CONSULTA_PASSWORD)" \
    "$@" --entrypoint /bin/sh "$imagen" -c 'mc alias set c http://minio:9000 "$U" "$P" >/dev/null && eval "$ORDEN"'
}

minio() {
  local nombre=inventario-consola-minio puerto bucket ruta destino
  bucket="$(leer_env S3_BUCKET)"; bucket="${bucket:-inventario-adjuntos}"
  case "${1:-ver}" in
    ver)
      # Los adjuntos se guardan como <tipo>/<dueño>/<nombre almacenado>, por ejemplo activos/LAP00013/…
      asegurar_consulta
      ruta="${2:-$bucket}"
      echo "MinIO (solo lectura): $ruta"
      mc_consulta -e ORDEN="mc du c/$ruta; mc ls --recursive c/$ruta | tail -n 50" ;;
    descargar)
      ruta="${2:-}"; destino="${3:-}"
      [ -n "$ruta" ] && [ -d "$destino" ] || { echo "Uso: $0 minio descargar <bucket>/<carpeta o archivo> <carpeta existente>" >&2; exit 2; }
      asegurar_consulta
      destino="$(cd "$destino" && (pwd -W 2>/dev/null || pwd))"
      mc_consulta -v "$destino:/destino" -e ORDEN="mc cp --recursive c/$ruta /destino/"
      echo "Descargado en $destino. Son archivos de la empresa sin cifrar: guárdelos con el mismo cuidado que el sistema." ;;
    consola)
      # Consola web de MinIO con la cuenta raíz (control total): solo en este servidor y por 60 minutos.
      [ "${CONFIRMAR:-}" = SI ] || { echo "La consola entra con la cuenta raíz de MinIO: puede borrar adjuntos sin pasar por el sistema ni su auditoría. Es para soporte. Confirme con CONFIRMAR=SI." >&2; exit 2; }
      puerto="$(leer_env MINIO_CONSOLA_PUERTO)"; puerto="${puerto:-9001}"
      docker rm -f "$nombre" >/dev/null 2>&1 || true
      docker run -d --rm --name "$nombre" --network inventario_salida -p "127.0.0.1:$puerto:9001" \
        --security-opt no-new-privileges:true --cap-drop ALL --entrypoint timeout caddy:2-alpine 3600 \
        caddy reverse-proxy --from :9001 --to minio:9001 >/dev/null
      docker network connect inventario_internal "$nombre"
      echo "Consola de MinIO por 60 minutos, solo en este servidor: http://localhost:$puerto"
      echo "  Desde otro equipo: ssh -L $puerto:127.0.0.1:$puerto <usuario>@<servidor>, y abra http://localhost:$puerto"
      echo "  Cuenta: MINIO_ROOT_USER / MINIO_ROOT_PASSWORD de deploy/.env. Cerrar antes: bash herramientas/instalacion.sh minio cerrar" ;;
    cerrar)
      docker rm -f "$nombre" >/dev/null 2>&1 || true; echo "Consola de MinIO cerrada." ;;
    *) echo "Uso: $0 minio [ver [ruta] | descargar <ruta> <carpeta> | consola | cerrar]" >&2; exit 2 ;;
  esac
}

case "${1:-}" in
  verificar) verificar ;;
  sitio) shift; sitio "$@" ;;
  red) red ;;
  certificado) certificado "${2:-}" ;;
  exportar) exportar "${2:-}" ;;
  restaurar-adjuntos) restaurar_adjuntos ;;
  minio) shift; minio "$@" ;;
  *) sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2 ;;
esac
