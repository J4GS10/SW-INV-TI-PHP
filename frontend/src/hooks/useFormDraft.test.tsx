import { act, render, screen } from '@testing-library/react';
import { useState, type ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import { AuthContext, type AuthContextType } from '../context/auth-context';
import { DRAFT_TTL_MS, draftKey, saveDraft } from '../utils/formDraft';
import { DRAFT_SAVE_DELAY_MS, useFormDraft, type FormDraft } from './useFormDraft';

interface Values { name: string; password: string }

interface Probe { draft: FormDraft; setName: (v: string) => void; setPassword: (v: string) => void }
let probe: Probe;
const expose = (p: Probe) => { probe = p; };

function Form({ active = true, record, base }: { active?: boolean; record?: number; base?: number }) {
  const [values, setValues] = useState<Values>({ name: '', password: '' });
  const draft = useFormDraft({ form: 'person', record, base, version: 1, values, dirty: values.name !== '', active, onRestore: setValues });
  expose({
    draft,
    setName: (name) => setValues((v) => ({ ...v, name })),
    setPassword: (password) => setValues((v) => ({ ...v, password })),
  });
  return <span data-testid="name">{values.name}</span>;
}
const setName = (v: string) => probe.setName(v);
const setPassword = (v: string) => probe.setPassword(v);

const asUser = (sub: string, node: ReactNode) => (
  <AuthContext.Provider value={{ user: { sub, role: 'ADMIN_TI', exp: 0 } } as unknown as AuthContextType}>{node}</AuthContext.Provider>
);
const stored = (user: string, record?: number) => JSON.parse(window.localStorage.getItem(draftKey(user, 'person', record)) ?? 'null') as { data: Values } | null;

beforeEach(() => vi.useFakeTimers());
afterEach(() => { vi.useRealTimers(); window.localStorage.clear(); });

test('saves what is typed after a short delay, without the password', () => {
  render(asUser('ana', <Form />));
  act(() => { setName('Ana Pérez'); setPassword('secreta'); });
  expect(stored('ana')).toBeNull();
  act(() => { vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS); });
  expect(stored('ana')?.data).toEqual({ name: 'Ana Pérez' });
});

test('a clean form writes nothing', () => {
  render(asUser('ana', <Form />));
  act(() => { setPassword('x'); vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS * 2); });
  expect(stored('ana')).toBeNull();
});

test('reopening offers the draft and continuing restores it', () => {
  saveDraft(draftKey('ana', 'person'), 1, { name: 'Ana Pérez' });
  render(asUser('ana', <Form />));
  expect(probe.draft.pending).not.toBeNull();
  act(() => probe.draft.restore());
  expect(screen.getByTestId('name').textContent).toBe('Ana Pérez');
  expect(probe.draft.pending).toBeNull();
});

test('discarding removes the draft', () => {
  saveDraft(draftKey('ana', 'person'), 1, { name: 'Ana Pérez' });
  render(asUser('ana', <Form />));
  act(() => probe.draft.discard());
  expect(probe.draft.pending).toBeNull();
  expect(stored('ana')).toBeNull();
});

test('a pending draft is not overwritten before the user decides', () => {
  saveDraft(draftKey('ana', 'person'), 1, { name: 'Ana Pérez' });
  render(asUser('ana', <Form />));
  act(() => { setName('Otra'); vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS * 2); });
  expect(stored('ana')?.data.name).toBe('Ana Pérez');
});

test('clear after saving removes it and stops writing until the form is clean', () => {
  render(asUser('ana', <Form />));
  act(() => { setName('Ana'); });
  act(() => { vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS); });
  expect(stored('ana')?.data.name).toBe('Ana');
  act(() => probe.draft.clear());
  act(() => { setName('Ana 2'); });
  act(() => { vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS * 2); });
  expect(stored('ana')).toBeNull();
  act(() => { setName(''); });
  act(() => { setName('Nueva'); });
  act(() => { vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS); });
  expect(stored('ana')?.data.name).toBe('Nueva');
});

test('an expired draft is reported as outdated, not offered', () => {
  saveDraft(draftKey('ana', 'person'), 1, { name: 'Vieja' }, Date.now() - DRAFT_TTL_MS - 1000);
  render(asUser('ana', <Form />));
  expect(probe.draft.pending).toBeNull();
  expect(probe.draft.outdated).toBe(true);
});

test('each user sees only their own drafts, and each record its own', () => {
  saveDraft(draftKey('ana', 'person'), 1, { name: 'De Ana' });
  saveDraft(draftKey('ana', 'person', 7), 1, { name: 'Editando 7' });
  const { unmount } = render(asUser('luis', <Form />));
  expect(probe.draft.pending).toBeNull();
  unmount();
  render(asUser('ana', <Form record={7} />));
  act(() => probe.draft.restore());
  expect(screen.getByTestId('name').textContent).toBe('Editando 7');
});

test('a draft written over an older version of the record says so', () => {
  saveDraft(draftKey('ana', 'person', 7), 1, { name: 'De Ana' }, Date.now(), 3);
  const { unmount } = render(asUser('ana', <Form record={7} base={3} />));
  expect(probe.draft.pending?.stale).toBe(false);
  unmount();
  render(asUser('ana', <Form record={7} base={4} />));
  expect(probe.draft.pending?.stale).toBe(true);
});

test('a closed dialog neither offers nor saves', () => {
  saveDraft(draftKey('ana', 'person'), 1, { name: 'Ana' });
  render(asUser('ana', <Form active={false} />));
  expect(probe.draft.pending).toBeNull();
});

test('without a session nothing is stored', () => {
  render(<AuthContext.Provider value={{ user: null } as unknown as AuthContextType}><Form /></AuthContext.Provider>);
  act(() => { setName('Ana'); vi.advanceTimersByTime(DRAFT_SAVE_DELAY_MS); });
  expect(window.localStorage.length).toBe(0);
});
