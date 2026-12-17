import { useEffect, useEffectEvent, useState } from 'react';

import { fireEvent, render, screen } from '@testing-library/react';
import { expect, test } from 'vitest';

import { useSuggestion } from './useSuggestion';

/** Like the real dialogs: the form is emptied when it opens, after the suggestion's own effect. */
const Form = ({ open }: { open: boolean }) => {
  const [site, setSite] = useState('');
  useSuggestion<string>({ current: site, empty: '', enabled: open, apply: setSite, suggestion: { value: 'Norte', reason: 'única sede' } });
  const clear = useEffectEvent(() => setSite(''));
  useEffect(() => { if (open) clear(); }, [open]);
  return <input aria-label="site" value={site} onChange={(e) => setSite(e.target.value)}/>;
};

const field = () => screen.getByLabelText<HTMLInputElement>('site');

test('the suggestion is applied every time the dialog opens, not only the first one', () => {
  const { rerender } = render(<Form open/>);
  expect(field().value).toBe('Norte');
  rerender(<Form open={false}/>);
  rerender(<Form open/>);
  expect(field().value).toBe('Norte');
});

test('what the user chose, or cleared, is respected while it stays open', () => {
  const { rerender } = render(<Form open/>);
  fireEvent.change(field(), { target: { value: 'Sur' } });
  rerender(<Form open/>);
  expect(field().value).toBe('Sur');
  fireEvent.change(field(), { target: { value: '' } });
  rerender(<Form open/>);
  expect(field().value).toBe('');
});
