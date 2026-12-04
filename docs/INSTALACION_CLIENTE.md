# Inventario TI: instalación y operación

Este paquete instala una versión de Inventario TI (el número está en `VERSION`). Trae las imágenes ya armadas y lo necesario para operarlas; no trae el código fuente. El uso del software se rige por el contrato de licencia: no se copian, redistribuyen ni modifican las imágenes.

Todos los comandos se ejecutan desde la carpeta de instalación. En Windows, en Git Bash y con `export MSYS_NO_PATHCONV=1`.

## 1. El servidor

| Recurso | Mínimo |
|---|---|
| Sistema | Ubuntu Server 24.04 LTS con Docker Engine (recomendado), o Windows con Docker Desktop y Git for Windows |
| CPU y memoria | 4 núcleos y 8 GB para Docker |
| Disco | 100 GB, más otro disco o una carpeta de red para la copia de los respaldos |
| Red | IP fija y un nombre en el DNS interno (sección 2) |
| Puertos | 443 y 80 (80 solo redirige a 443), abiertos desde la red de los usuarios |

- **Linux:** `sudo systemctl enable --now docker` y agregue al usuario al grupo `docker`.
- **Windows:** en Docker Desktop active *Settings › General › Start Docker Desktop when you sign in*. Sin eso, tras un reinicio el sistema queda caído. Configure además el equipo para que inicie sesión solo o déjelo con la sesión abierta.
- La primera instalación descarga de Docker Hub las imágenes públicas de Oracle XE, Redis, MinIO y Caddy (unos 3 GB). Las del sistema vienen en `imagenes/`.

## 2. Red y DNS (con el área de redes, antes de instalar)

Los usuarios entran con el navegador a `https://<nombre>`, por ejemplo `https://inventario.empresa.local`. Las etiquetas QR y los enlaces de los correos llevan esa dirección, así que debe ser estable.

1. **IP fija del servidor.** Resérvela en el DHCP, ligada a la MAC de la tarjeta con la que va a quedar el servidor (cable o Wi-Fi: si cambia de tarjeta, cambia de IP), o asígnela estática.
2. **Nombre en el DNS interno.** Un registro A con el nombre elegido hacia esa IP.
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
   - **Sin DNS:** se puede entrar por la IP (`https://10.0.0.50`). Funciona, pero si la IP cambia hay que reimprimir las etiquetas.
3. **Firewall del servidor.** Permita la entrada a 80 y 443 desde la red interna:
   - Windows (PowerShell como administrador), con la red del equipo en perfil *Dominio* o *Privado*, no *Público*:

     ```powershell
     New-NetFirewallRule -DisplayName "Inventario TI" -Direction Inbound -Protocol TCP -LocalPort 80,443 -Action Allow -Profile Domain,Private
     ```

   - Ubuntu: `sudo ufw allow 80,443/tcp`.
4. **Otras redes o VLAN.** Si los usuarios, el Wi-Fi o los teléfonos están en otra VLAN, el firewall interno debe permitirles llegar a esa IP por 443.

## 3. Instalar

1. Extraiga el paquete en una carpeta fija, por ejemplo `/opt/inventario` (en Windows, `/c/inventario`), y compruébelo. Esa carpeta es la instalación: las actualizaciones se extraen encima.

   ```bash
   mkdir -p /opt/inventario
   tar -xzf inventario-<versión>.tar.gz --strip-components=1 -C /opt/inventario
   cd /opt/inventario && sha256sum -c SHA256SUMS
   ```

2. Genere la configuración con claves aleatorias y fije los nombres por los que se entra. Ponga primero el nombre principal; agregar la IP sirve de respaldo si el DNS falla.

   ```bash
   bash herramientas/generar_env.sh
   bash herramientas/instalacion.sh sitio inventario.empresa.local 10.0.0.50
   ```

   `sitio` deja coherentes de una vez el nombre, los orígenes permitidos para iniciar sesión, la dirección de los correos y el certificado. Si se edita a mano y queda algo incoherente, el despliegue se detiene y dice qué corregir.

   Edite en `deploy/.env` el resto de las secciones «EDITAR»: empresa, zona horaria, `BACKUP_DIR` y `BACKUP_REPLICA_DIR`. **Guarde `deploy/.env` y `deploy/.env.php` en un gestor de contraseñas:** sin sus claves, los respaldos y los datos cifrados no se pueden leer.

3. Verifique y despliegue:

   ```bash
   bash herramientas/instalacion.sh verificar
   bash herramientas/desplegar.sh
   ```

   `verificar` revisa todo lo que haría fallar el arranque, sin cambiar nada, y `desplegar.sh` la vuelve a correr al empezar. Revisa:
   - secretos y coherencia de los nombres;
   - que cada nombre resuelva a este equipo y que cada IP sea suya;
   - que los puertos 80 y 443 no los ocupe otro programa (IIS, otro servidor web);
   - que las carpetas de respaldo existan y se pueda escribir en ellas;
   - memoria, CPU y arranque automático de Docker.

   Con errores `[XX]` no se despliega. Los avisos `[!!]` se leen y se resuelven.

   El despliegue carga las imágenes, crea la base, la seguridad y la cuenta raíz, y termina entrando por cada nombre como lo haría un equipo de la red. Contraseña temporal de `sa`, que se muestra una sola vez:

   ```bash
   docker logs inventario-migrador-1 2>&1 | grep "contraseña temporal"
   ```

4. **Certificado.** El sistema tiene su propia autoridad de certificación. Para que los navegadores no avisen, instale su raíz en los equipos:

   ```bash
   bash herramientas/instalacion.sh certificado
   ```

   Deja `caddy-raiz.crt` y muestra su huella.
   - **Equipos con Windows:** se distribuye por GPO, en *Configuración del equipo › Directivas › Configuración de Windows › Configuración de seguridad › Directivas de clave pública › Entidades de certificación raíz de confianza › Importar*.
   - **Firefox:** directiva `Certificates › ImportEnterpriseRoots`.
   - **Teléfonos:** se instala a mano como certificado de CA.

5. **Compruébelo desde otro equipo de la red y desde un teléfono en el Wi-Fi de la oficina:**
   - `nslookup inventario.empresa.local` responde la IP del servidor;
   - `https://inventario.empresa.local/health` muestra `ok`, sin aviso de certificado.

   Si abre en el servidor pero no desde otro equipo, revise el firewall (2.3) o la VLAN (2.4).

6. **Configuración inicial.**
   - `sa` entra, cambia la contraseña y configura el MFA.
   - En *Configuración* escribe el nombre del sistema, el de la empresa, el logo y la *Dirección del sistema*, que es la que llevan los QR.
   - Después crea las cuentas, empezando por **dos** administradores de TI.

## 4. Operar

| Tarea | Comando |
|---|---|
| Estado y prueba de humo | `bash herramientas/desplegar.sh estado` |
| Revisar la instalación (no cambia nada) | `bash herramientas/instalacion.sh verificar` |
| Probar el acceso por cada nombre | `bash herramientas/instalacion.sh red` |
| Aplicar un cambio de `deploy/.env` | `bash herramientas/desplegar.sh` |
| Ver errores de la API | `docker logs inventario-api_php-1 --tail 100` |
| Acceso de emergencia de `sa` | `docker exec -it inventario-api_php-1 php bin/console app:acceso-emergencia <usuario> --confirmar=<usuario> --motivo="<por qué>" --operador="<quién>"` |

## 5. Respaldos

**Automáticos, sin intervención:**

| Qué | Cada cuánto | Dónde |
|---|---|---|
| Base de datos (Data Pump verificado) | 60 minutos. Guarda todos los de las últimas 48 horas y uno por día hasta 14 días | `BACKUP_DIR/oracle` |
| Adjuntos | Cada archivo apenas se sube | `BACKUP_DIR/minio` |
| Copia de los dos fuera del disco principal | Cada minuto | `BACKUP_REPLICA_DIR` (otro disco o carpeta de red) o `BACKUP_REPLICA_REMOTE` (remoto de rclone: SFTP, SMB, S3) |

Si un respaldo falla o se atrasa, el sistema avisa a los administradores en pantalla y, con correo configurado, por email.

**A mano:**

| Tarea | Comando |
|---|---|
| Respaldo inmediato de la base, verificado | `bash herramientas/desplegar.sh respaldar` |
| Copia para llevar (disco externo, NAS): base recién respaldada, adjuntos, sumas e instrucciones | `bash herramientas/instalacion.sh exportar /media/usb` |
| Restaurar la base (reemplaza la base completa; antes respalda la actual) | `CONFIRMAR=SI bash herramientas/desplegar.sh restaurar inventario_AAAAMMDD_HHMMSS.dmp` (el archivo, en `BACKUP_DIR/oracle`) |
| Volver a subir los adjuntos desde `BACKUP_DIR/minio` | `bash herramientas/instalacion.sh restaurar-adjuntos` |

Recomendaciones:
- Haga una copia con `exportar` al menos una vez al mes y guárdela fuera del edificio.
- Pruebe una restauración una vez, recién instalado y antes de cargar datos reales.
- Un respaldo solo se lee con el `deploy/.env` y el `deploy/.env.php` de esta instalación: guárdelos aparte.

## 6. Cambiar de dirección, de servidor o de entorno

- **Otra IP u otro nombre.**
  1. Actualice el registro DNS y corra `bash herramientas/instalacion.sh sitio <nombre nuevo> [<IP nueva>]`.
  2. Corra `bash herramientas/desplegar.sh`.
  3. En *Configuración*, cambie la *Dirección del sistema*. Si cambió, reimprima las etiquetas.

  Con un nombre en el DNS, un cambio de IP solo requiere actualizar el registro y el paso 1.
- **Varias direcciones a la vez,** por ejemplo el nombre interno y la IP: póngalas todas en `sitio`. La primera es la que llevan los correos.
- **Puertos 80 y 443 ocupados por otro sistema:** cambie `HTTP_PORT` y `HTTPS_PORT` en `deploy/.env` y vuelva a correr `sitio`, que agrega el puerto a las direcciones. Mejor libere el 443: con otro puerto los usuarios tienen que escribirlo.
- **Base de datos, Redis o MinIO en otro servidor:** `ORACLE_HOST`, `REDIS_HOST` y `S3_ENDPOINT_URL` en la sección «Conexiones internas» de `deploy/.env`. Use nombres DNS, nunca IP. El correo y el Active Directory se configuran desde la aplicación.
- **Otro entorno, como uno de pruebas:** es otra instalación completa en otro servidor, con su propio nombre (por ejemplo `inventario-pruebas.empresa.local`) y su propio `deploy/.env` generado con `generar_env.sh`. Nunca dos instalaciones apuntando a la misma base o al mismo MinIO.
- **Mudarse a otro servidor:**
  1. Haga una copia con `exportar`.
  2. Instale el mismo paquete en el servidor nuevo con **el mismo** `deploy/.env` y `deploy/.env.php`.
  3. Despliegue y restaure la base y los adjuntos (sección 5).
  4. Mueva el registro DNS al servidor nuevo.

## 7. Ver los adjuntos en MinIO

Los adjuntos (facturas, actas, fotos) se ven y descargan **desde el sistema**, que respeta los roles y deja auditoría. Para revisar el almacenamiento en sí, la herramienta usa un usuario de MinIO de solo lectura, que puede ver y descargar pero no puede subir ni borrar:

| Tarea | Comando |
|---|---|
| Tamaño y archivos | `bash herramientas/instalacion.sh minio ver` (o `minio ver inventario-adjuntos/activos/LAP00013`) |
| Descargar una carpeta o un archivo | `bash herramientas/instalacion.sh minio descargar inventario-adjuntos/activos/LAP00013 /media/usb` |

Los archivos se guardan como `<tipo>/<dueño>/<nombre almacenado>`, con tipo `activos` (por código del activo), `licencias`, `ingresos` o `eventos` (eventos del kardex: movimientos, mantenimientos, bajas). El nombre original de cada archivo está en el sistema. Lo descargado sale sin cifrar: trátelo como información de la empresa.

La consola web de MinIO solo entra con la cuenta raíz, que puede borrar archivos sin pasar por el sistema. Queda reservada para soporte: `CONFIRMAR=SI bash herramientas/instalacion.sh minio consola`. Atiende solo en el servidor, en `http://localhost:9001`; desde otro equipo, por un túnel SSH. Se cierra sola a los 60 minutos, o antes con `minio cerrar`.

## 8. Actualizar a una versión nueva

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

**Volver a la versión anterior:** extraiga el paquete anterior encima de la carpeta y ejecute `bash herramientas/desplegar.sh`. Si la versión nueva cambió la base (lo dicen sus notas), restaure además el respaldo que se hizo al desplegarla. Los datos registrados después de ese respaldo se pierden.

**Imágenes desde el registro del proveedor:** si el paquete no trae `imagenes/`, ponga en `deploy/.env` `REGISTRO=<registro>`, entre con `docker login <registro>` usando el token de solo lectura que entrega el proveedor, y siga los mismos pasos.

## 9. Soporte

Para pedir soporte, envíe:
- la salida de `bash herramientas/instalacion.sh verificar` y de `bash herramientas/desplegar.sh estado`;
- el número de `VERSION`;
- si hay un error, las últimas líneas de `docker logs inventario-api_php-1`.

**Nunca envíe `deploy/.env`, `deploy/.env.php` ni respaldos:** contienen las claves y los datos.
