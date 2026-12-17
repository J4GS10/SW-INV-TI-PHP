/**
 * Shared form schemas (zod) with the same limits as the server (backend Validacion/Entrada and the Campo of
 * each controller). A message is an i18n key, optionally with values: «validation.max_length|{"n":50}»;
 * show it with issueText(t, message).
 */
import { z } from 'zod';
import type { TFunction } from 'i18next';

import { DEFAULT_PHONE_COUNTRY, phoneProblem } from '../utils/phone';
import { WORK_MODES } from '../types/users';

// Sin compilar esquemas con new Function: la CSP (script-src sin 'unsafe-eval') lo bloquea y Firefox lo
// reporta como error de consola. Validar sin JIT es igual de correcto y basta para estos formularios.
z.config({ jitless: true });

/** Letters of any language, spaces, dot, apostrophe and hyphen (Campo::NOMBRE_PERSONA). */
export const PERSON_NAME = /^[\p{L}\p{M}][\p{L}\p{M} .'’-]*$/u;
/** Serials, codes and host names (Campo::IDENTIFICADOR). */
export const IDENTIFIER = /^[\p{L}\p{N}][\p{L}\p{N} ._/#+:()-]*$/u;
/** Network name: labels of letters, digits and hyphens separated by dots (IdentificadoresActivo::hostname, RFC 1123). */
export const HOSTNAME = /^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i;
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const MONEY = /^\d{1,12}(\.\d{1,2})?$/;

const message = (key: string, values?: Record<string, number>) => (values ? `${key}|${JSON.stringify(values)}` : key);

/** The translated text of a schema message. */
export const issueText = (t: TFunction, raw: string | undefined): string | undefined => {
  if (!raw) return undefined;
  const [key, json] = raw.split('|');
  return t(key, json ? (JSON.parse(json) as Record<string, number>) : undefined);
};

const today = () => new Date().toLocaleDateString('en-CA');
type Loose = string | number | null | undefined;
const asText = (v: Loose) => (v === null || v === undefined ? '' : String(v)).trim();

interface TextRule { min?: number; max: number; required?: boolean; pattern?: RegExp; patternKey?: string }

/** Text trimmed before checking: only spaces counts as empty. */
export const text = ({ min = 0, max, required = false, pattern, patternKey = 'validation.characters' }: TextRule) =>
  z.string().nullish().superRefine((raw, ctx) => {
    const v = asText(raw);
    if (v === '') {
      if (required) ctx.addIssue({ code: 'custom', message: message('validation.required') });
      return;
    }
    if (v.length < min) ctx.addIssue({ code: 'custom', message: message('validation.min_length', { n: min }) });
    if (v.length > max) ctx.addIssue({ code: 'custom', message: message('validation.max_length', { n: max }) });
    if (pattern && !pattern.test(v)) ctx.addIssue({ code: 'custom', message: message(patternKey) });
  });

export const email = (required = false) => z.string().nullish().superRefine((raw, ctx) => {
  const v = asText(raw);
  if (v === '') {
    if (required) ctx.addIssue({ code: 'custom', message: message('validation.required') });
    return;
  }
  if (v.length > 254 || !EMAIL.test(v)) ctx.addIssue({ code: 'custom', message: message('validation.email') });
});

/** Up to 12 digits and 2 decimals, never negative (DECIMAL with minimo 0). */
export const money = (required = false) => z.union([z.string(), z.number()]).nullish().superRefine((raw, ctx) => {
  const v = asText(raw);
  if (v === '') {
    if (required) ctx.addIssue({ code: 'custom', message: message('validation.required') });
    return;
  }
  if (v.startsWith('-')) ctx.addIssue({ code: 'custom', message: message('validation.non_negative') });
  else if (!MONEY.test(v)) ctx.addIssue({ code: 'custom', message: message('validation.money') });
});

/** Whole number from `min` (stock, quantities). */
export const integer = ({ min = 0, max, required = false }: { min?: number; max?: number; required?: boolean }) =>
  z.union([z.string(), z.number()]).nullish().superRefine((raw, ctx) => {
    const v = asText(raw);
    if (v === '') {
      if (required) ctx.addIssue({ code: 'custom', message: message('validation.required') });
      return;
    }
    if (!/^-?\d+$/.test(v)) {
      ctx.addIssue({ code: 'custom', message: message('validation.integer') });
      return;
    }
    const n = Number(v);
    if (n < min) ctx.addIssue({ code: 'custom', message: message('validation.min_value', { n: min }) });
    if (max !== undefined && n > max) ctx.addIssue({ code: 'custom', message: message('validation.max_value', { n: max }) });
  });

/** A date that already happened (purchase, reception): never in the future. */
export const pastDate = (required = false) => z.string().nullish().superRefine((raw, ctx) => {
  const v = asText(raw);
  if (v === '') {
    if (required) ctx.addIssue({ code: 'custom', message: message('validation.required') });
    return;
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) ctx.addIssue({ code: 'custom', message: message('validation.date') });
  else if (v > today()) ctx.addIssue({ code: 'custom', message: message('validation.not_future') });
});

/** A choice from a list (id), where '' means nothing chosen. */
export const choice = (required = true) => z.union([z.number(), z.string()]).nullish().superRefine((raw, ctx) => {
  if (required && (raw === '' || raw === null || raw === undefined)) ctx.addIssue({ code: 'custom', message: message('validation.required') });
});

/** Country and number checked together, on the number field. */
const phoneCheck = (country: string, number: string) => (data: Record<string, unknown>, ctx: z.RefinementCtx) => {
  const problem = phoneProblem(asText(data[country] as Loose) || DEFAULT_PHONE_COUNTRY, asText(data[number] as Loose));
  if (problem) ctx.addIssue({ code: 'custom', path: [number], message: message('validation.phone') });
};

export const personSchema = (creating: boolean) => z.object({
  PER_Primer_Nombre: text({ min: 2, max: 50, required: true, pattern: PERSON_NAME, patternKey: 'validation.name_characters' }),
  PER_Segundo_Nombre: text({ max: 50, pattern: PERSON_NAME, patternKey: 'validation.name_characters' }),
  PER_Primer_Apellido: text({ min: 2, max: 50, required: true, pattern: PERSON_NAME, patternKey: 'validation.name_characters' }),
  PER_Segundo_Apellido: text({ max: 50, pattern: PERSON_NAME, patternKey: 'validation.name_characters' }),
  PER_Email_Corporativo: email(true),
  PER_Employee_Code: text({ max: 30, pattern: IDENTIFIER }),
  PER_Telefono_Pais: z.string().nullish(),
  PER_Telefono_Numero: z.string().nullish(),
  DEP_Departamento: choice(),
  CAR_Cargo: choice(),
  PER_Jefe: z.string().nullish(),
  SED_Sede: choice(creating),
  PER_Modalidad: z.enum(WORK_MODES).optional(),
}).superRefine(phoneCheck('PER_Telefono_Pais', 'PER_Telefono_Numero'));

export const providerSchema = z.object({
  PRV_Nombre: text({ min: 2, max: 150, required: true }),
  PRV_Identificacion_Fiscal: text({ max: 50 }),
  PRV_Contacto: text({ max: 100 }),
  PRV_Email: email(),
  PRV_Telefono_Pais: z.string().nullish(),
  PRV_Telefono_Numero: z.string().nullish(),
  PRV_Direccion: text({ max: 255 }),
}).superRefine(phoneCheck('PRV_Telefono_Pais', 'PRV_Telefono_Numero'));

export const assetSchema = z.object({
  ACT_Codigo_Interno: text({ min: 3, max: 50, pattern: IDENTIFIER }),
  ACT_Serie_Fabricante: text({ min: 3, max: 100, required: true, pattern: IDENTIFIER }),
  ACT_Hostname: text({ max: 100, pattern: HOSTNAME, patternKey: 'validation.hostname' }),
  ACT_Fecha_Compra: pastDate(true),
  ACT_Fin_Garantia: z.string().nullish(),
  ACT_Costo: money(),
  ACT_Moneda: z.string().nullish(),
  TAC_Tipo_Activo: choice(),
  MAR_Marca: choice(false),
  MOD_Modelo: choice(),
  EOP_Estado_Operativo: choice(),
  SED_Sede: choice(false),
});

export const consumableSchema = z.object({
  CON_Nombre: text({ min: 2, max: 100, required: true }),
  CON_Descripcion: text({ max: 255 }),
  CON_Stock_Minimo: integer({ min: 0, max: 1_000_000 }),
  CON_Stock_Actual: integer({ min: 0, max: 1_000_000 }),
});

/** Goods receipt line pieces (GOODS_RECEIPT limits: quantity ≥ 1, cost with 2 decimals, warranty up to 600 months). */
export const receiptPieces = {
  quantity: integer({ min: 1, max: 10_000, required: true }),
  cost: money(true),
  warranty: integer({ min: 0, max: 600 }),
  date: pastDate(true),
};
