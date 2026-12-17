import type { TFunction } from 'i18next';

import { catalogSlug } from './catalogLabels';

/**
 * El historial es inalterable y guarda en español los motivos que escribe el propio sistema («Cambio de sede»,
 * «Baja del equipo»). Aquí se leen en el idioma de la aplicación; lo que escribió una persona se muestra tal cual.
 */
export const storedReason = (t: TFunction, text?: string | null): string =>
  text ? t(`catalog.stored_reasons.${catalogSlug(text)}`, { defaultValue: text }) : '';

/** Categorías contables de fábrica (tasas de ley); las que agregue la empresa se muestran tal cual. */
export const fiscalCategoryLabel = (t: TFunction, name?: string | null): string =>
  name ? t(`catalog.fiscal_categories.${catalogSlug(name)}`, { defaultValue: name }) : '—';
