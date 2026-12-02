import type { ConsumibleUmbrales } from '../../types/consumables';

export type ThresholdValues = Required<Pick<ConsumibleUmbrales, 'CON_Stock_Objetivo' | 'CON_Minimo_Porcentaje' | 'CON_Tipo_Cartucho' | 'CON_Aviso_Nivel'>>;

export const EMPTY_THRESHOLDS: ThresholdValues = { CON_Stock_Objetivo: null, CON_Minimo_Porcentaje: null, CON_Tipo_Cartucho: null, CON_Aviso_Nivel: null };

/** Mínimo que rige: el % del objetivo (redondeado hacia arriba) manda sobre el fijo (App\Alerts\Domain\StockRules). */
export function effectiveMinimum(fixed: number, target: number | null, percent: number | null): number {
  if (target && target > 0 && percent && percent > 0) return Math.ceil((target * percent) / 100);
  return Math.max(0, fixed);
}
