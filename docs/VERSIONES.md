# Versiones

Cambios de cada versión publicada con `herramientas/publicar_version.sh` ([PUBLICAR_VERSION.md](PUBLICAR_VERSION.md)). Cada entrada dice si cambia la base de datos: si cambia, volver a la versión anterior exige restaurar el respaldo del despliegue.

## 1.3.3

- **Características del equipo:** cada una pide el dato según su tipo (número, sí/no, lista de valores o texto), así que el servidor ya no rechaza lo escrito en una laptop.
- **Descargas que fallan:** al exportar un acta, un PDF o un CSV que el servidor rechaza, la pantalla muestra el motivo real (por ejemplo, demasiados movimientos o la sesión vencida) en vez de un error genérico.
- **Lector de códigos:** `barcode-detector` 3.2.6 y `zxing-wasm` 3.1.9.
- **Base de datos:** no cambia. Volver a la 1.3.2 es desplegar su paquete.

## 1.3.2

- **Sesión atada al navegador:** una cookie de sesión copiada a otro equipo ya no sirve para entrar. El intento queda en la auditoría y la persona sigue trabajando sin notarlo.
- **Segunda copia de los respaldos desde la pantalla:** el administrador del sistema define en *Estado del sistema* un servidor SFTP, una carpeta compartida o un almacenamiento S3. El sistema lo prueba antes de guardarlo, copia todo cifrado, muestra la última copia correcta y avisa si deja de hacerse.
- **Instancias de la aplicación:** la pantalla ya no las llama «copias», y aclara que no son respaldos.
- **Hoja de entrega:** la instalación escribe `hoja-de-entrega.html` con la dirección, el certificado y lo que falta por hacer, sin contraseñas.
- **Código de costos de los departamentos:** Técnico, Consulta y Escáner ya no lo reciben.
- **Formularios:** los botones quedan fijos abajo también en la computadora (una sugerencia que llegaba tarde movía «Guardar» y el clic se perdía) y, en el teléfono, las sugerencias ya no se ven con una letra por línea.
- **Cierre de sesión:** si coincidía con una renovación de la misma sesión, la base podía rechazar una de las dos y mostrar un error. Corregido.
- **Correo:** con varios procesos a la vez, un mismo aviso podía enviarse dos veces. Corregido, con una prueba que lo reproduce.
- **Al actualizar:** el servicio `backup_replica` queda siempre en marcha; sin destino, solo espera. Una réplica ya configurada sigue igual. Las sesiones abiertas siguen sirviendo y se atan en el siguiente inicio de sesión.
- **Base de datos:** agrega una columna a `SYS_SESION`. No cambia datos existentes.
- **Datos de muestra más completos:** además de lo de antes, cargan el día a día (reparaciones, préstamo, devolución, consumo de tóner y una baja que espera la aprobación del otro administrador de TI). Las cuentas de prueba con acceso a todas las sedes ahora tienen una sede de trabajo.
- **Formularios que no pierden lo elegido:** en licencias, una recarga del catálogo ya no borra la forma de activación; en *Nuevo ingreso*, la sugerencia que llega tarde no reemplaza el proveedor, la fecha, la moneda ni la sede ya elegidos; en *Ubicaciones*, al cambiar de nivel la lista anterior desaparece de inmediato.
- **Pestañas nuevas:** con el equipo ocupado, una pestaña nueva ya no manda a iniciar sesión a quien la tiene abierta en otra.
- **Edición en lote:** quitar un dato que ya no tenía valor se trata igual en todos los casos (antes una rama nunca se cumplía).
- **Dependencias al día:** Symfony 8.2, Doctrine DBAL 4.6, PHPUnit 13, i18next 27 y react-i18next 18, sin vulnerabilidades conocidas. Dependabot agrupa i18next con react-i18next, porque una no funciona sin la otra, y ya no propone versiones de Node y nginx que no son de soporte largo.

## 1.3.1

Correcciones de la auditoría interna y del recorrido como usuario final sobre la 1.3.0.

- **Nadie se queda sin salida:** una lista vacía dice quién registra lo que falta, los formularios dicen qué falta para guardar, y la guía de puesta en marcha incluye las áreas. El aviso de un solo aprobador explica cómo resolverlo.
- **Separación de funciones:** quien registró o editó un ingreso no lo confirma ni aprueba su diferencia. Quien envió una diferencia puede retirarla y volver a contar.
- **Cierre mensual:** el saldo inicial es el final congelado del mes anterior, y lo que cambió después aparece como ajuste. Las entradas y salidas manuales de consumibles quedan a la vista; toda entrada manual exige motivo. Reabrir un mes avisa al auditor y a los demás administradores de TI. No se cierra un mantenimiento con fecha de un mes cerrado.
- **Cuentas:** la baja en Active Directory cierra la cuenta aunque la persona tenga equipos. Se avisa diez días antes de desactivar una cuenta por inactividad, y nunca se desactiva así al último administrador. Quitar al último administrador de TI pide confirmación.
- **Auditoría:** guarda el valor anterior y el nuevo de cada cambio, y cada hora se sella. `app:audit:verify` comprueba que nadie la alteró.
- **Datos protegidos:** nombres que el sistema usa por dentro, bodegas con equipos, claves de licencia por encima de lo comprado y equipos localizados en otra sede.
- **Tomas:** una que se quede cerrándose se puede reabrir.
- **Importación desde Excel:** reconoce un modelo existente aunque la descripción sea distinta. Una bodega con el mismo nombre en varias sedes se escribe con su sede, la vista previa muestra la sede y no se acepta una compra con fecha futura.
- **Costos:** el acta de recibido ya no muestra el costo a quien no ve costos.
- **Cierre para todas las sedes:** vale para cada una. Nadie vuelve a cerrar ese mes por sede, y el mes siguiente por sede enlaza con él.
- **Borradores:** si otra persona guardó el registro después del borrador, el formulario lo advierte antes de continuar.
- **Ingresos:** el historial muestra el motivo de una cancelación, un rechazo o un retiro. Una línea admite hasta 10 000 unidades.
- **Datos de personas:** Consulta y Compras ya no reciben quién tiene un equipo, ni su correo, en la ficha, el historial, la custodia, los mantenimientos, las búsquedas ni los archivos. Tampoco abren las actas firmadas. Siguen viendo si está asignado y en qué área.
- **Bajas:** lo perdido o robado no admite un destino que exija tener el equipo, como destruirlo o donarlo.
- **Mensajes:** un dato rechazado se nombra, y cada línea de un ingreso dice qué le falta. Los motivos del historial y las categorías contables de fábrica se leen en el idioma elegido.
- **Listas y fichas:** la sede del consumible y la fecha prevista de devolución de un préstamo.
- **Base de datos:** agrega la tabla `SEC_AUDIT_SEAL`. Kardex, auditoría y sellos solo crecen: la cuenta de la aplicación ya no tiene permiso para modificar kardex ni auditoría, y un disparador protege los sellos. No cambia datos existentes.

## 1.3.0

- **Funciones adicionales por cuenta:** el administrador del sistema suma a una cuenta tareas que su rol no tiene, de una lista cerrada de ocho: consultar el inventario, exportar reportes, registrar empleados, registrar equipos, marcas y modelos, edificios y áreas, consumibles, y aprobar solicitudes. Los roles no cambian.
- **Límites:** cada función se ofrece solo a los roles que la pueden recibir, respeta las sedes de la cuenta y no muestra costos a quien no los ve. Nadie aprueba lo que pidió. La administración del sistema, la de seguridad, la de TI, el auditor y el escáner no reciben funciones.
- **Rigen al momento:** la persona las ve o las pierde sin volver a entrar. Cada cambio queda en la auditoría, y al cambiar el rol se quitan las que ya no corresponden.
- **Base de datos:** agrega la tabla `SEC_ACCOUNT_FUNCTION`. No cambia datos existentes.

## 1.2.0

- **Correo de avisos por cuenta:** varias cuentas pueden usar el mismo buzón, por ejemplo `sa` y la cuenta personal de quien administra. El correo del empleado sigue siendo único.
- **Cuenta raíz:** ya no ocupa el correo de su dueño. Al registrar al empleado que lo usa, la cuenta se lo cede y conserva sus avisos.
- **Cuentas de administración sin empleado:** solo para administrador del sistema y de seguridad. Entran con contraseña (no con Microsoft ni Google) y su segundo factor es la aplicación, no el correo. Quien ya usaba el código por correo lo conserva.
- **Restablecer la contraseña:** con un correo compartido llega un solo mensaje con un enlace por cuenta; con el usuario, solo el de esa cuenta.
- **Seguridad de la cuenta:** el administrador del sistema cambia el correo de avisos de su propia cuenta con su contraseña. El correo anterior recibe un aviso.
- **Base de datos:** agrega `INV_USUARIO.USU_Notification_Email`. No cambia datos de personas.

## 1.1.3

- **Instalación nueva:** con solo la cuenta `sa` no se podía registrar a nadie: una persona exige sede, departamento y cargo, y nadie podía crearlos. Ahora el administrador del sistema designa al responsable de TI (nombre, correo y usuario) y TI registra lo demás con la guía *Puesta en marcha*. Cada rol conserva sus permisos.
- **Departamentos y cargos:** TI los crea, corrige y elimina en *Departamentos*. Hasta ahora ninguna pantalla lo permitía.
- **Sede en un paso:** país, región, ciudad y nombre en una sola ventana. Los lugares que ya existen se reutilizan. Está en todo formulario que pida una sede cuando aún no hay ninguna.
- **Altas sin salir del formulario:** departamento y cargo al registrar a una persona; modelo, marca y tipo al registrar un equipo. Una lista vacía dice qué hacer.
- **Base de datos:** sin cambios.

## 1.1.2

- **Seguridad:** todas las imágenes que corren en el servidor quedan con las correcciones publicadas: Caddy, rclone y Compose compilados con librerías al día, y Oracle y Redis con los parches de su sistema operativo. La revisión diaria y la de publicación cubren las nueve.
- **Adjuntos:** MinIO pasa a SILO, el mismo proyecto con su nombre nuevo. Usa los mismos datos y claves, y se puede volver atrás.
- **Auditoría:** `AUDIT_RETENTION_DAYS` en `deploy/.env` ya se puede usar en una instalación (antes no llegaba a la aplicación). Sin definirla no se borra nada.
- **Despliegue:** Oracle se reinicia al actualizar, porque cambia su imagen: cuente uno o dos minutos más de corte.
- **Base de datos:** sin cambios.

## 1.1.1

- **Réplica:** una instalación sin copia de los respaldos fuera del servidor decía «Al día» y no avisaba del riesgo. Ahora lo avisa. Quien instaló la 1.1.0 sin réplica debe repetir `instalacion.sh instalar`.
- El esquema termina sin objetos pendientes de compilar.
- **Base de datos:** sin cambios.

## 1.1.0

- Instalación en un solo comando: `instalacion.sh instalar`, con pocas preguntas y respuestas propuestas.
- Recuperación en un servidor nuevo con la réplica y la clave de recuperación: `instalacion.sh recuperar`. La configuración y la CA privada viajan cifradas con los respaldos, así que los equipos no reinstalan el certificado.
- Volúmenes externos: compose no los borra, ni con `down -v`.
- `instalacion.sh mantener`: salud, respaldos al día, disco e imágenes viejas.
- Puerto 80 que se puede cerrar a la red (`HTTP_ESCUCHA=127.0.0.1`).
- **Capacidad:** la API pasa a 8 hilos y 4 CPU: con 50 usuarios a la vez atiende un 40 % más y responde en la mitad de tiempo.
- La ficha de un equipo muestra al momento los cambios que hace otra persona.
- **Alta disponibilidad:** el administrador del sistema elige en Configuración cuántas copias de la aplicación corren (1 a 4); si una falla, las demás siguen atendiendo. El hub de avisos en vivo corre en su propio contenedor.
- **Respaldos:** rclone 1.76.0 y mc actualizados.
- **Seguridad:** nginx 1.30.7 (corrige 4 CVE críticas), paquetes del sistema al día en la imagen de la API y verificación con Trivy antes de publicar. Las imágenes salen sin vulnerabilidades altas ni críticas corregibles.
- La clave de recuperación usa PBKDF2 con 600 000 iteraciones, y cada copia de la configuración lleva su huella para detectar alteraciones.
- **IP de los usuarios:** solo se acepta `X-Forwarded-For` de proxies de confianza (`EDGE_TRUSTED_PROXIES`). Con Docker Desktop la IP real no llega; el panel de alta disponibilidad lo avisa.
- **Límite de intentos por cuenta e IP**, más un tope por IP (`RATE_LIMIT_LOGIN_IP`, 30/minute): un error de una persona ya no bloquea a sus compañeros.
- Trato de usted en los tres idiomas y fechas con un solo formato, en el idioma de la aplicación. Los filtros de fecha de la auditoría ya no se corren por la zona horaria.
- Campana de avisos en el teléfono, nombres iguales en el menú y en las tareas, *Nuevo ingreso* dice qué falta, y botones de ícono con nombre accesible.
- **Despliegue resistente:** si falla a la mitad, `desplegar.sh` dice cómo volver atrás. `desplegar.sh revertir` levanta las imágenes anteriores; solo se guardan como «anteriores» si estaban sanas. Una primera instalación interrumpida se reinicia sola en el siguiente intento. Las migraciones se pueden repetir sin error.
- **Respaldos verificados de verdad:** cada respaldo se lee completo con `impdp` antes de darlo por bueno. La réplica fuera del servidor va cifrada (`BACKUP_REPLICA_CRYPT_PASSWORD`) y solo poda lo viejo después de copiar bien. `recuperar` sabe descifrarla. Los adjuntos se comparan completos una vez al día.
- **Verificación previa:** espacio en disco (error con menos de 10 GB) y hora del servidor (error con más de 30 s de diferencia).
- **Alta disponibilidad:** no acepta más copias de las que caben en la memoria del servidor, y reinicia por sí sola una copia que quede enferma.
- **«Hoy» es el día de la organización,** no el de UTC: fechas de baja, compras, licencias, movimientos y cierre mensual. Antes, de noche, quedaban un día adelante.
- **Concurrencia:** dos personas no pueden abrir a la vez la misma toma de inventario. Cerrar un mantenimiento mientras otra persona le agrega detalle ya no deja datos a medias. Un traslado no cierra dos veces el mismo movimiento. No se repiten consumibles por mayúsculas o espacios. Un mes no se puede cerrar a la vez «para todas las sedes» y «por sede».
- **Seguridad:** el correo y el directorio no pueden apuntar a servicios internos del sistema. `/health` ya no dice la versión. La API no expone dónde se guarda cada adjunto. Pedir el restablecimiento de contraseña tarda lo mismo exista o no la cuenta. El acceso de emergencia (`desplegar.sh emergencia`) registra quién lo corrió en el servidor. La política «consulta» de MinIO solo lee el bucket del sistema y no las licencias. Redis tiene contraseña y no escribe a disco.
- **Avisos en vivo:** llegan siempre mientras la sesión esté abierta, aunque la pestaña esté oculta o la persona no haga nada: el permiso de escucha se renueva solo. Si el hub cae, la API deja de intentarlo por 30 segundos en lugar de demorar cada escritura.
- **Pantallas:** las listas ya no muestran resultados viejos si se escribe o se cambia de filtro rápido. Se pide confirmación al anular una solicitud, al borrar una especificación y al quitar la foto de perfil. Los botones de guardar se bloquean mientras guardan. Los catálogos que no cargan se avisan en lugar de mostrar listas vacías.
- **Modalidad de trabajo:** cada persona indica si trabaja en la oficina, en casa o en ambas (*Presencial*, *Teletrabajo*, *Híbrida*), sin cambiar de sede. Se ve en la lista de empleados (con filtro), en el detalle, en la ficha y en el CSV. Quienes ya existían quedan como presenciales.
- **Unir duplicados:** Compras une proveedores y ADMIN_TI une modelos de la misma marca. Antes de confirmar se ve qué se mueve, qué datos difieren (se elige cuál queda) y qué lo impide. Marcas y catálogo técnico tienen la misma vista previa. No se puede deshacer.
- **Hostname:** se intercambia entre dos equipos en servicio, y todo cambio queda en el historial del equipo, también al entregarlo.
- **Base de datos (uniones):** columnas `PRV_Merged_Into`, `PRV_Merged_At`, `MOD_Merged_Into` y `MOD_Merged_At`.
- **Base de datos:** dos índices nuevos (toma abierta única por sede y área; lecturas por toma y activo) y la columna `PER_Modalidad` en `INV_PERSONA`, con valor por defecto *PRESENCIAL*. Las migraciones se pueden repetir. Volver a 1.0.0 no exige restaurar: la versión anterior no usa la columna nueva, y su valor por defecto cubre las altas.
- **Estado del sistema:** el administrador del sistema ve en una sola pantalla servicios con su consumo, respaldos, copia fuera del servidor, disco, tamaño de la base y correo. *Alta disponibilidad* pasó ahí desde Configuración.
- **Menos clics:** las tareas diarias abren su formulario desde *Mis tareas* o Ctrl+K, y los pendientes llevan al caso concreto y solo a pantallas que el rol puede abrir.
- **Cuentas de prueba:** el sistema avisa mientras sigan activas, y `desplegar.sh retirar-pruebas "<quién>"` las desactiva todas antes del uso real.
- **Instalación nueva:** la creación de la base ya no puede quedar trabada por una tarea automática de Oracle.
- **Despliegue:** la comprobación final entra por la dirección configurada. Antes usaba `localhost` y daba por fallida una instalación sana que solo tenía IP o nombre.
- **Paquete:** incluye el agente del servidor (`deploy/ha`), que faltaba, y la pantalla muestra el número de la versión instalada.
- **Seguridad:** Symfony 8.1.15 (vulnerabilidades publicadas el 2026-12-16) y revisión diaria automática de vulnerabilidades en GitHub.

## 1.0.0

Primera versión instalable sin código.

- Inventario de activos, consumibles y licencias; ingresos a bodega con recepción y aprobación; asignaciones, movimientos, mantenimiento, tomas de inventario, bajas y cierre mensual.
- Siete roles con seguridad en la aplicación y en Oracle (VPD), MFA, auditoría del sistema y avisos en vivo.
- Marca configurable por el SUPER_ADMIN: nombre del sistema y de la empresa en correos, MFA y navegador.
- Respaldos cada hora con réplica, restauración y alertas de operación; copia para llevar (`instalacion.sh exportar`).
- Instalación guiada: `instalacion.sh sitio` (nombres coherentes), verificación previa que detiene el despliegue ante errores (nombres, puertos, carpetas, secretos, memoria) y prueba de red y certificado al terminar.
- Consulta de los adjuntos en MinIO con un usuario de solo lectura.
- **Base de datos:** instalación nueva (el migrador crea todo).
