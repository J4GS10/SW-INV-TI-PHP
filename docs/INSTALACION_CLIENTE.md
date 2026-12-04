# Inventario TI: instalación y actualización

Este paquete instala una versión de Inventario TI (el número está en `VERSION`). Trae las imágenes ya armadas y lo necesario para operarlas; no trae el código fuente. El uso del software se rige por el contrato de licencia: no se copian, redistribuyen ni modifican las imágenes.

## 1. El servidor

| Recurso | Mínimo |
|---|---|
| Sistema | Ubuntu Server 24.04 LTS con Docker Engine (recomendado), o Windows con Docker Desktop y Git for Windows |
| CPU y memoria | 4 núcleos y 8 GB |
| Disco | 100 GB, más otro disco o una carpeta de red para la copia de los respaldos |
| Red | IP fija y un nombre en el DNS interno, por ejemplo `inventario.empresa.local` |
| Puertos | 443 (y 80, que redirige a 443) abiertos desde la red interna |

- **Linux:** `sudo systemctl enable --now docker` y agregue al usuario al grupo `docker`.
- **Windows:** en Docker Desktop active *Start Docker Desktop when you sign in*. Los comandos se ejecutan en Git Bash, con `export MSYS_NO_PATHCONV=1`.
- La primera instalación descarga de Docker Hub las imágenes públicas de Oracle XE, Redis, MinIO y Caddy (unos 3 GB). Las del sistema vienen en `imagenes/`.

## 2. Instalar

1. Extraiga el paquete en una carpeta fija, por ejemplo `/opt/inventario` (en Windows, `/c/inventario` en Git Bash), y compruébelo. Esa carpeta es la instalación: las actualizaciones se extraen encima.

   ```bash
   mkdir -p /opt/inventario
   tar -xzf inventario-<versión>.tar.gz --strip-components=1 -C /opt/inventario
   cd /opt/inventario && sha256sum -c SHA256SUMS
   ```

2. Genere la configuración con claves aleatorias:

   ```bash
   bash herramientas/generar_env.sh
   ```

   Edite en `deploy/.env` las secciones marcadas «EDITAR»: nombre del sitio, empresa, zona horaria y carpetas de respaldo. **Guarde `deploy/.env` y `deploy/.env.php` en un gestor de contraseñas:** sin sus claves, los respaldos y los datos cifrados no se pueden leer.

3. Despliegue:

   ```bash
   bash herramientas/desplegar.sh
   ```

   Carga las imágenes, crea la base, la seguridad y la cuenta raíz, y termina con una prueba de humo. Contraseña temporal de `sa`, que se muestra una sola vez:

   ```bash
   docker logs inventario-migrador-1 2>&1 | grep "contraseña temporal"
   ```

4. **Certificado.** Caddy crea su propia autoridad de certificación. Para que los navegadores no avisen, distribuya su raíz a los equipos (por GPO en *Entidades de certificación raíz de confianza*):

   ```bash
   docker exec inventario-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > caddy-root.crt
   ```

5. **Configuración inicial.** `sa` entra, cambia la contraseña y configura el MFA. En *Configuración* escribe el nombre del sistema, el nombre de la empresa y el logo, y luego crea las cuentas, empezando por **dos** administradores de TI.

## 3. Operar

| Tarea | Comando |
|---|---|
| Estado y prueba de humo | `bash herramientas/desplegar.sh estado` |
| Respaldo inmediato y verificado | `bash herramientas/desplegar.sh respaldar` |
| Restaurar un respaldo (reemplaza la base completa; antes respalda la actual) | `CONFIRMAR=SI bash herramientas/desplegar.sh restaurar inventario_AAAAMMDD_HHMMSS.dmp` (el archivo, en `BACKUP_DIR/oracle`) |
| Aplicar un cambio de `deploy/.env` | `bash herramientas/desplegar.sh` |
| Ver errores de la API | `docker logs inventario-api_php-1 --tail 100` |
| Acceso de emergencia de `sa` | `docker exec -it inventario-api_php-1 php bin/console app:acceso-emergencia <usuario> --confirmar=<usuario> --motivo="<por qué>" --operador="<quién>"` |

El servicio de respaldos guarda la base cada 60 minutos en `BACKUP_DIR` y la copia en `BACKUP_REPLICA_DIR`. Pruebe una restauración una vez, recién instalado y antes de cargar datos reales.

## 4. Actualizar a una versión nueva

1. Antes de la ventana, extraiga el paquete nuevo **encima** de la carpeta de instalación. No trae `deploy/.env` ni `deploy/.env.php`, así que la configuración se conserva. Luego cargue las imágenes sin tocar lo que corre:

   ```bash
   tar -xzf inventario-<nueva>.tar.gz --strip-components=1 -C /opt/inventario
   bash herramientas/desplegar.sh preparar
   ```

2. En la ventana:

   ```bash
   bash herramientas/desplegar.sh
   ```

   Respalda la base (si el respaldo no se verifica, no sigue), aplica las migraciones, levanta la versión nueva y comprueba la salud. El sistema queda sin servicio uno o dos minutos.

**Volver a la versión anterior:** extraiga el paquete anterior encima de la carpeta y ejecute `bash herramientas/desplegar.sh`. Si la versión nueva cambió la base (lo dicen sus notas), restaure además el respaldo que se hizo al desplegarla. Los datos registrados después de ese respaldo se pierden.

**Imágenes desde el registro del proveedor:** si el paquete no trae `imagenes/`, ponga en `deploy/.env` `REGISTRO=<registro>`, entre con `docker login <registro>` usando el token de solo lectura que entrega el proveedor, y siga los mismos pasos.

## 5. Soporte

Para pedir soporte, envíe la salida de `bash herramientas/desplegar.sh estado`, el número de `VERSION` y, si hay un error, las últimas líneas de `docker logs inventario-api_php-1`. **Nunca envíe `deploy/.env`, `deploy/.env.php` ni respaldos:** contienen las claves y los datos.
