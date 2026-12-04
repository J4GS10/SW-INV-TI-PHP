# Versiones

Cambios de cada versión publicada con `herramientas/publicar_version.sh` ([PUBLICAR_VERSION.md](PUBLICAR_VERSION.md)). Cada entrada dice si cambia la base de datos: si cambia, volver a la versión anterior exige restaurar el respaldo del despliegue.

## 1.0.0

Primera versión instalable sin código.

- Inventario de activos, consumibles y licencias; ingresos a bodega con recepción y aprobación; asignaciones, movimientos, mantenimiento, tomas de inventario, bajas y cierre mensual.
- Siete roles con seguridad en la aplicación y en Oracle (VPD), MFA, auditoría del sistema y avisos en vivo.
- Marca configurable por el SUPER_ADMIN: nombre del sistema y de la empresa en correos, MFA y navegador.
- Respaldos cada hora con réplica, restauración y alertas de operación; copia para llevar (`instalacion.sh exportar`).
- Instalación guiada: `instalacion.sh sitio` (nombres coherentes), verificación previa que detiene el despliegue ante errores (nombres, puertos, carpetas, secretos, memoria) y prueba de red y certificado al terminar.
- Consulta de los adjuntos en MinIO con un usuario de solo lectura.
- **Base de datos:** instalación nueva (el migrador crea todo).
