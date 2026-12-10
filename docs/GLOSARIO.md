# Glosario de la aplicación

Un solo nombre para cada cosa, en español, inglés e italiano. Se aplica a textos nuevos y al corregir los existentes.

| Término | Inglés | Italiano | Significa | No usar |
|---|---|---|---|---|
| Activo | Asset | Bene | Cualquier cosa registrada una por una en el inventario. Va en títulos, columnas, campos y filtros | «Componente» como tipo general |
| equipo | device | dispositivo | Solo en frases naturales («Entregue un equipo»). No como nombre de campo o columna | |
| Componente | Component | Componente | Activo instalado dentro de otro activo, como un disco o una memoria | |
| Catálogo técnico | Technical catalog | Catalogo tecnico | Lista única de procesadores, sistemas operativos, tarjetas gráficas y demás características que se eligen en vez de escribirse (fabricante, familia, generación y modelo) | «Catálogo de componentes» (componente es otra cosa) |
| Lista cerrada | Closed list | Elenco chiuso | Característica que solo admite los valores de su lista (Tipo de RAM: DDR4, DDR5…) | «Desplegable» |
| Dirección IP, Dirección MAC, IMEI | IP address, MAC address, IMEI | Indirizzo IP, Indirizzo MAC, IMEI | Datos que identifican una unidad: con formato fijo y sin repetirse entre equipos en servicio | |
| Interfaz de red | Network interface | Interfaccia di rete | Una tarjeta de red de un equipo (Ethernet, Wi-Fi o adaptador), con su MAC y la forma en que obtiene la IP | «Dirección MAC» como característica |
| Rango | Range | Intervallo | Direcciones que usa una sede, como 192.168.1.0/24. Una IP fuera de él se avisa, no se rechaza | «Subred», «Segmento» |
| Extensión | Extension | Interno | Número telefónico interno de un área o un puesto, no del aparato | «Línea», «Anexo» |
| Consumible | Consumable | Consumabile | Se controla por cantidad, no por unidad | |
| Custodio | Custodian | Custode | Persona que responde por un activo | «Lo tiene», «Custodio actual» |
| Sin custodio | No custodian | Nessun custode | El activo no está a cargo de nadie | «En almacén» |
| Modalidad de trabajo | Work arrangement | Modalità di lavoro | Dónde trabaja una persona dentro de su sede: *Presencial* (oficina), *Teletrabajo* (casa) o *Híbrida*. No cambia la sede ni lo que la persona puede ver | «Sede remota», crear una sede aparte para quienes trabajan en casa |
| En bodega | In storage | In deposito | Estado: guardado y libre para entregar | «Disponible», «En almacén» |
| Baja | Decommission | Dismissione | Salida definitiva del inventario, con aprobación | «Baja» como prioridad |
| Urgente, Normal, Informativa | Urgent, Normal, For information | Urgente, Normale, Informativa | Prioridad de un pendiente | «Alta», «Media», «Baja» |
| Ingreso | Goods receipt | Entrata in magazzino | Lo que Compras registra como recibido | |
| Origen del ingreso | Receipt origin | Origine dell'entrata | De dónde viene lo recibido y qué se exige al registrarlo | |
| Orden de compra | Purchase order | Ordine di acquisto | Código del correo con el que se hizo la compra (`OCGT260007`); no se gestiona en el sistema | |
| Por completar | To complete | Da completare | Activo ingresado al que le falta la serie o sus datos | |
| Ficha | Detail | Scheda | Pantalla con toda la información de un activo | |

## Fechas y prioridad visual

- **Mostrar:** `05 nov 2026`, con `formatDate`. En inglés e italiano, el formato de su idioma.
- **Capturar:** `DateField`, que usa el idioma de la aplicación y no el del navegador.
- **Colores de estado:** verde, vigente o correcto; gris, terminado o neutro; ámbar, requiere atención; rojo, problema o salida.
- **Botones:** una sola acción principal por página, la tarea de esa pantalla. Las demás, con borde o en el menú de la fila.

## Pendiente

Lo que escribe el servidor al registrar un movimiento, como «Alta manual en el inventario», queda en español en el kardex y así se ve también en inglés e italiano. El kardex no se modifica; habría que traducirlo al mostrarlo.
