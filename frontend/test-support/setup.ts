import '@testing-library/jest-dom/vitest';
import { afterEach, vi } from 'vitest';
import { cleanup } from '@testing-library/react';

afterEach(cleanup);

// As in i18next, `t` is the same function on every render: effects that depend on it do not run again.
const translation = vi.hoisted(() => ({ t: (key: string) => key, i18n: { language: 'es' } }));
vi.mock('react-i18next', () => ({
  useTranslation: () => translation,
  initReactI18next: { type: '3rdParty', init: () => undefined },
}));
