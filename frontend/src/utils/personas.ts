import type { PersonaResumen } from '../types/users';

type Nombres = Pick<PersonaResumen, 'PER_Primer_Nombre' | 'PER_Segundo_Nombre' | 'PER_Primer_Apellido' | 'PER_Segundo_Apellido'>;

/** Nombre completo de una persona (omite los campos vacíos). */
export const nombrePersona = (p: Nombres): string =>
  [p.PER_Primer_Nombre, p.PER_Segundo_Nombre, p.PER_Primer_Apellido, p.PER_Segundo_Apellido].filter(Boolean).join(' ');

export interface NameParts {
  firstName: string;
  secondName: string;
  firstLastName: string;
  secondLastName: string;
}

const capitalise = (word: string): string => word.charAt(0).toLocaleUpperCase('es') + word.slice(1);

/**
 * What was typed in a person selector, split into the four name fields:
 * 1 word → first name; 2 → name and surname; 3 → name and both surnames; 4 or more → two names and two surnames.
 */
export const splitFullName = (text: string): NameParts => {
  const words = text.trim().split(/\s+/).filter(Boolean).map(capitalise);
  const empty = { firstName: '', secondName: '', firstLastName: '', secondLastName: '' };
  if (words.length === 0) return empty;
  if (words.length === 1) return { ...empty, firstName: words[0] };
  if (words.length === 2) return { ...empty, firstName: words[0], firstLastName: words[1] };
  if (words.length === 3) return { ...empty, firstName: words[0], firstLastName: words[1], secondLastName: words[2] };
  return { firstName: words[0], secondName: words[1], firstLastName: words[2], secondLastName: words.slice(3).join(' ') };
};

const plain = (value: string | null | undefined): string =>
  (value ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

/** Active people with the same first name and first surname (accents and case ignored): likely the same person. */
export const findNameDuplicates = <P extends Nombres & { PER_Persona: string; PER_Estado?: boolean | null }>(
  people: readonly P[], firstName: string, firstLastName: string, exceptId?: string,
): P[] => {
  const name = plain(firstName);
  const surname = plain(firstLastName);
  if (name.length < 2 || surname.length < 2) return [];
  return people.filter((p) => p.PER_Persona !== exceptId && p.PER_Estado !== false
    && plain(p.PER_Primer_Nombre) === name && plain(p.PER_Primer_Apellido) === surname);
};
