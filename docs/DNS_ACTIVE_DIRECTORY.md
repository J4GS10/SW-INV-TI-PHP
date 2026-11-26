# Nombre del sistema en el DNS de Active Directory

Procedimiento para que `https://inventario.lombardi.group` abra el sistema desde cualquier equipo o teléfono de la red, sin depender de la IP. Lo ejecuta el área de redes o de infraestructura; el área de TI del inventario valida y ajusta el sistema al final.

**Resultado esperado:** el nombre `inventario.lombardi.group` resuelve a la IP fija del servidor, los QR de las etiquetas lo usan, y un cambio de IP futuro se resuelve actualizando un solo registro DNS, sin reimprimir etiquetas.

| Dato | Valor |
|---|---|
| Nombre formal | `inventario.lombardi.group` |
| Dirección del sistema | `https://inventario.lombardi.group` |
| Servidor (hoy) | Este equipo, IP actual `192.168.7.105` (se fija en el paso 1) |
| Puertos | 443 (HTTPS) y 80 (redirige a HTTPS) |
| Certificado | CA privada de Caddy («Caddy Local Authority»), ya emitido para el nombre |

## 0. Antes de empezar

- **Permisos.** Para el paso 1, miembro de *DHCP Administrators*. Para el paso 2, miembro de *DnsAdmins* o con permiso delegado sobre la zona. Para el paso 5, permiso para editar una GPO.
- **Ventana.** No hace falta detener el sistema: el nombre se agrega sin cortar el acceso por IP.
- **Registro del cambio.** Abra el ticket o solicitud de cambio interno y anote ahí cada paso con su hora y quién lo hizo (tabla del final).
- **Datos que hay que tener a mano:**
  - La MAC de la tarjeta con la que el servidor va a quedar conectado. En el servidor: `Get-NetAdapter | Select-Object Name, MacAddress, Status`. Wi-Fi y cable tienen MAC distintas: elija la definitiva.
  - El ámbito DHCP de esa red (por ejemplo `192.168.7.0`) y los controladores de dominio que hacen de DNS.

## 1. IP fija del servidor (reserva DHCP)

El nombre apunta a una IP; esa IP no puede cambiar.

**Consola:** *DHCP* → el servidor → *IPv4* → el ámbito de la red → *Reservas* → *Nueva reserva*.
- Nombre: `inventario`
- Dirección IP: la IP elegida, dentro del ámbito y fuera de los rangos de exclusión (por ejemplo `192.168.7.105`)
- Dirección MAC: la del paso 0, sin separadores o con guiones
- Descripción: `Servidor del Inventario TI (https://inventario.lombardi.group)`
- Tipos compatibles: *Ambos*

**PowerShell** (en el servidor DHCP):

```powershell
Add-DhcpServerv4Reservation -ScopeId 192.168.7.0 -IPAddress 192.168.7.105 `
  -ClientId "AA-BB-CC-DD-EE-FF" -Name "inventario" -Description "Servidor del Inventario TI"
Get-DhcpServerv4Reservation -ScopeId 192.168.7.0 | Where-Object Name -eq 'inventario'
```

Si hay dos servidores DHCP en conmutación por error (*failover*), replique la reserva: `Invoke-DhcpServerv4FailoverReplication -ScopeId 192.168.7.0`.

**Comprobación:** en el servidor, `ipconfig /release` y `ipconfig /renew` (o reiniciar la tarjeta) deben devolver la IP reservada. `ipconfig` la muestra en la tarjeta elegida.

> Alternativa sin DHCP: IP estática configurada en la tarjeta del servidor, y esa IP excluida del ámbito para que no se entregue a otro equipo.

## 2. Zona y registro en el DNS de Active Directory

### Qué zona crear

| Opción | Cuándo | Ventaja / riesgo |
|---|---|---|
| **A. Zona dedicada `inventario.lombardi.group`** (recomendada) | Siempre que el AD no tenga ya la zona `lombardi.group` | El AD solo responde por este nombre; el resto de `lombardi.group` (web, correo) se sigue resolviendo en internet. Sin riesgo |
| B. Registro `inventario` dentro de `lombardi.group` | Solo si el AD **ya** tiene la zona `lombardi.group` con todos sus registros | Un registro más en una zona que ya administran |
| Crear la zona completa `lombardi.group` | **No** | Si `lombardi.group` es un dominio público, los equipos internos dejarían de encontrar el sitio web, el correo y los demás servicios de ese dominio |

### Opción A: zona dedicada (recomendada)

**Consola:** *Administrador de DNS* → el controlador de dominio → *Zonas de búsqueda directa* → clic derecho → *Zona nueva*.
1. Tipo: *Zona principal*, con *Almacenar la zona en Active Directory* marcado.
2. Replicación: *Todos los servidores DNS que se ejecutan en controladores de dominio en este dominio* (o *en este bosque*, si hay varios dominios y todos deben resolverlo).
3. Nombre de la zona: `inventario.lombardi.group`
4. Actualizaciones dinámicas: *No admitir actualizaciones dinámicas*.
5. Dentro de la zona nueva → *Host nuevo (A o AAAA)*: deje **vacío** el nombre (el registro queda como «(igual que la carpeta principal)»), dirección: la IP reservada. No marque *Crear registro del puntero (PTR)* salvo que exista la zona inversa.

**PowerShell** (en un controlador de dominio):

```powershell
Add-DnsServerPrimaryZone -Name "inventario.lombardi.group" -ReplicationScope "Domain" -DynamicUpdate None
Add-DnsServerResourceRecordA -ZoneName "inventario.lombardi.group" -Name "@" -IPv4Address 192.168.7.105 -TimeToLive 01:00:00
Get-DnsServerResourceRecord -ZoneName "inventario.lombardi.group" -RRType A
```

### Opción B: dentro de la zona `lombardi.group` existente

```powershell
Add-DnsServerResourceRecordA -ZoneName "lombardi.group" -Name "inventario" -IPv4Address 192.168.7.105 -TimeToLive 01:00:00
```

### Replicación

La zona integrada en AD se replica sola entre controladores (minutos). Para forzarla: `repadmin /syncall /AdeP`. Compruebe en **cada** controlador que hace de DNS:

```powershell
Get-ADDomainController -Filter * | ForEach-Object {
  Resolve-DnsName inventario.lombardi.group -Server $_.HostName -DnsOnly -ErrorAction SilentlyContinue |
    Select-Object @{n='DNS';e={$_.Name}}, IPAddress
}
```

Todos deben devolver la IP reservada.

## 3. Que los equipos y teléfonos usen ese DNS

El nombre solo existe en el DNS del AD: quien consulte otro DNS no lo encuentra.

- Equipos del dominio por cable: ya usan los controladores de dominio.
- **Wi-Fi:** revise el ámbito DHCP de la red Wi-Fi (opción 006, *Servidores DNS*). Debe entregar los controladores de dominio, no el router ni un DNS público:

```powershell
Get-DhcpServerv4OptionValue -ScopeId 192.168.7.0 -OptionId 6
# Si no son los controladores de dominio:
Set-DhcpServerv4OptionValue -ScopeId 192.168.7.0 -DnsServer 192.168.7.10,192.168.7.11
```

  (Las IP de ejemplo son las de los controladores; use las reales.) Si el Wi-Fi lo entrega el router o el firewall, configure ahí los DNS del ámbito con los controladores de dominio, o agregue en el router un reenvío condicional de `inventario.lombardi.group` hacia ellos.
- Red de invitados: normalmente no usa el DNS del AD y no debe hacerlo. Los teléfonos de bodega van en la red interna.

## 4. Validación

Desde un equipo de la red interna, después de `ipconfig /flushdns`:

| # | Comprobación | Comando o acción | Resultado esperado |
|---|---|---|---|
| 1 | Resuelve | `Resolve-DnsName inventario.lombardi.group` | La IP reservada |
| 2 | Llega al servidor | `Test-NetConnection inventario.lombardi.group -Port 443` | `TcpTestSucceeded : True` |
| 3 | Responde el sistema | En el navegador, `https://inventario.lombardi.group/health` | `ok` (con el aviso de certificado si aún no se hizo el paso 5) |
| 4 | Certificado correcto | Clic en el candado → certificado | Emitido para `inventario.lombardi.group` por «Caddy Local Authority» |
| 5 | Teléfono | En el Wi-Fi interno, abrir `https://inventario.lombardi.group` | Pantalla de acceso del sistema |
| 6 | QR | Escanear con la cámara del teléfono una etiqueta impresa después del paso 6 | Abre la ficha del equipo (pide iniciar sesión si no hay sesión abierta) |

Si el 1 falla en un equipo pero no en otro, ese equipo usa otro DNS: `Get-DnsClientServerAddress` lo muestra.

## 5. Confianza en el certificado

Para que navegadores y teléfonos no muestren el aviso de seguridad (detalle en [puesta en marcha](PUESTA_EN_MARCHA.md#6-certificado-con-la-ca-privada)):

1. Exportar la raíz pública en el servidor: `docker exec inventario-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > caddy-root.crt`.
2. **Equipos del dominio, por GPO:** *Configuración del equipo → Directivas → Configuración de Windows → Configuración de seguridad → Directivas de clave pública → Entidades de certificación raíz de confianza → Importar* `caddy-root.crt`. Vincule la GPO a la OU de los equipos y aplique `gpupdate /force` en uno para probar.
3. **Firefox:** directiva `Certificates → ImportEnterpriseRoots = true`.
4. **Teléfonos:** instalar `caddy-root.crt` como certificado de CA (Android: *Ajustes → Seguridad → Cifrado y credenciales → Instalar certificado → Certificado de CA*; iPhone: abrir el archivo, instalar el perfil y activarlo en *Ajustes → General → Información → Ajustes de confianza de certificados*). Con un MDM, distribuirlo desde ahí.

## 6. Ajustes en el sistema (TI del inventario)

Con la validación 1 a 5 en verde:

1. En `deploy/.env` (ya contienen el nombre `DOMAIN` y `BACKEND_CORS_ORIGINS`):
   ```
   FRONTEND_BASE_URL=https://inventario.lombardi.group
   TLS_DEFAULT_SNI=inventario.lombardi.group
   ```
2. `bash herramientas/desplegar.sh subir` y comprobar `https://inventario.lombardi.group/health`.
3. En el sistema, *Configuración → Dirección del sistema*: `https://inventario.lombardi.group` (ya está así).
4. Imprimir una etiqueta de prueba y hacer la validación 6. Después, reimprimir las etiquetas en uso: es la última vez.

## 7. Operación y cambios futuros

- **Cambio de IP del servidor** (otro equipo, otra red): actualizar el registro A (`Set-DnsServerResourceRecord` o, más simple, borrarlo y crearlo con la IP nueva), agregar la IP nueva a `DOMAIN` y `BACKEND_CORS_ORIGINS`, y `desplegar.sh subir`. Las etiquetas no cambian.
- **Servidor nuevo:** igual que el cambio de IP, más el certificado: si el volumen `inventario_caddy_data` no se migra, Caddy crea una raíz nueva y hay que repetir el paso 5.
- **TTL de 1 hora:** tras cambiar la IP, los equipos pueden tardar hasta una hora en ver la nueva (o `ipconfig /flushdns`).
- **Monitoreo:** `https://inventario.lombardi.group/health` responde 200 con el sistema sano y 503 si la base no responde.

## 8. Reversión

- Quitar el nombre: `Remove-DnsServerZone -Name "inventario.lombardi.group"` (opción A) o `Remove-DnsServerResourceRecord -ZoneName "lombardi.group" -Name "inventario" -RRType A` (opción B).
- En el sistema, dejar vacía la *Dirección del sistema* (los QR nuevos vuelven a la IP) y, si se cambió, devolver `FRONTEND_BASE_URL` y `TLS_DEFAULT_SNI` a la IP en `deploy/.env` y `desplegar.sh subir`.
- La reserva DHCP puede quedarse: no afecta a nadie.

## 9. Problemas frecuentes

| Síntoma | Causa probable | Solución |
|---|---|---|
| `Resolve-DnsName` no encuentra el nombre | El equipo usa el DNS del router o uno público | Paso 3: el DHCP debe entregar los controladores de dominio |
| Resuelve en un controlador y no en otro | Replicación pendiente o ámbito de replicación corto | `repadmin /syncall /AdeP`; revisar el ámbito (dominio o bosque) |
| Resuelve, pero no abre | Firewall de Windows del servidor | La regla «Inventario produccion HTTPS» abre 80/443 en redes *Dominio* y *Privada*: el perfil de la red del servidor no debe ser *Pública* |
| Abre con aviso de certificado | La raíz de Caddy no está instalada en ese equipo | Paso 5 |
| Error de certificado de otro nombre | El servidor no tiene el nombre en `DOMAIN` | Agregarlo en `deploy/.env` y `desplegar.sh subir` |
| El sitio web o el correo de la empresa dejaron de abrir dentro de la oficina | Se creó la zona completa `lombardi.group` | Borrarla y usar la opción A |
| El QR abre otra dirección | Etiqueta impresa antes del cambio | Reimprimir |

## Registro del cambio

| Paso | Fecha y hora | Responsable | Resultado / observaciones |
|---|---|---|---|
| 1. Reserva DHCP (IP: ____________) | | | |
| 2. Zona y registro A (opción A / B) | | | |
| 2. Replicación comprobada en todos los DNS | | | |
| 3. DNS del Wi-Fi interno | | | |
| 4. Validación 1–5 | | | |
| 5. Certificado (GPO / teléfonos) | | | |
| 6. Ajustes del sistema y validación 6 | | | |
| Etiquetas reimpresas | | | |
