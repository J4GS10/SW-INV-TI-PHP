#!/usr/bin/env bash
# Instalación, red, verificación previa, respaldos, recuperación y consulta de MinIO (docs/INSTALACION_CLIENTE.md).
#
#   bash herramientas/instalacion.sh instalar [<nombre DNS>]   # instalación guiada de punta a punta (pocas preguntas)
#   bash herramientas/instalacion.sh clave-recuperacion     # clave con la que se recupera todo en un servidor nuevo
#   bash herramientas/instalacion.sh recuperar <carpeta de respaldos> [<nombre>…]
#                                                           # servidor nuevo: configuración, base y adjuntos del respaldo
#   bash herramientas/instalacion.sh mantener               # estado, respaldos al día e imágenes viejas (no toca datos)
#   bash herramientas/instalacion.sh verificar             # todo lo que hace fallar el arranque, antes de levantar
#                                                           # (desplegar.sh lo corre solo y no sigue si hay errores)
#   bash herramientas/instalacion.sh sitio <nombre> [<otro nombre o IP>…]
#                                                           # nombres por los que se entra: DOMAIN, CORS, enlaces y
#                                                           # certificado, coherentes de una vez
#   bash herramientas/instalacion.sh red                    # entra por cada nombre como lo haría un equipo de la red
#   bash herramientas/instalacion.sh certificado [archivo]  # raíz de la CA privada, para instalar en los equipos
#   bash herramientas/instalacion.sh hoja-entrega           # hoja para el cliente: dirección, certificado y pendientes, sin contraseñas
#   bash herramientas/instalacion.sh exportar <carpeta>     # respaldo verificado de la base + adjuntos, para llevar
#   bash herramientas/instalacion.sh restaurar-adjuntos     # vuelve a subir los adjuntos desde BACKUP_DIR/minio
#   bash herramientas/instalacion.sh minio ver [ruta]       # adjuntos en MinIO, solo lectura (tamaño y archivos)
#   bash herramientas/instalacion.sh minio descargar <ruta> <carpeta>   # copia de adjuntos, solo lectura
#   CONFIRMAR=SI bash herramientas/instalacion.sh minio consola   # consola web con la cuenta raíz (soporte), 60 min
#   bash herramientas/instalacion.sh minio cerrar
#   bash herramientas/instalacion.sh oracle consulta  # Oracle para SQL Developer o DBeaver con la cuenta de consulta, 60 min
#   bash herramientas/instalacion.sh oracle cerrar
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
  local v; v="$(printf '%s' "$2" | sed 's/[\\|&]/\\&/g')"  # «Pérez & Hijos»: & y | no se toman como sed
  if grep -q "^$1=" "$ENV"; then sed -i "s|^$1=.*|$1=$v|" "$ENV"; else printf '%s=%s\n' "$1" "$2" >> "$ENV"; fi
}
# Ruta que entienden los programas nativos de Windows (openssl de Git) y los de Linux.
# Caracteres aleatorios de <alfabeto> sin tuberías (ver generar_env.sh).
aleatorio() { local s; s="$(LC_ALL=C tr -dc "$1" < <(head -c 4096 /dev/urandom))"; printf '%s' "${s:0:$2}"; }
nativa() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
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

# ¿El administrador del sistema definió un destino de red para los respaldos? (volumen replica_estado)
destino_de_red() { docker exec inventario-backup_replica-1 test -f /estado/destino >/dev/null 2>&1; }

verificar() {
  echo "Verificación previa:"
  docker info >/dev/null 2>&1 || { error "Docker no responde: arránquelo (en Windows, Docker Desktop)."; resumen; }
  docker compose version >/dev/null 2>&1 || error "Falta Docker Compose v2 (docker compose)."
  for f in .env .env.php; do [ -f "$DEPLOY/$f" ] || error "Falta deploy/$f: créelo con bash herramientas/generar_env.sh."; done
  [ "$ERR" = 0 ] || resumen
  # Editado con el Bloc de notas, el archivo puede quedar con fin de línea de Windows (CRLF): compose leería
  # cada valor con un \r al final (claves que no coinciden). Se corrige aquí; el contenido no cambia.
  for f in .env .env.php; do
    if grep -q $'\r' "$DEPLOY/$f"; then sed -i 's/\r$//' "$DEPLOY/$f" && ok "deploy/$f tenía fin de línea de Windows: corregido."; fi
  done

  # Secretos: sin ellos el compose no arranca.
  local faltan=() v
  for v in ORACLE_SYS_PASSWORD ORACLE_OWNER_PASSWORD ORACLE_APP_PASSWORD REDIS_PASSWORD MINIO_ROOT_USER MINIO_ROOT_PASSWORD \
           MINIO_APP_USER MINIO_APP_PASSWORD MINIO_KMS_SECRET_KEY SECRET_KEY HMAC_KEYS FIELD_ENCRYPTION_KEY MERCURE_JWT_SECRET; do
    [ -n "$(leer_env "$v")" ] || faltan+=("$v")
  done
  grep -qE '^APP_SECRET=.+' "$DEPLOY/.env.php" || faltan+=("APP_SECRET (deploy/.env.php)")
  if [ "${#faltan[@]}" -gt 0 ]; then error "Secretos vacíos: ${faltan[*]}."; else ok "Secretos completos."; fi
  # Clave del cifrado de la réplica de respaldos: las instalaciones anteriores a ella no la tienen. Se crea
  # aquí (y viaja en la configuración cifrada con la clave de recuperación, que el despliegue vuelve a guardar).
  if [ -z "$(leer_env BACKUP_REPLICA_CRYPT_PASSWORD)" ]; then
    fijar_env BACKUP_REPLICA_CRYPT_PASSWORD "$(aleatorio 'A-Za-z0-9' 40)"
    ok "Creada la clave de cifrado de la réplica de respaldos (BACKUP_REPLICA_CRYPT_PASSWORD)."
  fi

  # Nombres y su coherencia: un nombre fuera de CORS deja la pantalla de inicio sin poder entrar.
  local lista=() n cors base sni sufijo
  mapfile -t lista < <(nombres)
  sufijo="$(sufijo_puerto)"
  if grep -q ',[^ ]' <<<"$(leer_env DOMAIN)"; then
    error "DOMAIN lleva una coma sin espacio ($(leer_env DOMAIN)): Caddy no arrancaría. Sepárelos con «, » o use instalacion.sh sitio."
  fi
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
    grep -qxF "$sni" < <(printf '%s\n' "${lista[@]}") || { error "TLS_DEFAULT_SNI ($sni) no está en DOMAIN: quien entra por IP recibiría un certificado equivocado."; incoherente=1; }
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
    if grep -q ":$p->" < <(docker ps --filter name=^inventario-caddy-1$ --format '{{.Ports}}'); then ok "Puerto $p: lo atiende este sistema."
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
    # Una carpeta sin su perfil no se usa, pero Docker la montaría (y la crearía en el disco principal).
    [ -z "$(leer_env BACKUP_REPLICA_DIR)" ] || fijar_env BACKUP_REPLICA_DIR ""
    if destino_de_red; then ok "Réplica de respaldos en el destino de red definido en «Estado del sistema»."
    elif [ -n "$(leer_env BACKUP_REPLICA_REMOTE)" ]; then ok "Réplica de respaldos en un remoto de rclone."
    else aviso "Sin réplica de respaldos: si se daña este disco se pierden también los respaldos. Defínala en «Estado del sistema» (red) o con REPLICA=<carpeta> bash herramientas/instalacion.sh instalar (otro disco)."
    fi
  fi
  # Recuperación en otro servidor: los respaldos sin las claves de deploy/.env no sirven.
  if ! command -v openssl >/dev/null 2>&1; then
    aviso "Falta openssl: sin él no se guarda la configuración cifrada con los respaldos (sudo apt install openssl)."
  elif [ -f "$DEPLOY/recuperacion.pub" ]; then
    ok "Clave de recuperación configurada: la configuración viaja cifrada con cada respaldo."
  else
    aviso "Sin clave de recuperación: si el servidor se pierde, los respaldos no bastan. bash herramientas/instalacion.sh clave-recuperacion"
  fi
  # Puerto 80: solo redirige a https (308); nada viaja por él. Cerrado, quien escriba el nombre sin https:// no entra.
  if [ "$(leer_env HTTP_ESCUCHA)" = 127.0.0.1 ]; then
    if [[ "$(leer_env TLS_EMISOR)" == *@* ]]; then aviso "Puerto 80 cerrado a la red con Let's Encrypt: la renovación puede fallar."
    else ok "Puerto 80 cerrado a la red: se entra solo con https://."
    fi
  fi

  # Recursos y arranque automático.
  local mem cpu; read -r mem cpu < <(docker info --format '{{.MemTotal}} {{.NCPU}}')
  mem=$((mem / 1073741824))
  if [ "$mem" -lt 6 ]; then error "Docker tiene ${mem} GB de memoria: hacen falta al menos 8 (Oracle usa hasta 3)."
  elif [ "$mem" -lt 7 ]; then aviso "Docker tiene ${mem} GB de memoria: se recomiendan 8."
  else ok "Memoria para Docker: ${mem} GB, ${cpu} CPU."
  fi
  [ "$cpu" -ge 2 ] || error "Docker tiene $cpu CPU: hacen falta al menos 2."
  # Disco de Docker (volúmenes de Oracle y MinIO, imágenes): en Windows es el disco virtual de WSL2, distinto
  # de BACKUP_DIR. Lleno, Oracle se detiene y no entra nadie.
  local disco; disco="$(docker run --rm --network none --entrypoint df caddy:2-alpine -Pk / 2>/dev/null | awk 'NR==2{print int($4/1048576)}')"
  if [ -z "$disco" ]; then aviso "No se pudo medir el espacio libre del disco de Docker."
  elif [ "$disco" -lt 10 ]; then error "El disco de Docker tiene ${disco} GB libres: Oracle se detendría al llenarse. Libere espacio (docker image prune) o amplíelo."
  elif [ "$disco" -lt 25 ]; then aviso "El disco de Docker tiene ${disco} GB libres: se recomiendan 25 o más."
  else ok "Disco de Docker: ${disco} GB libres."
  fi
  # Hora: el MFA (códigos de 30 s), las sesiones y los respaldos dependen de ella. Los contenedores usan el
  # reloj del motor de Docker (en Windows, la máquina virtual de WSL2, que se atrasa tras suspender el equipo).
  local hora_docker desfase
  hora_docker="$(docker run --rm --network none --entrypoint date caddy:2-alpine -u +%s 2>/dev/null || true)"
  if [[ "$hora_docker" =~ ^[0-9]+$ ]]; then
    desfase=$(( hora_docker - $(date -u +%s) )); desfase=${desfase#-}
    if [ "$desfase" -gt 30 ]; then
      error "El reloj de Docker difiere ${desfase} s del de este equipo: los códigos MFA fallarían. En Windows: wsl --shutdown y vuelva a abrir Docker Desktop."
    else ok "Reloj de Docker en hora (diferencia ${desfase} s)."
    fi
  fi
  if command -v timedatectl >/dev/null 2>&1 && [ "$(timedatectl show -p NTPSynchronized --value 2>/dev/null)" = no ]; then
    aviso "El reloj del servidor no se sincroniza con un servidor de hora (NTP): sudo timedatectl set-ntp true."
  fi
  if en_windows; then
    local ajustes="${APPDATA:-}/Docker/settings-store.json"
    [ -f "$ajustes" ] || ajustes="${APPDATA:-}/Docker/settings.json"
    if grep -qiE '"AutoStart"[[:space:]]*:[[:space:]]*true' "$ajustes" 2>/dev/null; then ok "Docker Desktop arranca al iniciar sesión."
    else aviso "Docker Desktop no arranca solo: active Settings > General > Start Docker Desktop when you sign in, o tras un reinicio el sistema queda caído."
    fi
    echo "       Docker Desktop arranca solo cuando alguien inicia sesión en Windows. En un servidor, mejor Linux con Docker Engine (LEEME.md, «Servidor»)."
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
  # Caddy exige un espacio tras cada coma: «a,b» lo deja sin arrancar.
  local unidos; unidos="$(printf '%s, ' "$@")"
  fijar_env DOMAIN "${unidos%, }"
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
  grep -q 'Verify return code: 0 (ok)' < <(echo | openssl s_client -connect "$2:$3" "${sni[@]}" -CAfile "$ca" "${verif[@]}" -verify_return_error 2>/dev/null)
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
  # La huella es informativa: si no se puede calcular, la instalación no falla por eso.
  if command -v openssl >/dev/null 2>&1; then openssl x509 -in "$(nativa "$destino")" -noout -fingerprint -sha256 2>/dev/null | sed 's/^/  Huella: /' || true; fi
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
  # La misma forma que BACKUP_DIR y su réplica: recuperar acepta cualquiera de las tres.
  guardar_config || true
  mkdir -p "$destino/oracle" "$destino/minio"
  cp -p "$dir/oracle/$dmp" "$destino/oracle/"
  [ -f "$dir/oracle/${dmp%.dmp}.log" ] && cp -p "$dir/oracle/${dmp%.dmp}.log" "$destino/oracle/"
  [ -d "$dir/minio/$bucket" ] && cp -Rp "$dir/minio/$bucket" "$destino/minio/"
  [ -d "$dir/configuracion" ] && cp -Rp "$dir/configuracion" "$destino/"
  cat > "$destino/LEEME.txt" <<EOF
Respaldo de Inventario TI del $fecha ($(leer_env IMAGEN_PHP | grep . || echo "instalación desde el código")).
  oracle/$dmp         base de datos completa (Data Pump, verificado)
  minio/$bucket/      archivos adjuntos
  configuracion/      claves y certificados del sistema, cifrados con la clave de recuperación
Para recuperar en un servidor nuevo, con el paquete de la misma versión o una posterior:
  bash herramientas/instalacion.sh recuperar <esta carpeta>
(pide la clave de recuperación; sin ella y sin una copia de deploy/.env los datos cifrados no se leen).
EOF
  (cd "$destino" && find . -type f ! -name SHA256SUMS | sort | xargs sha256sum > SHA256SUMS)
  echo "Listo: $destino ($(du -sh "$destino" | cut -f1))."
  [ -f "$DEPLOY/recuperacion.pub" ] || echo "  [!!] Sin clave de recuperación: guarde aparte deploy/.env y deploy/.env.php, o cree la clave (instalacion.sh clave-recuperacion) y exporte de nuevo."
}

restaurar_adjuntos() {
  "${stack[@]}" run --rm --no-deps --entrypoint /bin/sh backup_minio /backup/restaurar_minio.sh
}

# Usuario de solo lectura de MinIO (lo crea minio_init): ve y descarga, no sube ni borra.
asegurar_consulta() {
  if [ -z "$(leer_env MINIO_CONSULTA_USER)" ] || [ -z "$(leer_env MINIO_CONSULTA_PASSWORD)" ]; then
    fijar_env MINIO_CONSULTA_USER "consulta-$(aleatorio 'a-z0-9' 8)"
    fijar_env MINIO_CONSULTA_PASSWORD "$(aleatorio 'A-Za-z0-9' 32)"
    echo "Creado el usuario de consulta de MinIO en deploy/.env (MINIO_CONSULTA_USER / MINIO_CONSULTA_PASSWORD)."
    "${stack[@]}" run --rm minio_init | tail -1
  fi
}
# rclone de esta versión. Al recuperar en un servidor nuevo todavía no está cargada: sale del paquete (o se construye).
imagen_rclone() {
  local v img
  v="$(tr -d ' \r\n' < "$RAIZ/VERSION" 2>/dev/null || true)"
  if [ -f "$RAIZ/docker/servicios.Dockerfile" ]; then
    img=inventario-rclone:latest
    docker image inspect "$img" >/dev/null 2>&1 || docker build -q -f "$RAIZ/docker/servicios.Dockerfile" --target rclone -t "$img" "$RAIZ/docker" >/dev/null
  elif [ -f "$RAIZ/imagenes/inventario-rclone-$v.tar" ]; then
    img="inventario-rclone:$v"
    docker image inspect "$img" >/dev/null 2>&1 || docker load -q -i "$RAIZ/imagenes/inventario-rclone-$v.tar" >/dev/null
  else
    img="$(leer_env REGISTRO)/inventario-rclone:$v"; docker pull -q "$img" >/dev/null
  fi && echo "$img"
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
        --security-opt no-new-privileges:true --cap-drop ALL --entrypoint timeout "$(leer_env IMAGEN_CADDY | grep . || echo inventario-caddy:latest)" 3600 \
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

# Oracle para consultas (SQL Developer, DBeaver) con la cuenta de consulta: solo SELECT, todas las sedes y
# sin secretos (App\Esquema\PermisosLectura). Un proxy TCP temporal en 127.0.0.1 durante 60 minutos; Oracle
# sigue sin puertos publicados y en su red sin salida. Desde otro equipo, por un túnel SSH.
oracle() {
  local nombre=inventario-consulta-oracle puerto usuario servicio
  case "${1:-consulta}" in
    consulta)
      usuario="$(leer_env ORACLE_READ_USER)"
      [ -n "$usuario" ] && [ -n "$(leer_env ORACLE_READ_PASSWORD)" ] \
        || { echo "Falta la cuenta de consulta: defina ORACLE_READ_USER y ORACLE_READ_PASSWORD en deploy/.env y despliegue (desplegar.sh la crea)." >&2; exit 1; }
      puerto="$(leer_env ORACLE_CONSULTA_PUERTO)"; puerto="${puerto:-1521}"
      servicio="$(leer_env ORACLE_SERVICE_NAME)"; servicio="${servicio:-XEPDB1}"
      docker rm -f "$nombre" >/dev/null 2>&1 || true
      # nginx (stream) como usuario sin privilegios; se conecta a la red interna antes de arrancar para resolver «oracle».
      docker create --rm --name "$nombre" --network inventario_salida -p "127.0.0.1:$puerto:1521" --user 101:101 \
        --security-opt no-new-privileges:true --cap-drop ALL --entrypoint sh nginx:1.30.7-alpine -c \
        "printf 'pid /tmp/nginx.pid;\nerror_log /dev/stderr warn;\nevents {}\nstream { server { listen 1521; proxy_pass oracle:1521; proxy_timeout 1h; } }\n' > /tmp/n.conf && exec timeout 3600 nginx -c /tmp/n.conf -g 'daemon off;'" >/dev/null
      docker network connect inventario_internal "$nombre"
      docker start "$nombre" >/dev/null
      echo "Oracle para consultas por 60 minutos, solo en este servidor: localhost:$puerto, servicio $servicio"
      echo "  Usuario: $usuario. Clave: ORACLE_READ_PASSWORD de deploy/.env. Ve todas las sedes, sin secretos (tablas con secretos: vistas LEC_*)."
      echo "  Desde otro equipo: ssh -L $puerto:127.0.0.1:$puerto <usuario>@<servidor>, y conecte a localhost:$puerto"
      echo "  Cerrar antes: bash herramientas/instalacion.sh oracle cerrar" ;;
    cerrar)
      docker rm -f "$nombre" >/dev/null 2>&1 || true; echo "Acceso de consulta a Oracle cerrado." ;;
    *) echo "Uso: $0 oracle [consulta | cerrar]" >&2; exit 2 ;;
  esac
}

# IPv4 con la que este equipo sale a la red (la de la puerta de enlace), no la de adaptadores virtuales.
ip_principal() {
  local ip=""
  if en_windows && command -v powershell.exe >/dev/null 2>&1; then
    ip="$(powershell.exe -NoProfile -Command "(Get-NetIPConfiguration | Where-Object { \$_.IPv4DefaultGateway -and \$_.NetAdapter.Status -eq 'Up' } | Select-Object -First 1).IPv4Address.IPAddress" 2>/dev/null | tr -d '\r ' | head -1 || true)"
  elif command -v ip >/dev/null 2>&1; then
    ip="$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -1 || true)"
  fi
  es_ip "$ip" || ip="$(ips_locales | head -1)"
  printf '%s' "$ip"
}

# Valor de la variable de entorno <variable> si la dieron; si no, se pregunta (con terminal) o va el valor por defecto.
preguntar() { # <variable> <pregunta> <por defecto>
  local r="${!1:-}"
  if [ -z "$r" ] && [ -t 0 ]; then read -r -p "  $2${3:+ [$3]}: " r </dev/tty || true; fi
  printf '%s' "${r:-$3}"
}

# Instalación de punta a punta: genera las claves, deja la dirección, los respaldos y la réplica coherentes,
# verifica, levanta, prueba la red y exporta el certificado. Se puede repetir: conserva lo que ya hay.
# Sin terminal (o para automatizar): IP, NOMBRE, EMPRESA, ZONA, CORREO, RESPALDOS, REPLICA, CLAVE_RECUPERACION.
instalar() {
  local ip nombre="" defecto v dir rep sitio_nombres=() temporal
  echo "Instalación de Inventario TI $(cat "$RAIZ/VERSION" 2>/dev/null | tr -d ' \r\n')"
  docker info >/dev/null 2>&1 || { echo "Docker no responde: instálelo y arránquelo (LEEME.md, «Servidor»)." >&2; exit 1; }
  [ -f "$ENV" ] || bash "$AQUI/generar_env.sh" >/dev/null
  echo "Enter acepta lo que está entre corchetes."

  ip="$(preguntar IP "IP fija del servidor (resérvela en el DHCP)" "$(ip_principal)")"
  es_ip "$ip" || { echo "«$ip» no es una IP." >&2; exit 2; }
  if [ "$#" -gt 0 ]; then sitio_nombres=("$@")
  else
    defecto="$(nombres | grep -vxF "$EJEMPLO_DOMINIO" | grep -vE '^([0-9]{1,3}\.){3}[0-9]{1,3}$|^localhost$' | head -1 || true)"
    nombre="$(preguntar NOMBRE "Nombre en el DNS, por ejemplo inventario.empresa.local (Enter sin nada: solo por IP)" "$defecto")"
    [ -n "$nombre" ] && sitio_nombres=("$nombre")
  fi
  # La IP siempre entra también: funciona aunque el DNS todavía no tenga el registro.
  grep -qxF "$ip" < <(printf '%s\n' "${sitio_nombres[@]}") || sitio_nombres+=("$ip")
  sitio "${sitio_nombres[@]}" >/dev/null

  v="$(leer_env COMPANY_NAME)"; [ "$v" = "Nombre de la empresa" ] && v=""
  v="$(preguntar EMPRESA "Nombre de la empresa" "$v")"; [ -n "$v" ] && fijar_env COMPANY_NAME "$v"
  fijar_env ORG_TIMEZONE "$(preguntar ZONA "Zona horaria" "$(leer_env ORG_TIMEZONE | grep . || echo America/Guatemala)")"
  fijar_env SUPER_ADMIN_EMAIL "$(preguntar CORREO "Correo del administrador" "$(leer_env SUPER_ADMIN_EMAIL)")"

  dir="$(leer_env BACKUP_DIR)"
  if [ -z "$dir" ] || { [ ! -d "$dir" ] && { [ "$dir" = /srv/inventario/respaldos ] || en_windows; }; }; then
    dir="$(dirname "$RAIZ")/inventario-respaldos"
  fi
  dir="$(nativa "$(preguntar RESPALDOS "Carpeta de respaldos en este servidor" "$dir")")"
  mkdir -p "$dir" || { echo "No se puede crear $dir." >&2; exit 1; }
  fijar_env BACKUP_DIR "$dir"

  rep="$(leer_env BACKUP_REPLICA_DIR)"; [ -d "$rep" ] || rep=""
  while :; do
    rep="$(preguntar REPLICA "Carpeta en OTRO disco conectado a este servidor para la copia de los respaldos (Enter sin nada: ninguna, o un destino de red desde la pantalla)" "$rep")"
    if [ -z "$rep" ]; then
      # La carpeta también se vacía: con un valor, el sistema creería que hay réplica y no avisaría del riesgo.
      fijar_env COMPOSE_PROFILES ""; fijar_env BACKUP_REPLICA_DIR ""
      destino_de_red || echo "  [!!] Sin réplica: si este disco se daña se pierden también los respaldos. Defínala al entrar, en «Estado del sistema» (SFTP, carpeta compartida o S3), o con REPLICA=<carpeta> bash herramientas/instalacion.sh instalar"
      break
    fi
    rep="$(nativa "$rep")"
    if [ -d "$rep" ] && touch "$rep/.prueba" 2>/dev/null; then
      rm -f "$rep/.prueba"; fijar_env BACKUP_REPLICA_DIR "$rep"; fijar_env COMPOSE_PROFILES replica; break
    fi
    echo "  «$rep» no existe o no se puede escribir: conecte o monte ese disco (no se crea solo)." >&2
    { [ -t 0 ] && [ -z "${REPLICA:-}" ]; } || exit 1
    rep=""
  done

  [ -f "$DEPLOY/recuperacion.pub" ] || clave_recuperacion

  bash "$AQUI/desplegar.sh"
  certificado "$RAIZ/certificado-raiz.crt" >/dev/null
  temporal="$("${stack[@]}" logs --no-log-prefix migrador 2>/dev/null | grep -o 'contraseña temporal [^ ]*' | tail -1 || true)"
  echo
  echo "Listo: $(leer_env FRONTEND_BASE_URL)"
  echo "  1. Instale en los equipos el certificado $RAIZ/certificado-raiz.crt (LEEME.md, «Certificado»)."
  echo "  2. Entre con el usuario $(leer_env SUPER_ADMIN_USERNAME)${temporal:+ y la $temporal (se pide cambiarla al entrar)}."
  echo "  3. Guarde la clave de recuperación fuera del servidor (gestor de contraseñas o sobre cerrado)."
  # Es un papel para el cliente: si no se puede escribir, la instalación no falla por eso.
  hoja_entrega || echo "  [!!] No se pudo escribir la hoja de entrega (bash herramientas/instalacion.sh hoja-entrega)."
  [ -z "$nombre$*" ] && echo "  Para entrar por nombre: cree el registro DNS hacia $ip y ejecute bash herramientas/instalacion.sh instalar <nombre>."
  return 0
}

html() { sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' -e 's/"/\&quot;/g'; }

# Hoja de entrega para quien recibe el sistema: se imprime o se guarda como PDF desde el navegador. Lleva la dirección,
# el certificado y lo que falta por hacer. Nunca contraseñas ni claves: solo dice dónde está cada una.
hoja_entrega() {
  local destino="$RAIZ/hoja-de-entrega.html" url otras huella="" copia cert="$RAIZ/certificado-raiz.crt" version usuario correo=""
  [ -f "$ENV" ] || { echo "Falta deploy/.env: instale primero (instalacion.sh instalar)." >&2; return 1; }
  [ -f "$cert" ] || certificado "$cert" >/dev/null
  url="$(leer_env FRONTEND_BASE_URL)"; version="$(cat "$RAIZ/VERSION" 2>/dev/null | tr -d ' \r\n' || true)"; usuario="$(leer_env SUPER_ADMIN_USERNAME)"
  otras="$(nombres | while read -r n; do n="https://$n$(sufijo_puerto)"; [ "$n" = "$url" ] || printf '%s ' "$n"; done)"
  if command -v openssl >/dev/null 2>&1; then huella="$(openssl x509 -in "$(nativa "$cert")" -noout -fingerprint -sha256 2>/dev/null | cut -d= -f2)"; fi
  if [[ ",$(leer_env COMPOSE_PROFILES)," == *",replica,"* ]]; then copia="En $(leer_env BACKUP_REPLICA_DIR)"
  elif destino_de_red; then copia="En el destino de red definido en «Estado del sistema»"
  elif [ -n "$(leer_env BACKUP_REPLICA_REMOTE)" ]; then copia="En un destino definido en el servidor"
  else copia="PENDIENTE: los respaldos están solo en este servidor"; fi
  [ -n "$(leer_env SMTP_HOST)" ] || correo='<li>Configure el correo en «Directorio y notificaciones» y envíe una prueba: sin correo no llegan los avisos ni la recuperación de contraseñas.</li>'
  case "$copia" in PENDIENTE*) correo+='<li>Defina la segunda copia de los respaldos en «Estado del sistema»: un servidor SFTP, una carpeta compartida o un almacenamiento S3.</li>' ;; esac
  fila() { printf '<tr><th scope="row">%s</th><td>%s</td></tr>\n' "$1" "$(printf '%s' "$2" | html)"; }
  {
    cat <<'EOF'
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hoja de entrega · Inventario TI</title>
<style>
body{font:15px/1.5 system-ui,"Segoe UI",Arial,sans-serif;color:#1a1a1a;max-width:760px;margin:32px auto;padding:0 20px}
h1{font-size:24px;margin:0}h2{font-size:17px;margin:28px 0 8px;border-bottom:1px solid #bbb;padding-bottom:4px}
table{border-collapse:collapse;width:100%}th,td{text-align:left;vertical-align:top;padding:6px 8px;border-bottom:1px solid #ddd;overflow-wrap:anywhere}th{width:34%;font-weight:600}
li{margin:6px 0}.pasos{list-style:none;padding:0}.pasos li::before{content:"☐ ";font-size:17px}.nota{color:#555}
.firmas{display:flex;gap:40px;margin-top:56px}.firmas div{flex:1;border-top:1px solid #333;padding-top:4px}
@media print{body{margin:0;max-width:none;font-size:12px}h2,tr,li{break-inside:avoid}}
</style></head><body>
EOF
    printf '<h1>Inventario TI</h1><p class="nota">Hoja de entrega para %s%s · %s</p>\n' \
      "$(leer_env COMPANY_NAME | html)" "$(printf '%s' "${version:+ · versión $version}" | html)" "$(date +%d/%m/%Y)"
    echo '<h2>Cómo entrar</h2><table>'
    fila "Dirección" "$url"
    [ -z "$otras" ] || fila "También responde en" "$otras"
    fila "Usuario del administrador del sistema" "$usuario"
    fila "Contraseña" "No está en esta hoja. La temporal se mostró al terminar la instalación, sirve para el primer ingreso y el sistema pide cambiarla."
    echo '</table><h2>Certificado</h2><p>Instálelo una vez en cada equipo, para que el navegador reconozca la dirección como segura. Antes compruebe que la huella coincide.</p><table>'
    fila "Archivo, en el servidor" "$cert"
    fila "Huella SHA-256" "${huella:-no disponible}"
    echo '<tr><th scope="row">Windows</th><td>Doble clic → Instalar certificado → Equipo local → «Entidades de certificación raíz de confianza». En un dominio, por directiva de grupo.</td></tr>'
    echo '<tr><th scope="row">Android</th><td>Ajustes → Seguridad → Credenciales → Instalar un certificado → Certificado de CA.</td></tr>'
    echo '<tr><th scope="row">iPhone y iPad</th><td>Abra el archivo, instale el perfil y actívelo en Ajustes → General → Información → Ajustes de confianza de certificados.</td></tr>'
    echo '</table><h2>Respaldos</h2><table>'
    fila "Carpeta, en el servidor" "$(leer_env BACKUP_DIR)"
    fila "Segunda copia" "$copia"
    fila "Clave de recuperación" "La definió quien instaló el sistema y no está en esta hoja. Sin ella, los respaldos no se pueden recuperar en otro servidor."
    echo '</table><h2>Qué falta por hacer</h2><ul class="pasos">'
    echo '<li>Guarde la clave de recuperación fuera del servidor: en un gestor de contraseñas o en un sobre cerrado.</li>'
    echo '<li>Instale el certificado en los equipos y teléfonos que usarán el sistema.</li>'
    echo '<li>Entre con el usuario indicado, cambie la contraseña y active la verificación en dos pasos.</li>'
    echo '<li>Siga los primeros pasos que muestra la pantalla: crear la cuenta del administrador de TI, que es quien registra sedes, departamentos y personas.</li>'
    printf '%s\n' "$correo"
    echo '<li>Haga una prueba de recuperación en otro equipo antes de depender del sistema.</li></ul>'
    echo '<h2>Comandos del servidor</h2><p class="nota">Se ejecutan en la carpeta de instalación.</p><table>'
    fila "Revisar la instalación" "bash herramientas/instalacion.sh verificar"
    fila "Revisión semanal" "bash herramientas/instalacion.sh mantener"
    fila "Recuperar en otro servidor" "bash herramientas/instalacion.sh recuperar <carpeta de respaldos>"
    fila "Volver a generar esta hoja" "bash herramientas/instalacion.sh hoja-entrega"
    echo '</table><div class="firmas"><div>Entrega</div><div>Recibe</div></div></body></html>'
  } > "$destino" || return 1
  echo "  Hoja de entrega: $destino (ábrala en el navegador para imprimirla; no lleva contraseñas)."
}

# Par de claves de recuperación: la pública queda en el servidor y cifra la configuración en cada despliegue,
# sin pedir nada; la privada viaja con los respaldos, protegida con la clave que solo conoce el cliente.
# Con la carpeta de respaldos (o su réplica) y esa clave se recupera todo en un servidor nuevo.
clave_recuperacion() {
  local dir cfg clave clave2
  dir="$(leer_env BACKUP_DIR)"
  [ -n "$dir" ] && mkdir -p "$dir/configuracion" || { echo "BACKUP_DIR no está definido o no se puede escribir." >&2; exit 1; }
  command -v openssl >/dev/null 2>&1 || { echo "Falta openssl (sudo apt install openssl)." >&2; exit 1; }
  if [ -f "$DEPLOY/recuperacion.pub" ] && [ "${CONFIRMAR:-}" != SI ]; then
    echo "Ya hay una clave de recuperación. Para cambiarla, CONFIRMAR=SI (los respaldos anteriores siguen abriéndose con la anterior)." >&2; exit 2
  fi
  clave="${CLAVE_RECUPERACION:-}"
  if [ -z "$clave" ]; then
    [ -t 0 ] || { echo "Defina CLAVE_RECUPERACION o ejecútelo en una terminal." >&2; exit 2; }
    echo "  Clave de recuperación: con ella y los respaldos se recupera el sistema en otro servidor. Nadie más la tiene:"
    echo "  si se pierde junto con el servidor, los datos cifrados no se recuperan."
    read -rs -p "  Clave (mínimo 12 caracteres): " clave </dev/tty; echo >&2
    read -rs -p "  Repítala: " clave2 </dev/tty; echo >&2
    [ "$clave" = "$clave2" ] || { echo "No coinciden." >&2; exit 2; }
  fi
  [ "${#clave}" -ge 12 ] || { echo "La clave debe tener al menos 12 caracteres." >&2; exit 2; }
  cfg="$dir/configuracion"
  # PKCS#8 con PBKDF2-SHA256 de 600 000 iteraciones (OWASP): adivinar la clave por fuerza bruta es lento.
  # La privada sin cifrar solo pasa por la tubería, nunca por el disco.
  ( umask 077; set -o pipefail
    openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 2>/dev/null \
      | CLAVE="$clave" openssl pkcs8 -topk8 -v2 aes-256-cbc -v2prf hmacWithSHA256 -iter 600000 -passout env:CLAVE \
          -out "$(nativa "$cfg/recuperacion.key")"
    CLAVE="$clave" openssl pkey -in "$(nativa "$cfg/recuperacion.key")" -passin env:CLAVE -pubout -out "$(nativa "$DEPLOY/recuperacion.pub")" ) \
    || { echo "No se pudo crear la clave de recuperación." >&2; exit 1; }
  cp "$DEPLOY/recuperacion.pub" "$cfg/recuperacion.pub"
  echo "  Clave de recuperación creada."
  guardar_config
}

# Configuración cifrada en BACKUP_DIR/configuracion (la réplica la copia fuera del servidor): deploy/.env,
# deploy/.env.php, rclone.conf, la versión y la CA privada de Caddy (con ella, en un servidor nuevo los equipos
# siguen confiando en el certificado). Corre al final de cada despliegue; guarda las 30 últimas.
guardar_config() {
  local pub="$DEPLOY/recuperacion.pub" dir cfg fecha tmp
  [ -f "$pub" ] || { echo "  [!!] Sin clave de recuperación: la configuración no se guarda con los respaldos (instalacion.sh clave-recuperacion)." >&2; return 1; }
  dir="$(leer_env BACKUP_DIR)"; cfg="$dir/configuracion"; mkdir -p "$cfg"
  fecha="$(date +%Y%m%d_%H%M%S)"; tmp="$(mktemp -d)"
  ( umask 077
    mkdir -p "$tmp/c/deploy/backup"
    cp "$DEPLOY/.env" "$DEPLOY/.env.php" "$tmp/c/deploy/"
    [ -f "$DEPLOY/backup/rclone.conf" ] && cp "$DEPLOY/backup/rclone.conf" "$tmp/c/deploy/backup/"
    [ -f "$RAIZ/VERSION" ] && cp "$RAIZ/VERSION" "$tmp/c/"
    if docker exec inventario-caddy-1 test -f /data/caddy/pki/authorities/local/root.key 2>/dev/null; then
      docker exec inventario-caddy-1 tar -C /data/caddy/pki/authorities -cf - local > "$tmp/c/caddy-ca.tar"
    fi
    (cd "$tmp/c" && tar -cf ../config.tar .)
    # Sobre (cifrado con la pública): línea 1, clave AES aleatoria; línea 2, SHA-256 de la configuración,
    # que recuperar comprueba (AES-CBC solo no detecta un archivo dañado o alterado).
    { od -An -tx1 -N32 /dev/urandom | tr -d ' \n'; echo; sha256sum "$tmp/config.tar" | cut -c1-64; } > "$tmp/k"
    openssl enc -aes-256-cbc -pbkdf2 -salt -in "$(nativa "$tmp/config.tar")" -out "$(nativa "$cfg/configuracion_$fecha.tar.enc")" -pass "file:$(nativa "$tmp/k")"
    openssl pkeyutl -encrypt -pubin -inkey "$(nativa "$pub")" -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 \
      -in "$(nativa "$tmp/k")" -out "$(nativa "$cfg/configuracion_$fecha.clave")" )
  rm -rf "$tmp"
  cp "$pub" "$cfg/recuperacion.pub"
  ls -1 "$cfg"/configuracion_*.tar.enc 2>/dev/null | sort | head -n -30 | while read -r f; do rm -f "$f" "${f%.tar.enc}.clave"; done
  echo "Configuración cifrada guardada con los respaldos (configuracion_$fecha)."
}

# Servidor nuevo (o el mismo, reinstalado): configuración, base y adjuntos desde una carpeta de respaldos
# (BACKUP_DIR, su réplica o una exportada). Los usuarios siguen con sus cuentas, contraseñas y MFA.
recuperar() {
  local origen="${1:-}"; shift || true
  [ -n "$origen" ] && [ -d "$origen" ] || { echo "Uso: $0 recuperar <carpeta de respaldos: la réplica, BACKUP_DIR o una exportada> [<nombre>…]" >&2; exit 2; }
  origen="$(cd "$origen" && (pwd -W 2>/dev/null || pwd))"
  local dmp enc cand clave bucket dir rep v_resp v_paq ip nuevos=() tmp
  local cifrada=0 dmp_cif
  dmp="$(ls -1 "$origen"/oracle/inventario_*.dmp 2>/dev/null | sort | tail -1 || true)"
  # Réplica cifrada (deploy/backup/replicar.sh): <réplica>/cifrado/oracle/*.dmp.bin. Gana el respaldo más nuevo.
  dmp_cif="$(ls -1 "$origen"/cifrado/oracle/inventario_*.dmp.bin 2>/dev/null | sort | tail -1 || true)"
  if [ -n "$dmp_cif" ] && { [ -z "$dmp" ] || [[ "$(basename "$dmp_cif" .bin)" > "$(basename "$dmp")" ]]; }; then
    cifrada=1; dmp="${dmp_cif%.bin}"
  fi
  [ -n "$dmp" ] || { echo "No hay respaldos de la base en $origen/oracle ni en $origen/cifrado/oracle." >&2; exit 1; }
  if docker volume inspect inventario_oracle_data >/dev/null 2>&1 && [ "${CONFIRMAR:-}" != SI ]; then
    echo "Este servidor ya tiene una base de Inventario: recuperar la reemplaza por $(basename "$dmp"). Confirme con CONFIRMAR=SI." >&2; exit 2
  fi
  echo "Recuperación desde $origen (base: $(basename "$dmp"))"
  tmp="$(mktemp -d)"; RECUP_TMP="$tmp"; trap 'rm -rf "${RECUP_TMP:-}"' EXIT

  # 1. Configuración: las mismas claves del servidor original (sin ellas los datos cifrados no se leen).
  #    La más reciente que abra y cuya huella coincida; una dañada se salta con aviso.
  if compgen -G "$origen/configuracion/configuracion_*.tar.enc" >/dev/null; then
    [ -f "$origen/configuracion/recuperacion.key" ] || { echo "Falta configuracion/recuperacion.key en el respaldo." >&2; exit 1; }
    clave="${CLAVE_RECUPERACION:-}"
    if [ -z "$clave" ]; then
      [ -t 0 ] || { echo "Defina CLAVE_RECUPERACION o ejecútelo en una terminal." >&2; exit 2; }
      read -rs -p "  Clave de recuperación: " clave </dev/tty; echo >&2
    fi
    CLAVE="$clave" openssl pkey -in "$(nativa "$origen/configuracion/recuperacion.key")" -passin env:CLAVE -noout 2>/dev/null \
      || { echo "Clave de recuperación incorrecta." >&2; exit 1; }
    enc=""
    while read -r cand; do
      rm -f "$tmp/k" "$tmp/config.tar"
      if CLAVE="$clave" openssl pkeyutl -decrypt -inkey "$(nativa "$origen/configuracion/recuperacion.key")" -passin env:CLAVE \
           -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -in "$(nativa "${cand%.tar.enc}.clave")" -out "$(nativa "$tmp/k")" 2>/dev/null \
         && openssl enc -d -aes-256-cbc -pbkdf2 -in "$(nativa "$cand")" -out "$(nativa "$tmp/config.tar")" -pass "file:$(nativa "$tmp/k")" 2>/dev/null \
         && [ "$(sed -n 2p "$tmp/k")" = "$(sha256sum "$tmp/config.tar" | cut -c1-64)" ]; then
        enc="$cand"; break
      fi
      echo "  [!!] $(basename "$cand" .tar.enc) no abre o está dañada: se prueba la anterior." >&2
    done < <(ls -1 "$origen"/configuracion/configuracion_*.tar.enc | sort -r)
    [ -n "$enc" ] || { echo "Ninguna configuración del respaldo se pudo abrir con esta clave." >&2; exit 1; }
    mkdir "$tmp/c"; (cd "$tmp/c" && tar -xf ../config.tar)
    v_resp="$(cat "$tmp/c/VERSION" 2>/dev/null | tr -d ' \r\n' || true)"; v_paq="$(cat "$RAIZ/VERSION" 2>/dev/null | tr -d ' \r\n' || true)"
    if [ -n "$v_resp" ] && [ -n "$v_paq" ] && [ "$(printf '%s\n%s\n' "$v_resp" "$v_paq" | sort -V | tail -1)" != "$v_paq" ]; then
      echo "El respaldo es de la versión $v_resp y este paquete es $v_paq: use el paquete $v_resp o uno posterior." >&2; exit 1
    fi
    for f in .env .env.php; do [ -f "$DEPLOY/$f" ] && cp -p "$DEPLOY/$f" "$DEPLOY/$f.antes-recuperar-$(date +%Y%m%d_%H%M%S)"; done
    ( umask 077; cp "$tmp/c/deploy/.env" "$tmp/c/deploy/.env.php" "$DEPLOY/"
      [ -f "$tmp/c/deploy/backup/rclone.conf" ] && cp "$tmp/c/deploy/backup/rclone.conf" "$DEPLOY/backup/" || true )
    [ -f "$origen/configuracion/recuperacion.pub" ] && cp "$origen/configuracion/recuperacion.pub" "$DEPLOY/"
    echo "  Configuración restaurada ($(basename "$enc" .tar.enc))."
  elif [ -f "$ENV" ] && [ "${CONSERVAR_CONFIG:-}" = SI ]; then
    echo "  Sin configuración cifrada en el respaldo: se usa deploy/.env de esta carpeta (debe ser el del servidor original)."
  else
    echo "El respaldo no trae configuración cifrada (configuracion/). Copie aquí deploy/.env y deploy/.env.php del servidor original y repita con CONSERVAR_CONFIG=SI." >&2
    exit 1
  fi

  # 2. Carpetas de este servidor (el original pudo ser otro sistema operativo u otro disco).
  dir="$(leer_env BACKUP_DIR)"
  if [ -n "${RESPALDOS:-}" ]; then dir="$(nativa "$RESPALDOS")"
  elif [ -z "$dir" ] || { en_windows && [[ ! "$dir" =~ ^[A-Za-z]: ]]; } || { ! en_windows && [[ "$dir" =~ ^[A-Za-z]: ]]; } || ! mkdir -p "$dir" 2>/dev/null; then
    dir="$(dirname "$RAIZ")/inventario-respaldos"
  fi
  mkdir -p "$dir/oracle" "$dir/minio"; fijar_env BACKUP_DIR "$dir"
  echo "  Respaldos de este servidor: $dir"
  if [[ ",$(leer_env COMPOSE_PROFILES)," == *",replica,"* ]]; then
    rep="$(nativa "${REPLICA:-$(leer_env BACKUP_REPLICA_DIR)}")"
    if [ -n "$rep" ] && [ -d "$rep" ] && touch "$rep/.prueba" 2>/dev/null; then rm -f "$rep/.prueba"; fijar_env BACKUP_REPLICA_DIR "$rep"
    else fijar_env COMPOSE_PROFILES ""; fijar_env BACKUP_REPLICA_DIR ""; echo "  [!!] La carpeta de réplica no está en este servidor: la réplica queda apagada (REPLICA=<carpeta> bash herramientas/instalacion.sh instalar)."
    fi
  fi
  # No viaja a propósito: un servidor de prueba recuperado escribiría sobre los respaldos del original.
  echo "  [!!] Si los respaldos iban a un destino de red, defínalo de nuevo en «Estado del sistema»."

  # 3. Dirección: si la IP del original no es de este equipo, los mismos nombres con la IP nueva.
  if [ "$#" -gt 0 ]; then sitio "$@" >/dev/null
  elif grep -qvxF -f <(ips_locales; echo 127.0.0.1) < <(nombres | grep -E '^([0-9]{1,3}\.){3}[0-9]{1,3}$'); then
    ip="$(ip_principal)"
    mapfile -t nuevos < <(nombres | grep -vE '^([0-9]{1,3}\.){3}[0-9]{1,3}$' || true)
    nuevos+=("$ip"); sitio "${nuevos[@]}" >/dev/null
    echo "  [!!] Este servidor tiene la IP $ip: si entran por nombre, cambie el registro DNS hacia $ip."
  fi
  echo "  Dirección: $(leer_env FRONTEND_BASE_URL)"

  # 4. Respaldo de la base y adjuntos a BACKUP_DIR, donde los toman la restauración y los respaldos nuevos.
  bucket="$(leer_env S3_BUCKET)"; bucket="${bucket:-inventario-adjuntos}"
  if [ "$cifrada" = 1 ]; then
    # Se descifran en BACKUP_DIR el respaldo elegido y los adjuntos, con la clave de la configuración recién
    # restaurada (la clave entra por el entorno del contenedor, no en la línea de comandos).
    local img_rclone; img_rclone="$(imagen_rclone)" || { echo "Falta la imagen de rclone para descifrar la réplica." >&2; exit 1; }
    local clave_rep; clave_rep="$(leer_env BACKUP_REPLICA_CRYPT_PASSWORD)"
    [ -n "$clave_rep" ] || { echo "La réplica está cifrada y la configuración restaurada no trae BACKUP_REPLICA_CRYPT_PASSWORD." >&2; exit 1; }
    RCLONE_CRYPT_PASSWORD="$(printf '%s' "$clave_rep" | docker run --rm -i --network none "$img_rclone" obscure - 2>/dev/null)"
    export RCLONE_CRYPT_PASSWORD
    echo "  Descifrando la réplica ($(basename "$dmp") y adjuntos)…"
    docker run --rm --network none -e RCLONE_CRYPT_PASSWORD -e RCLONE_CRYPT_FILENAME_ENCRYPTION=off \
      -e RCLONE_CRYPT_DIRECTORY_NAME_ENCRYPTION=false -v "$origen/cifrado:/rep:ro" -v "$dir:/out" "$img_rclone" \
      copy ':crypt,remote="/rep":' /out --include "oracle/$(basename "${dmp%.dmp}").*" --include "minio/**" -q \
      || { echo "No se pudo descifrar la réplica (¿clave de otra instalación?)." >&2; exit 1; }
    unset RCLONE_CRYPT_PASSWORD
    [ -d "$origen/configuracion" ] && mkdir -p "$dir/configuracion" && cp -Rp "$origen/configuracion/." "$dir/configuracion/"
    dmp="$dir/oracle/$(basename "$dmp")"
    [ -f "$dmp" ] || { echo "El respaldo descifrado no quedó en $dir/oracle." >&2; exit 1; }
  elif [ "$origen" != "$dir" ]; then
    cp -p "$dmp" "$dir/oracle/"; [ -f "${dmp%.dmp}.log" ] && cp -p "${dmp%.dmp}.log" "$dir/oracle/"
    [ -d "$origen/minio/$bucket" ] && mkdir -p "$dir/minio/$bucket" && cp -Rp "$origen/minio/$bucket/." "$dir/minio/$bucket/"
    [ -d "$origen/configuracion" ] && mkdir -p "$dir/configuracion" && cp -Rp "$origen/configuracion/." "$dir/configuracion/"
  fi

  # 5. CA privada de Caddy: los equipos ya confían en ella, no hay que reinstalar el certificado.
  if [ -f "$tmp/c/caddy-ca.tar" ]; then
    docker volume create inventario_caddy_data >/dev/null
    if docker run --rm -v inventario_caddy_data:/data --entrypoint sh caddy:2-alpine -c 'test -f /data/caddy/pki/authorities/local/root.key'; then
      echo "  CA privada: se conserva la de este servidor."
    else
      docker run --rm -i -v inventario_caddy_data:/data --entrypoint sh caddy:2-alpine \
        -c 'mkdir -p /data/caddy/pki/authorities && tar -C /data/caddy/pki/authorities -xf -' < "$tmp/c/caddy-ca.tar"
      echo "  CA privada restaurada: los equipos siguen confiando en el certificado."
    fi
  fi

  # 6. Levantar, reemplazar la base por el respaldo y volver a subir los adjuntos.
  bash "$AQUI/desplegar.sh"
  CONFIRMAR=SI bash "$AQUI/desplegar.sh" restaurar "$(basename "$dmp")"
  restaurar_adjuntos
  guardar_config || true
  echo "Recuperación terminada: $(leer_env FRONTEND_BASE_URL). Las cuentas, contraseñas, MFA y adjuntos son los del respaldo."
}

# Revisión periódica (se puede programar cada semana): contenedores sanos, respaldos al día, espacio en disco
# e imágenes de versiones viejas. Nunca borra volúmenes ni respaldos.
mantener() {
  echo "Mantenimiento:"
  local fila dir ultimo edad intervalo libre img var actual anterior t
  while read -r fila; do
    case "$fila" in *unhealthy*|*Restarting*|*Exited*|*Created*) aviso "$fila" ;; *) ok "$fila" ;; esac
  done < <(docker ps -a --filter label=com.docker.compose.project=inventario --format '{{.Names}}  {{.Status}}' | grep -v -e minio_init -e migrador | sort)

  dir="$(leer_env BACKUP_DIR)"; intervalo="$(leer_env BACKUP_INTERVAL_MINUTES)"; intervalo="${intervalo:-60}"
  ultimo="$(ls -1t "$dir"/oracle/inventario_*.dmp 2>/dev/null | head -1 || true)"
  if [ -z "$ultimo" ]; then aviso "No hay respaldos de la base en $dir/oracle."
  else
    edad=$(( ($(date +%s) - $(stat -c %Y "$ultimo")) / 60 ))
    if [ "$edad" -gt $((intervalo * 2 + 10)) ]; then aviso "El último respaldo de la base tiene $edad minutos ($(basename "$ultimo"))."
    else ok "Último respaldo de la base: hace $edad minutos."
    fi
  fi
  ultimo="$(ls -1t "$dir"/configuracion/configuracion_*.tar.enc 2>/dev/null | head -1 || true)"
  if [ -n "$ultimo" ]; then ok "Configuración cifrada: $(basename "$ultimo" .tar.enc)."; else aviso "No hay configuración cifrada con los respaldos (instalacion.sh clave-recuperacion)."; fi
  libre="$(df -Pk "$dir" 2>/dev/null | awk 'NR==2{print int($4/1048576)}')"
  if [ "${libre:-0}" -lt 20 ]; then aviso "Quedan ${libre:-?} GB libres en el disco de los respaldos."; else ok "Disco de los respaldos: ${libre} GB libres."; fi

  # Imágenes: quedan la versión en uso y la anterior (para volver atrás); las demás y las huérfanas se borran.
  for img in inventario-php inventario-frontend; do
    var="IMAGEN_$(echo "${img#inventario-}" | tr '[:lower:]' '[:upper:]')"
    actual="$(leer_env "$var" | sed -n 's/.*:\([0-9]*\.[0-9]*\.[0-9]*\)$/\1/p')"
    [ -n "$actual" ] || continue
    anterior="$(docker image ls "$img" --format '{{.Tag}}' | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | awk -v a="$actual" '$0==a{print p; exit} {p=$0}')"
    for t in $(docker image ls "$img" --format '{{.Tag}}' | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$'); do
      [ "$t" = "$actual" ] || [ "$t" = "$anterior" ] || { docker image rm "$img:$t" >/dev/null 2>&1 && ok "Borrada la imagen vieja $img:$t."; } || true
    done
  done
  docker image prune -f >/dev/null 2>&1 || true
  docker system df --format '  {{.Type}}: {{.Size}} ({{.Reclaimable}} recuperable)' 2>/dev/null || true
  resumen
}

case "${1:-}" in
  instalar) shift; instalar "$@" ;;
  clave-recuperacion) clave_recuperacion ;;
  guardar-config) guardar_config ;;
  recuperar) shift; recuperar "$@" ;;
  mantener) mantener ;;
  verificar) verificar ;;
  sitio) shift; sitio "$@" ;;
  red) red ;;
  certificado) certificado "${2:-}" ;;
  hoja-entrega) hoja_entrega ;;
  exportar) exportar "${2:-}" ;;
  restaurar-adjuntos) restaurar_adjuntos ;;
  minio) shift; minio "$@" ;;
  oracle) shift; oracle "$@" ;;
  *) sed -n '2,/^# No imprime/p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2 ;;
esac
