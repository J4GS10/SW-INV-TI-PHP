/**
 * Which changes reload which screens. The API announces each write by its path (`core/activos/…`,
 * `trazabilidad/devolucion`, …) and a screen reloads only when the path starts with one of the
 * prefixes it declares. Reloading on any change made every open screen query the API at once,
 * and the lists with their own rate limit (people, departments, users) ran out of it and emptied.
 *
 * A screen lists the groups whose data it shows, e.g. `[...LIVE.equipos, ...LIVE.personas]`.
 */
export const LIVE = {
  /** State, place and custody of the equipment: anything that moves, repairs, counts or retires an asset. */
  equipos: ['core/activos', 'core/especificaciones', 'trazabilidad', 'inventario', 'mantenimiento', 'goods-receipts',
    'aprobaciones', 'network', 'components', 'soft/instalaciones', 'productividad/importar', 'adjuntos'],
  /** People, accounts and the organisation chart. */
  personas: ['org/'],
  /** Technical and generic catalogues (types, brands, models, reasons, kits). */
  catalogos: ['cat/', 'catalogos', 'core/tipos-activo', 'extensions', 'mantenimiento/tipos', 'trazabilidad/tipos',
    'soft/tipos-licencia', 'accounting/categories'],
  /** Countries down to areas. */
  ubicaciones: ['geo/'],
  /** Software, licences, installations and credentials. */
  software: ['soft/'],
  /** Consumables and printer cartridges. */
  consumibles: ['consumibles', 'cartuchos', 'goods-receipts'],
  /** Suppliers, warranties and goods receipts. */
  compras: ['compras', 'goods-receipts'],
  /** Accounting categories and the monthly close. */
  contabilidad: ['accounting', 'inventario/cierre-mensual'],
  /** Pairs of similar names that somebody set aside. */
  calidad: ['data-quality'],
  /** Active Directory and mail integration. */
  directorio: ['directorio', 'org/usuarios'],
  /** System settings. */
  configuracion: ['gov/'],
  /**
   * Every change. Only for screens that list every change by nature (the audit log): anything else
   * declares what it shows.
   */
  todo: [''],
} as const satisfies Record<string, readonly string[]>;
