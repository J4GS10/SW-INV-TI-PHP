import { expect, test } from 'vitest';

import { findNameDuplicates, nombrePersona, splitFullName } from './personas';

test('splits what was typed into the four name fields', () => {
  expect(splitFullName('')).toEqual({ firstName: '', secondName: '', firstLastName: '', secondLastName: '' });
  expect(splitFullName('ana')).toEqual({ firstName: 'Ana', secondName: '', firstLastName: '', secondLastName: '' });
  expect(splitFullName(' ana  pérez ')).toEqual({ firstName: 'Ana', secondName: '', firstLastName: 'Pérez', secondLastName: '' });
  expect(splitFullName('Ana Pérez López')).toEqual({ firstName: 'Ana', secondName: '', firstLastName: 'Pérez', secondLastName: 'López' });
  expect(splitFullName('ana lucía pérez de león')).toEqual({ firstName: 'Ana', secondName: 'Lucía', firstLastName: 'Pérez', secondLastName: 'De León' });
});

const person = (id: string, nombre: string, apellido: string, estado = true) => ({
  PER_Persona: id, PER_Primer_Nombre: nombre, PER_Segundo_Nombre: null, PER_Primer_Apellido: apellido, PER_Segundo_Apellido: null, PER_Estado: estado,
});

test('finds active people with the same name and surname, ignoring accents and case', () => {
  const people = [person('1', 'José', 'Pérez'), person('2', 'Jose', 'Perez', false), person('3', 'José', 'Gómez'), person('4', 'JOSE', 'PÉREZ')];
  expect(findNameDuplicates(people, 'jose', 'perez').map((p) => p.PER_Persona)).toEqual(['1', '4']);
  expect(findNameDuplicates(people, 'José', 'Pérez', '1').map((p) => p.PER_Persona)).toEqual(['4']);
  expect(findNameDuplicates(people, 'J', 'Pérez')).toEqual([]);
});

test('full name skips empty parts', () => {
  expect(nombrePersona({ PER_Primer_Nombre: 'Ana', PER_Segundo_Nombre: null, PER_Primer_Apellido: 'Pérez', PER_Segundo_Apellido: '' })).toBe('Ana Pérez');
});
