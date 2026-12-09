# Publicar una versión para un cliente

Al cliente se le instala una **versión**, no el repositorio: imágenes ya armadas, compose, scripts de operación y el manual [INSTALACION_CLIENTE.md](INSTALACION_CLIENTE.md), que viaja como `LEEME.md`. El código, las pruebas, la documentación interna y el historial de Git no salen de aquí.

## Reglas

- **Un solo código para todos los clientes.** Lo que cambia entre clientes va en la configuración (nombre del sistema, empresa, logo, `deploy/.env`), nunca en una rama propia.
- **Número de versión `MAYOR.MENOR.PARCHE`.**
  - PARCHE: correcciones y parches de seguridad, sin cambios de base.
  - MENOR: funciones nuevas, que pueden traer migraciones compatibles con la versión anterior.
  - MAYOR: cambios que exigen pasos del cliente.
- **Una versión publicada no se rehace.** Si algo salió mal, se publica la siguiente.
- **Cada versión sale de un commit,** que queda en la etiqueta `org.opencontainers.image.revision` de las imágenes. Se marca con `git tag -a v<versión>` y sus cambios se anotan en [VERSIONES.md](VERSIONES.md), incluido si cambia la base.
- **Antes de publicarla, se prueba como siempre:** la suite completa con `pruebas_produccion.sh` y la prueba por roles en producción.

## Armarla

Desde `backend`, con el árbol limpio:

```bash
bash herramientas/publicar_version.sh 1.0.0
```

1. Construye `inventario-php:1.0.0` (target `prod`, sin `tests/`) e `inventario-frontend:1.0.0` (compilado, sin mapas de fuente) y revisa que no lleven código de más.
2. Deja en `dist/`, fuera de Git:
   - la carpeta `inventario-1.0.0/`: compose, Caddyfile, plantillas de `.env`, scripts de Oracle y respaldos, `desplegar.sh`, `instalacion.sh` (instalación guiada, verificación, red, respaldos, recuperación, mantenimiento y MinIO), `generar_env.sh`, `migrar_bucket.sh`, `VERSION`, `LEEME.md`, `imagenes/*.tar` y `SHA256SUMS`;
   - el archivo `inventario-1.0.0.tar.gz`, que es lo que se entrega.

El aviso de inactividad de la interfaz queda en 120 minutos, que es el valor por defecto de `SESSION_IDLE_TIMEOUT_MINUTES`. La API aplica el valor del cliente igual; solo el aviso previo de la pantalla queda fijo.

## Entregarla

- **Archivo:** se entrega `inventario-<versión>.tar.gz` por un medio privado, junto con su SHA-256. Funciona aunque el servidor del cliente no tenga Internet hacia el registro.
- **Registro privado:** por ejemplo, GitHub Container Registry privado.
  1. Publicar las imágenes:

     ```bash
     docker login ghcr.io
     REGISTRO=ghcr.io/<cuenta> SUBIR=SI SIN_IMAGENES=SI bash herramientas/publicar_version.sh 1.0.1
     ```

  2. El cliente pone `REGISTRO=ghcr.io/<cuenta>` en su `deploy/.env` y entra con un token **de solo lectura**, uno por cliente.
  3. Si no renueva el mantenimiento, se revoca su token: lo instalado sigue funcionando, pero no recibe versiones nuevas.

## Instalarla o actualizarla

Lo hace el cliente o el proveedor por acceso remoto, siguiendo [INSTALACION_CLIENTE.md](INSTALACION_CLIENTE.md). `desplegar.sh` detecta solo que está en un paquete, porque no hay `docker/Dockerfile`:

- en vez de construir, carga o baja las imágenes de `VERSION` y deja `IMAGEN_PHP` e `IMAGEN_FRONTEND` en el `deploy/.env` del cliente;
- el resto (respaldo verificado, migrador, prueba de humo y salud) es igual que aquí.

`desplegar.sh preparar` carga las imágenes antes de la ventana sin tocar lo que corre.

## Protección del código

- La interfaz va compilada y minificada.
- La API es PHP: quien administre el servidor puede leer los archivos dentro del contenedor. Lo que la protege es el contrato de licencia (prohíbe copiar, modificar e ingeniería inversa) y que el repositorio nunca se entrega.
- Si un cliente exige el código como garantía, se deposita con un tercero (escrow) y solo se le entrega en los casos que fije el contrato.
