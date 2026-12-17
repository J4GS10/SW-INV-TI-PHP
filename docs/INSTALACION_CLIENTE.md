# Inventario TI: instalación y operación

Este paquete instala una versión de Inventario TI (el número está en `VERSION`). Trae las imágenes ya armadas y lo necesario para operarlas; no trae el código fuente. El uso del software se rige por el contrato de licencia: no se copian, redistribuyen ni modifican las imágenes.

Todos los comandos se ejecutan desde la carpeta de instalación. En Windows, en Git Bash.

## 1. El servidor

| Recurso | Mínimo |
|---|---|
| Sistema | Ubuntu Server 24.04 LTS con Docker Engine (recomendado), o Windows con Docker Desktop y Git for Windows |
| CPU y memoria | 4 núcleos y 8 GB para Docker |
| Disco | 100 GB, más **otro disco o una carpeta de red** para la copia de los respaldos |
| Red | IP fija y, mejor, un nombre en el DNS interno (sección 2) |
| Puertos | 443 abierto desde la red de los usuarios; 80 opcional (solo redirige a 443) |

- **Linux (recomendado):** instale Docker Engine con el plugin de Compose (`docker-ce`, `docker-compose-plugin`) y `openssl`, `sudo systemctl enable --now docker`, y agregue al usuario al grupo `docker`. Docker arranca con el equipo, aunque nadie inicie sesión. No use Docker Desktop para Linux: también oculta la IP de los usuarios. El despliegue le da a Oracle (uid 54321) la carpeta `BACKUP_DIR/oracle`, y la verificación previa corrige solo el fin de línea de Windows en `deploy/.env` si se editó con el Bloc de notas.
- **Windows:** Docker Desktop arranca solo cuando alguien inicia sesión. Active *Settings › General › Start Docker Desktop when you sign in* y configure el inicio de sesión automático, o tras un reinicio el sistema queda detenido.
- La primera instalación descarga de Internet Oracle XE con sus parches y el almacén de adjuntos (unos 3 GB). Las demás vienen en `imagenes/`. Cada actualización vuelve a bajar los parches de Oracle (unos minutos).

### IP real de los usuarios

La auditoría, las sesiones y el límite de intentos de inicio de sesión registran la IP de cada usuario. **Con Docker Desktop (Windows o Mac) no se puede**: todos llegan con la misma dirección interna de Docker, y el límite por IP se vuelve uno solo para toda la empresa. El panel *Configuración › Alta disponibilidad* del SUPER_ADMIN lo avisa.

Para ver la IP de cada usuario:

- **Servidor Linux con Docker Engine** (recomendado).
- **Windows con WSL 2:** Docker Engine instalado dentro de Ubuntu en WSL (no Docker Desktop), con red reflejada. En `%UserProfile%\.wslconfig`:

  ```ini
  [wsl2]
  networkingMode=mirrored
  ```

  Después `wsl --shutdown`, y en Ubuntu `sudo systemctl enable --now docker`. Los puertos 80 y 443 quedan en la IP del equipo.

Mover una instalación que ya funciona es como cambiar de servidor: respaldo, instalación nueva y restauración (sección 6).

**Detrás de otro proxy o balanceador.** Si delante del sistema hay otro proxy (un balanceador, un WAF), ponga su IP o su red en `EDGE_TRUSTED_PROXIES` en `deploy/.env` (por ejemplo `10.0.0.5/32`) y despliegue. Solo de esas direcciones se acepta la cabecera `X-Forwarded-For`; de cualquier otra se ignora.

## 2. Red y DNS (con el área de redes, antes de instalar)

Los usuarios entran con el navegador a `https://<nombre>`, por ejemplo `https://inventario.empresa.local`. Las etiquetas QR y los enlaces de los correos llevan esa dirección, así que debe ser estable.

1. **IP fija del servidor.** Resérvela en el DHCP, ligada a la MAC de la tarjeta con la que va a quedar el servidor (cable o Wi-Fi: si cambia de tarjeta, cambia de IP), o asígnela estática.
2. **Nombre en el DNS interno** (opcional, recomendado). Un registro A con el nombre elegido hacia esa IP.
   - **DNS de Active Directory**, en *Administrador de DNS*: la zona de la empresa › *Host nuevo (A)* › nombre `inventario` › la IP. O en PowerShell:

     ```powershell
     Add-DnsServerResourceRecordA -ZoneName "empresa.local" -Name "inventario" -IPv4Address "10.0.0.50"
     ```

     Si el nombre cuelga del dominio público de la empresa (por ejemplo `inventario.empresa.com`) y esa zona no existe en el AD, **no cree la zona `empresa.com` completa**: dejaría sin resolver el sitio web y el correo de la empresa dentro de la oficina. Cree una zona solo para ese nombre:

     ```powershell
     Add-DnsServerPrimaryZone -Name "inventario.empresa.com" -ReplicationScope "Forest"
     Add-DnsServerResourceRecordA -ZoneName "inventario.empresa.com" -Name "@" -IPv4Address "10.0.0.50"
     ```

   - **Router o firewall con DNS local:** *DNS local* o *Host estático* › el nombre › la IP.
   - **Sin DNS:** se entra por la IP (`https://10.0.0.50`). Funciona, pero si la IP cambia hay que reimprimir las etiquetas.
3. **Firewall del servidor.** Permita la entrada a 443 (y a 80, si lo deja abierto) desde la red interna:
   - Windows (PowerShell como administrador), con la red del equipo en perfil *Dominio* o *Privado*, no *Público*:

     ```powershell
     New-NetFirewallRule -DisplayName "Inventario TI" -Direction Inbound -Protocol TCP -LocalPort 80,443 -Action Allow -Profile Domain,Private
     ```

   - Ubuntu: `sudo ufw allow 80,443/tcp`.
4. **Otras redes o VLAN.** Si los usuarios, el Wi-Fi o los teléfonos están en otra VLAN, el firewall interno debe permitirles llegar a esa IP por 443.

**El puerto 80.** Solo responde una redirección a `https://` (código 308): ni la aplicación ni las sesiones pasan por él. Las cookies de sesión son `Secure` (el navegador nunca las manda por http) y el sitio envía HSTS, así que tras la primera visita el navegador ni siquiera intenta el 80. Sirve para que quien escriba solo `inventario.empresa.local` llegue a la versión segura. Para cerrarlo a la red, ponga `HTTP_ESCUCHA=127.0.0.1` en `deploy/.env` y despliegue. A partir de ahí hay que escribir `https://`.

## 3. Instalar

1. Extraiga el paquete en una carpeta fija, por ejemplo `/opt/inventario` (en Windows, `C:\inventario`), y compruébelo. Esa carpeta es la instalación: las actualizaciones se extraen encima.

   ```bash
   mkdir -p /opt/inventario
   tar -xzf inventario-<versión>.tar.gz --strip-components=1 -C /opt/inventario
   cd /opt/inventario && sha256sum -c SHA256SUMS
   ```

2. Instale con un solo comando:

   ```bash
   bash herramientas/instalacion.sh instalar
   ```

   Hace unas pocas preguntas. Enter acepta la respuesta propuesta:

   | Pregunta | Propuesta |
   |---|---|
   | IP fija del servidor | la que detecta |
   | Nombre en el DNS | ninguno (solo por IP); se puede agregar después |
   | Empresa, zona horaria, correo del administrador | — |
   | Carpeta de respaldos | `inventario-respaldos`, junto a la carpeta de instalación |
   | Carpeta de réplica, en **otro disco conectado al servidor** | ninguna (avisa que es un riesgo). Un destino de red se define después, en la pantalla (sección 5) |
   | Clave de recuperación (sección 6), dos veces | — |

   Luego hace el resto solo:
   - genera las claves internas;
   - deja coherentes la dirección, el certificado y los orígenes permitidos;
   - verifica todo lo que haría fallar el arranque y no sigue si algo está mal;
   - levanta el sistema y crea la base y la cuenta raíz;
   - entra por cada dirección como lo haría un equipo de la red;
   - exporta el certificado;
   - escribe la hoja de entrega.

   Al terminar muestra la dirección, el usuario `sa` con su contraseña temporal y el archivo del certificado.

   **Hoja de entrega.** Queda en `hoja-de-entrega.html`, en la carpeta de instalación: la dirección, el usuario, el certificado con su huella, los respaldos y lo que falta por hacer. Se abre en el navegador para imprimirla o guardarla como PDF. No lleva contraseñas ni claves. Para generarla de nuevo, por ejemplo después de definir la segunda copia: `bash herramientas/instalacion.sh hoja-entrega`.

   Se puede repetir cuando haga falta (por ejemplo, para agregar el nombre DNS o la réplica): conserva lo que ya está y respalda la base antes de aplicar.

3. **Certificado.** El sistema tiene su propia autoridad de certificación. Para que los navegadores no avisen, instale `certificado-raiz.crt` en los equipos:
   - **Equipos con Windows:** se distribuye por GPO, en *Configuración del equipo › Directivas › Configuración de Windows › Configuración de seguridad › Directivas de clave pública › Entidades de certificación raíz de confianza › Importar*.
   - **Firefox:** directiva `Certificates › ImportEnterpriseRoots`.
   - **Teléfonos:** se instala a mano como certificado de CA.

4. **Compruébelo desde otro equipo de la red y desde un teléfono en el Wi-Fi de la oficina:** `https://<dirección>/health` debe mostrar `ok`, sin aviso de certificado. Si abre en el servidor pero no desde otro equipo, revise el firewall (2.3) o la VLAN (2.4).

5. **Configuración inicial.**
   - `sa` entra, cambia la contraseña y configura el MFA.
   - En *Configuración* escribe el nombre del sistema, el de la empresa, el logo y la *Dirección del sistema*, que es la que llevan los QR.
   - En *Usuarios y accesos* designa al responsable de TI. Con esa cuenta, la guía *Puesta en marcha* lleva a crear sedes, áreas, departamentos, modelos y empleados.
   - Cuando ya hay sedes y empleados, `sa` crea las demás cuentas, empezando por un **segundo** administrador de TI con acceso a las mismas sedes: nadie aprueba lo que pidió ni confirma el ingreso que registró.

Instalación sin preguntas (para automatizarla): las mismas respuestas en variables, por ejemplo `IP=10.0.0.50 NOMBRE=inventario.empresa.local EMPRESA="Empresa S.A." REPLICA=/mnt/nas/inventario CLAVE_RECUPERACION=… bash herramientas/instalacion.sh instalar`.

## 4. Operar y mantener

Los contenedores se cuidan solos:
- se reinician si se caen y arrancan con Docker;
- cada uno tiene su prueba de salud;
- los registros rotan y no llenan el disco;
- Oracle tiene además un vigilante que lo levanta si se detiene.

Las imágenes llevan versiones fijas. Los parches de seguridad del sistema y de sus componentes (Oracle, Caddy, MinIO) llegan como versiones nuevas del paquete (sección 9): nada se actualiza solo ni cambia sin una ventana.

| Tarea | Comando |
|---|---|
| **Revisión semanal**: contenedores sanos, respaldos al día, disco y limpieza de imágenes viejas (no toca datos) | `bash herramientas/instalacion.sh mantener` |
| Estado y prueba de humo | `bash herramientas/desplegar.sh estado` |
| Revisar la instalación (no cambia nada) | `bash herramientas/instalacion.sh verificar` |
| Probar el acceso por cada dirección | `bash herramientas/instalacion.sh red` |
| Aplicar un cambio de `deploy/.env` | `bash herramientas/desplegar.sh` |
| Ver errores de la API | `docker logs inventario-api_php-1 --tail 100` |
| Acceso de emergencia de `sa` | `docker exec -it inventario-api_php-1 php bin/console app:acceso-emergencia <usuario> --confirmar=<usuario> --motivo="<por qué>" --operador="<quién>"` |

`mantener` se puede programar: en Linux con `cron` (`0 7 * * 1 cd /opt/inventario && bash herramientas/instalacion.sh mantener`), en Windows con el Programador de tareas.

## 5. Respaldos

**Automáticos, sin intervención:**

| Qué | Cada cuánto | Dónde |
|---|---|---|
| Base de datos (Data Pump verificado) | 60 minutos. Guarda todos los de las últimas 48 horas y uno por día hasta 14 días | `BACKUP_DIR/oracle` |
| Adjuntos | Cada archivo apenas se sube | `BACKUP_DIR/minio` |
| Configuración y claves, cifradas con la clave de recuperación | En cada despliegue | `BACKUP_DIR/configuracion` |
| Copia de todo lo anterior fuera del disco principal | Cada minuto | El destino de red de *Estado del sistema*, `BACKUP_REPLICA_DIR` (otro disco) o `BACKUP_REPLICA_REMOTE` (un remoto de rclone). Se usan todos los definidos |

Cada respaldo de la base se lee completo antes de darlo por bueno. La réplica va cifrada con `BACKUP_REPLICA_CRYPT_PASSWORD`, que la instalación genera y guarda junto con la configuración cifrada: quien se lleve el disco de la réplica no puede leer la base. La base cifrada queda en `cifrado/` y la configuración, que ya va cifrada, en `configuracion/`.

La réplica solo agrega: borrar o cifrar (ransomware) los respaldos del servidor no se propaga a la copia. Solo poda los respaldos de la base de más de 30 días (`BACKUP_REPLICA_RETENTION_DAYS`), y únicamente después de una copia completa y correcta. Los adjuntos no se podan nunca. Si un respaldo falla o se atrasa, el sistema avisa a los administradores en pantalla y, con correo configurado, por email.

**Definir el destino de red (administrador del sistema).** En *Estado del sistema › Copia de los respaldos fuera del servidor › Definir destino*:

| Tipo | Para | Qué pide |
|---|---|---|
| Servidor SFTP | Un NAS o un servidor Linux | Servidor, puerto, carpeta, usuario y contraseña |
| Carpeta compartida | Windows Server o un NAS | Servidor, nombre del recurso compartido, usuario, contraseña y dominio |
| Almacenamiento S3 | La nube o un almacenamiento propio compatible | Dirección, región, bucket y claves |

1. El sistema pide también la contraseña de quien lo cambia, se conecta, escribe un archivo de prueba y lo lee. Solo si todo funciona lo guarda y empieza a copiar; si no, dice qué falló y sigue en uso el anterior.
2. En SFTP guarda la identidad del servidor y muestra su huella. Si un día responde otro servidor en su lugar, no le envía nada y avisa.
3. Si la copia deja de hacerse, se abre una alerta como las de los respaldos.
4. La contraseña del destino queda solo en este servidor, no en la base ni en los respaldos, y nunca se vuelve a mostrar. Por eso, después de recuperar el sistema en otro servidor hay que definir el destino de nuevo: así un equipo de prueba no escribe sobre los respaldos del original.

Use una cuenta exclusiva, con permiso solo en esa carpeta. Mejor todavía, en un destino que no permita borrar o que guarde versiones (bloqueo de objetos en S3, instantáneas en el NAS): quien tome el control del servidor no podrá destruir los respaldos.

Un **disco conectado** al servidor se define con `REPLICA=<carpeta> bash herramientas/instalacion.sh instalar`: montarlo exige recrear el servicio.

**A mano:**

| Tarea | Comando |
|---|---|
| Respaldo inmediato de la base, verificado | `bash herramientas/desplegar.sh respaldar` |
| Copia para llevar (disco externo, NAS): base recién respaldada, adjuntos, configuración cifrada y sumas | `bash herramientas/instalacion.sh exportar /media/usb` |
| Restaurar la base en este servidor (reemplaza la base completa; antes respalda la actual) | `CONFIRMAR=SI bash herramientas/desplegar.sh restaurar inventario_AAAAMMDD_HHMMSS.dmp` (el archivo, en `BACKUP_DIR/oracle`) |
| Volver a subir los adjuntos desde `BACKUP_DIR/minio` | `bash herramientas/instalacion.sh restaurar-adjuntos` |

Recomendaciones:
- Haga una copia con `exportar` al menos una vez al mes y guárdela fuera del edificio.
- Pruebe la recuperación completa (sección 6) una vez en un equipo aparte, recién instalado y antes de cargar datos reales.

## 6. Si el servidor se pierde

Los datos no viven en los contenedores: los contenedores se pueden borrar y volver a crear sin perder nada. Los datos están en los volúmenes de Docker (`inventario_oracle_data`, `inventario_minio_data` y otros) y en los respaldos. Los volúmenes son externos: `docker compose down`, incluso con `-v`, no los borra.

Para que un servidor nuevo quede **igual** que el que se perdió hacen falta solo dos cosas, y ninguna está en el servidor:

1. **La carpeta de réplica** (o una copia de `exportar`). Trae la base, los adjuntos y la configuración cifrada: las claves internas, los ajustes y la autoridad de certificación.
2. **La clave de recuperación**, la que se escribió al instalar. Guárdela en un gestor de contraseñas o en un sobre cerrado, fuera del servidor. Sin ella la configuración cifrada no se abre, y sin la configuración los datos cifrados de la base (secretos de MFA, por ejemplo) no se leen.

En el servidor nuevo, con Docker instalado (sección 1), extraiga el paquete de la misma versión o una posterior y ejecute:

```bash
bash herramientas/instalacion.sh recuperar /mnt/nas/inventario
```

Si la réplica está en un destino de red, copie antes a un disco la carpeta completa del destino, con `cifrado/` y `configuracion/`, e indique esa carpeta.

1. Pide la clave de recuperación y restaura la configuración.
2. Ajusta las carpetas y, si el servidor tiene otra IP, la dirección.
3. Levanta el sistema, reemplaza la base por el último respaldo y vuelve a subir los adjuntos.

Queda todo como estaba:
- los usuarios entran con sus mismas cuentas, contraseñas y MFA;
- los equipos siguen confiando en el certificado, porque se restaura la misma autoridad de certificación;
- las etiquetas QR siguen sirviendo si el nombre es el mismo: solo hay que mover el registro DNS a la IP nueva.

Se pierde lo registrado después del último respaldo: como mucho, una hora.

**Crear la clave en una instalación que ya existía** (instalada antes de la 1.0.1, o si `mantener` avisa que falta). La crea el administrador del cliente, nunca el proveedor: quien conoce la clave puede abrir la configuración. En el servidor, desde la carpeta del sistema y en una terminal propia (la clave se escribe, no se pasa por archivo ni por chat):

```bash
bash herramientas/instalacion.sh clave-recuperacion
bash herramientas/instalacion.sh guardar-config
```

1. Pide la clave dos veces. Use al menos 12 caracteres; mejor, una frase de cuatro o cinco palabras.
2. Deja la parte privada, protegida con esa clave, en `BACKUP_DIR/configuracion/recuperacion.key`, y la pública en `deploy/recuperacion.pub`.
3. `guardar-config` guarda de inmediato la primera copia cifrada; después se guarda sola en cada despliegue.
4. Guarde la clave en dos lugares fuera del servidor: el gestor de contraseñas de TI y un sobre cerrado con la gerencia.

La clave se puede cambiar con `CONFIRMAR=SI bash herramientas/instalacion.sh clave-recuperacion`; los respaldos anteriores se siguen abriendo con la clave anterior.

**Lo que sí borra los datos:**
- `docker volume rm` sobre los volúmenes `inventario_*`;
- en Docker Desktop, *Troubleshoot › Clean / Purge data* o *Reset to factory defaults*;
- desinstalar Docker Desktop.

Antes de cualquiera de esos, haga una copia con `exportar`.

## 7. Cambiar de dirección o de entorno

- **Otra IP u otro nombre:**
  1. Actualice el registro DNS.
  2. Repita `bash herramientas/instalacion.sh instalar`, o, sin preguntas: `bash herramientas/instalacion.sh sitio <nombre> <IP>` y luego `bash herramientas/desplegar.sh`.
  3. En *Configuración*, cambie la *Dirección del sistema*. Si cambió, reimprima las etiquetas.

  Con un nombre en el DNS, un cambio de IP no cambia las etiquetas.
- **Varias direcciones a la vez,** por ejemplo el nombre interno y la IP: póngalas todas en `sitio`. La primera es la que llevan los correos.
- **Puertos 80 y 443 ocupados por otro sistema:** cambie `HTTP_PORT` y `HTTPS_PORT` en `deploy/.env` y vuelva a correr `sitio`, que agrega el puerto a las direcciones. Mejor libere el 443: con otro puerto los usuarios tienen que escribirlo.
- **Base de datos, Redis o MinIO en otro servidor:** `ORACLE_HOST`, `REDIS_HOST` y `S3_ENDPOINT_URL` en la sección «Conexiones internas» de `deploy/.env`. Use nombres DNS, nunca IP. El correo y el Active Directory se configuran desde la aplicación.
- **Otro entorno, como uno de pruebas:** es otra instalación completa en otro servidor, con su propio nombre (por ejemplo `inventario-pruebas.empresa.local`) y su propia clave de recuperación. Nunca dos instalaciones apuntando a la misma base, al mismo MinIO o a la misma carpeta de respaldos.
- **Mudarse a otro servidor:** es la recuperación de la sección 6, con una copia de `exportar` recién hecha. Después, mueva el registro DNS y apague el servidor viejo.

## 8. Ver los adjuntos en MinIO

Los adjuntos (facturas, actas, fotos) se ven y descargan **desde el sistema**, que respeta los roles y deja auditoría. Para revisar el almacenamiento en sí, la herramienta usa un usuario de MinIO de solo lectura, que puede ver y descargar pero no puede subir ni borrar:

| Tarea | Comando |
|---|---|
| Tamaño y archivos | `bash herramientas/instalacion.sh minio ver` (o `minio ver inventario-adjuntos/activos/LAP00013`) |
| Descargar una carpeta o un archivo | `bash herramientas/instalacion.sh minio descargar inventario-adjuntos/activos/LAP00013 /media/usb` |

Los archivos se guardan como `<tipo>/<dueño>/<nombre almacenado>`, con tipo `activos` (por código del activo), `licencias`, `ingresos` o `eventos` (eventos del kardex: movimientos, mantenimientos, bajas). El nombre original de cada archivo está en el sistema. Lo descargado sale sin cifrar: trátelo como información de la empresa.

La consola web de MinIO solo entra con la cuenta raíz, que puede borrar archivos sin pasar por el sistema. Queda reservada para soporte: `CONFIRMAR=SI bash herramientas/instalacion.sh minio consola`. Atiende solo en el servidor, en `http://localhost:9001`; desde otro equipo, por un túnel SSH. Se cierra sola a los 60 minutos, o antes con `minio cerrar`.

**Consultas a la base (SQL Developer, DBeaver):** `bash herramientas/instalacion.sh oracle consulta` abre Oracle por 60 minutos solo en el servidor (`localhost:1521`, servicio `XEPDB1`), con la cuenta `INVENTARIO_LECTURA` (clave: `ORACLE_READ_PASSWORD` de `deploy/.env`). Desde otro equipo, por un túnel SSH. Solo lee, ve todas las sedes y no ve secretos: las tablas con contraseñas, claves o códigos se leen por sus vistas `LEC_*`, sin esas columnas. La crea `desplegar.sh` y el migrador mantiene sus permisos; se cierra con `oracle cerrar`.

## 9. Actualizar a una versión nueva

1. Antes de la ventana, extraiga el paquete nuevo **encima** de la carpeta de instalación. No trae `deploy/.env` ni `deploy/.env.php`, así que la configuración se conserva. Luego cargue las imágenes sin tocar lo que corre:

   ```bash
   tar -xzf inventario-<nueva>.tar.gz --strip-components=1 -C /opt/inventario
   bash herramientas/desplegar.sh preparar
   ```

2. En la ventana:

   ```bash
   bash herramientas/desplegar.sh
   ```

   Verifica la instalación, respalda la base (si el respaldo no se verifica, no sigue), aplica las migraciones, levanta la versión nueva y comprueba la salud y la red. El sistema queda sin servicio uno o dos minutos.

Antes de empezar, el despliegue comprueba el espacio libre: no sigue con menos de 10 GB y avisa con menos de 25. También comprueba que la hora del servidor no difiera más de 30 segundos de la de Docker, porque los códigos de verificación en dos pasos dependen de la hora.

**Si algo falla a la mitad:** el propio despliegue muestra los comandos para volver atrás. Para levantar de inmediato las imágenes que estaban corriendo:

```bash
bash herramientas/desplegar.sh revertir
```

Si la versión nueva ya había cambiado la base, el mensaje indica además qué respaldo restaurar.

**Volver a la versión anterior otro día:** extraiga el paquete anterior encima de la carpeta y ejecute `bash herramientas/desplegar.sh`. Si la versión nueva cambió la base (lo dicen sus notas), restaure además el respaldo que se hizo al desplegarla. Los datos registrados después de ese respaldo se pierden.

**Imágenes desde el registro del proveedor:** si el paquete no trae `imagenes/`, ponga en `deploy/.env` `REGISTRO=<registro>`, entre con `docker login <registro>` usando el token de solo lectura que entrega el proveedor, y siga los mismos pasos.

## 10. Soporte

Para pedir soporte, envíe:
- la salida de `bash herramientas/instalacion.sh verificar` y de `bash herramientas/instalacion.sh mantener`;
- el número de `VERSION`;
- si hay un error, las últimas líneas de `docker logs inventario-api_php-1`.

**Nunca envíe `deploy/.env`, `deploy/.env.php`, respaldos ni la clave de recuperación:** contienen las claves y los datos.
