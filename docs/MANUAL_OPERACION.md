# Manual breve de operación

## Quién hace qué

| Rol | Tarea |
|---|---|
| Administrador del sistema (`SUPER_ADMIN`) | Usuarios, configuración, logo, directorio, MFA y auditoría. No ve datos de negocio ni crea sedes, departamentos o cargos: eso es de TI. |
| Administrador de seguridad (`ADMIN_SEGURIDAD`) | Consulta usuarios, sesiones y auditoría, y puede cerrar sesiones. No modifica cuentas. |
| Administrador de TI (`ADMIN_TI`) | Inventario, catálogos, aprobaciones y cierre mensual. Nadie aprueba lo que pidió. |
| Técnico (`TECNICO`) | Confirmar ingresos, completar series, movimientos, mantenimiento y tomas. Sin costos. |
| Auditor (`AUDITOR`) | Lectura del inventario y de la auditoría. |
| Consulta (`CONSULTA`) | Lectura del inventario. Sin costos ni personas. |
| Compras y Contabilidad (`COMPRAS`) | Ingresos, proveedores, stock y asignaciones, cierre mensual y exportes. No opera el inventario. |

Para aprobar bajas y diferencias hacen falta **al menos dos** administradores de TI.

## Funciones adicionales

Para que una cuenta haga algo más que su rol: *Usuarios y accesos → Editar → Funciones adicionales*. Solo las asigna el administrador del sistema.

| Función | Quién la puede recibir | Qué no incluye |
|---|---|---|
| Consultar el inventario | Compras | Modificar, mover o dar mantenimiento |
| Exportar reportes | Técnico, Consulta | Costos, datos de personas y reportes contables |
| Registrar empleados | Técnico, Consulta, Compras | Salidas, documento de identidad y unir registros |
| Registrar equipos | Técnico | Costos e importación masiva |
| Gestionar marcas y modelos | Técnico, Compras | Unir, eliminar y los demás catálogos |
| Gestionar edificios y áreas | Técnico | Países, ciudades y sedes; eliminar |
| Gestionar consumibles | Técnico | Costos, ajustes de existencias y eliminar |
| Aprobar solicitudes | Técnico, Compras | Las que pidió la misma persona |

Valen solo en las sedes de la cuenta y rigen de inmediato. Si la persona necesita casi todas, lo que corresponde es cambiarle el rol. Revíselas cada cierto tiempo: la lista de usuarios marca qué cuentas tienen funciones.

## Varias cuentas con el mismo correo

Cada cuenta tiene su usuario, su contraseña y su segundo factor, aunque compartan buzón.

- **Correo del empleado:** único. Identifica a la persona en Microsoft, Google y el directorio.
- **Correo de avisos de la cuenta:** opcional y repetible. Se cambia en *Usuarios y accesos → Editar*; el administrador del sistema cambia el suyo en *Seguridad de la cuenta*.
- **Otra cuenta de administración:** *Nuevo usuario → Cuenta de administración sin empleado*. Conviene tener al menos dos cuentas de administrador del sistema.

Quien controle un buzón compartido puede pedir el cambio de contraseña de todas sus cuentas. Por eso estas cuentas usan la aplicación de autenticación. Al salir la persona, cambie el correo de avisos de las cuentas que lo usaban o desactívelas.

## Primeros pasos en una instalación nueva

1. **Administrador del sistema (`sa`):** al entrar ve *Designe al responsable de TI*. Escribe nombre, apellido, correo y usuario. El sistema crea la cuenta de administrador de TI con su departamento y su cargo, y muestra una sola vez la contraseña temporal. Puede usar el mismo correo de la cuenta `sa`.
2. **Responsable de TI:** cambia la contraseña, activa la verificación en dos pasos y sigue la guía *Puesta en marcha* de *Mis tareas*: sedes, departamentos, modelos, empleados y primer equipo. La guía desaparece al completarse.
3. **Administrador del sistema:** da cuenta a los empleados que TI ya registró, desde *Usuarios y accesos*.

Los departamentos y cargos se administran en *Departamentos*, o se agregan al registrar a un empleado.

## Ingreso a bodega

1. **Compras** abre *Ingresos a bodega → Nuevo ingreso*, indica proveedor, factura, productos, cantidades y costos, y adjunta la hoja.
2. **TI** recibe el aviso, abre el ingreso, cuenta lo que llegó y clasifica cada línea como activo, consumible, licencia o no inventariable.
3. Sin diferencias, el ingreso entra al inventario. Con diferencias, **otro** administrador de TI lo aprueba o lo rechaza; hasta entonces no entra nada.
4. **Compras** descarga el *acta de recibido*.
5. **El técnico** abre *Por completar*, captura la serie con el lector y las especificaciones, e imprime las etiquetas.

Un activo por completar no se puede asignar ni aparece como esperado en una toma.
El ingreso a bodega es la única vía normal de entrada. Hay dos excepciones, ambas del administrador de TI:- **Nuevo activo:** solo para equipos sin factura, como una donación.- **Importar desde Excel:** solo para la carga inicial; deja de estar disponible con el primer cierre mensual.

## Baja por pérdida o robo

En la ficha o en el menú de la fila del activo, use *Reportar pérdida o robo* (administrador de TI): no hace falta registrar una devolución. Al aprobarse, la custodia se cierra y queda anotada en el kardex.

## Cierre mensual

Compras y Contabilidad consulta el cierre en cualquier momento. Un administrador de TI lo congela con *Cerrar el mes*, solo cuando el mes terminó. Después de eso sus cifras ya no cambian.

## Toma de inventario con muchos activos

Una toma de hasta 500 activos esperados se cierra al momento. Una mayor pasa a *Cerrando* y el worker la termina en el siguiente minuto. Si falla, sigue en *Cerrando*, queda en el registro `toma.cierre_fallido` y se reintenta sola.

## Exportar activos

El exporte usa los filtros de la pantalla. Si el resultado supera 10.000 filas, el sistema lo indica y pide acotar con filtros: nunca entrega un archivo incompleto sin avisar.

## Logo

En *Configuración*, use *Subir imagen* (PNG, JPG, WebP o GIF de hasta 2 MB). También puede elegir *Usar un enlace*: debe empezar con `https://` y mostrar una imagen; si no, el sistema lo indica y no lo guarda.

## Respaldos

- `bash herramientas/desplegar.sh respaldar` hace un respaldo verificado. Es obligatorio antes de cada despliegue.
- El servicio `backup_db` respalda cada 60 minutos: en el peor caso se pierde hasta una hora de datos.
- `BACKUP_REPLICA_DIR` apunta a otro disco (`D:`) de este equipo. Protege si falla el disco principal, no si se daña o se pierde el equipo.
- Un destino de red para la segunda copia se define en *Estado del sistema*: [INSTALACION_CLIENTE.md](INSTALACION_CLIENTE.md), sección 5.
- Para restaurar: `CONFIRMAR=SI` con `deploy/backup/restaurar_db.sh <archivo.dmp>`; después se levantan `migrador`, `api_php` y `worker_php`.

## Nombre del sistema

En *Configuración › Identidad*, el SUPER_ADMIN escribe el nombre del sistema. Con el nombre de la empresa firma el pie y el asunto de los correos, la app autenticadora, el remitente (si la cuenta de servicio no fija uno) y la pestaña del navegador. Vacío: «Inventario TI». La app autenticadora toma el nombre nuevo solo en las cuentas que configuran el MFA después del cambio.

## Cambiar el bucket de adjuntos

Con una ventana aprobada, desde `backend`:

```bash
CONFIRMAR=SI OPERADOR="<quién>" bash herramientas/migrar_bucket.sh <bucket-nuevo>
```

- Hace un respaldo, detiene la API, el worker y el espejo de MinIO, crea el bucket nuevo, copia los archivos y compara el SHA-256 de cada uno. Solo si todos coinciden apunta los registros al bucket nuevo, en una transacción auditada.
- Si algo falla antes de ese paso, vuelve solo como estaba. Queda una copia de `deploy/.env` (`.env.antes-bucket-<fecha>`, fuera de Git).
- El bucket anterior queda intacto y la API solo lo lee (`S3_BUCKET_ANTERIOR`): así un respaldo de la base anterior a la migración sigue abriendo sus adjuntos. Se borra a mano cuando ya no haya respaldos que lo nombren.
- El espejo de respaldo de MinIO pasa a la carpeta del bucket nuevo; la del anterior se conserva.

## Acceso de emergencia

Se usa cuando nadie puede entrar como SUPER_ADMIN para restablecer un MFA: teléfono y códigos de recuperación perdidos, o todas esas cuentas bloqueadas. Cualquier otra cuenta la recupera un SUPER_ADMIN desde *Usuarios* (*Restablecer MFA*).

- Para prevenirlo, tenga **dos cuentas SUPER_ADMIN** de personas distintas, cada una con su MFA y sus códigos de recuperación impresos y guardados fuera del equipo.
- Si aun así se pierde el acceso, quien administra el equipo del sistema ejecuta:

  ```
  docker exec -it inventario-api_php-1 php bin/console app:acceso-emergencia <usuario> \
      --confirmar=<usuario> --motivo="<por qué>" --operador="<quién lo ejecuta>"
  ```

- Quita el MFA, los códigos de recuperación, los equipos recordados, las sesiones abiertas y los bloqueos. En el siguiente ingreso el sistema obliga a configurar un MFA nuevo.
- Con `--contrasena-temporal` emite además una contraseña temporal, que se muestra una sola vez y debe cambiarse al entrar. Úsela solo si también se perdió la clave.
- Solo sirve para cuentas SUPER_ADMIN activas. El motivo (mínimo 10 caracteres) y el operador son obligatorios.
- Queda en la *Auditoría del sistema* como `EMERGENCY_ACCESS_RESET`, con motivo y operador. Revise ese registro después de cada uso.
- Solo puede ejecutarlo quien tiene acceso de administrador al equipo donde corre el sistema: proteja ese acceso como el de la propia base de datos.

## Vulnerabilidades nuevas

Siempre aparecen: ningún sistema queda seguro para siempre. Lo que protege es enterarse y corregir rápido.

- **Aviso:** GitHub revisa cada día las dependencias y todas las imágenes, también las de terceros (`.github/workflows/seguridad.yml`) y avisa si algo falla. Dependabot propone las actualizaciones cada semana.
- **Corrección:** se actualiza la dependencia, pasa la suite, se publica una versión de parche y se despliega. Plazo recomendado: críticas, 2 días; altas, una semana; el resto, en la versión siguiente.
- **Servidor:** actualizaciones de seguridad del sistema operativo activas y Docker al día.

## Cuando la base se llena

Oracle XE admite 12 GB de datos. Los adjuntos no cuentan: están en el almacén de archivos, que solo depende del disco. El consumo está en *Estado del sistema*, con aviso al 80 %.

**Cuánto dura** (cálculo prudente: 10 KB por operación, cuando lo medido es cerca de la mitad; 250 días de trabajo al año):

| Operaciones al día | Hasta el aviso (80 %) | Hasta el tope |
| --- | --- | --- |
| 50 | 75 años | 95 años |
| 200 | 19 años | 24 años |
| 1.000 | 4 años | 5 años |

Es una estimación: el dato bueno es el porcentaje de *Estado del sistema*, anotado una vez al mes.

**Al llegar al tope** (comprobado llenando una base): no se pierde nada. Se puede consultar y borrar, pero los registros nuevos empiezan a fallar con `ORA-12954`. Lo borrado deja sitio para registros nuevos de la misma tabla.

1. **Al 80 %: limitar la auditoría**, que es lo que más crece. Es una decisión de la empresa, porque borra historia:
   1. Haga un respaldo (`bash herramientas/desplegar.sh respaldar`) y guarde ese `.dmp` fuera del servidor: es el archivo histórico.
   2. Ponga en `deploy/.env` los días que se conservan, por ejemplo `AUDIT_RETENTION_DAYS=1825` (5 años; mínimo 365), y ejecute `bash herramientas/desplegar.sh`.
   3. El porcentaje no baja enseguida: el espacio liberado se reutiliza, y la base deja de crecer.
2. **Si aun así no alcanza: pasar a una edición con licencia** (Oracle Standard Edition 2), sin el tope de 12 GB. Se crea la base, se carga el último respaldo con Data Pump y se cambia la conexión (`ORACLE_HOST`) en `deploy/.env`. Los datos y la aplicación son los mismos, pero es un proyecto: se ensaya antes, y los respaldos se adaptan a esa base.

El kardex, los movimientos y los activos no se borran nunca.

## Alertas

El worker revisa cada 5 minutos respaldos, réplica, disco, tamaño de la base, correos, tomas, que haya dos administradores de TI y que no queden cuentas de prueba activas. Un problema aparece como aviso a los administradores y, si hay SMTP, por correo una vez al día. Queda en la auditoría al abrirse y al cerrarse.

Dos avisos se resuelven con cuentas, no en el servidor: *menos de dos personas que puedan aprobar* y *sedes con una sola persona que puede aprobar*. El administrador del sistema crea otro ADMIN_TI o da a una cuenta la función *Aprobar solicitudes*, con acceso a esas sedes.

Si aparece *La auditoría no coincide con su sello*, alguien cambió registros por fuera de la aplicación. No borre nada: haga un respaldo, ejecute `docker exec inventario-api_php-1 php bin/console app:audit:verify` para ver el tramo afectado y compárelo con un respaldo anterior.

## Acceso desde la red local

- Dirección: `https://<IP del equipo>`. El navegador avisa del certificado mientras el equipo no tenga instalada la raíz de la CA privada de Caddy.
- Si la IP cambia (por ejemplo, de cable a wifi), actualice `DOMAIN`, `BACKEND_CORS_ORIGINS`, `FRONTEND_BASE_URL` y `TLS_DEFAULT_SNI` en `deploy/.env`, y ejecute `bash herramientas/desplegar.sh subir`. `DOMAIN` y `BACKEND_CORS_ORIGINS` admiten varias direcciones.
- El sistema funciona mientras este equipo y Docker estén encendidos.

### Nombre formal: `inventario.lombardi.group`

El nombre formal es `https://inventario.lombardi.group`. Con él se arman los QR de las etiquetas (*Configuración → Dirección del sistema*). El servidor ya lo atiende con su certificado (está en `DOMAIN` y `BACKEND_CORS_ORIGINS`); falta que la red lo conozca.

1. **IP fija del servidor.** Reserve la IP del equipo en el DHCP, ligada a su MAC (Wi-Fi o cable, la tarjeta con la que va a quedar), para que no cambie.
   - Servidor de Windows: consola *DHCP* → el ámbito → *Reservas* → *Nueva reserva*.
   - Router: *DHCP* → *Reserva de dirección* o *IP estática*.
2. **Registro DNS.** Cree un registro A con el nombre `inventario` en la zona `lombardi.group`, que apunte a esa IP.
   - DNS de Active Directory: una zona dedicada `inventario.lombardi.group` con su registro A (no la zona completa `lombardi.group`, que dejaría sin resolver el sitio y el correo de la empresa dentro de la oficina). Paso a paso, validación, certificado por GPO, reversión y registro del cambio: [DNS_ACTIVE_DIRECTORY.md](DNS_ACTIVE_DIRECTORY.md).
   - Router con DNS local: *DNS local*, *DNS estático* o *Host local* → `inventario.lombardi.group` → la IP.
   - Si `lombardi.group` es un dominio público de la empresa, el registro A también puede ir en su proveedor de DNS, aun con la IP privada: dentro de la oficina abre y desde afuera no lleva a nada.
3. **Validarlo** desde un equipo de la red:
   - `nslookup inventario.lombardi.group` (o, en PowerShell, `Resolve-DnsName inventario.lombardi.group`) debe responder la IP del servidor.
   - En el navegador, `https://inventario.lombardi.group/health` debe responder `ok`.
   - En el teléfono, conectado al mismo Wi-Fi, abrir `https://inventario.lombardi.group`; escanear el QR de una etiqueta nueva debe abrir la ficha.
   - El aviso de certificado desaparece al instalar la raíz de la CA privada en cada equipo ([puesta en marcha](PUESTA_EN_MARCHA.md#6-certificado-con-la-ca-privada)).
4. **Cuando valide:** en `deploy/.env` ponga `FRONTEND_BASE_URL=https://inventario.lombardi.group` y `TLS_DEFAULT_SNI=inventario.lombardi.group` (los enlaces de los correos y el regreso del inicio con Microsoft o Google) y ejecute `bash herramientas/desplegar.sh subir`. Reimprima las etiquetas una vez. Desde ahí, si la IP cambia, solo se actualiza el registro DNS.
