import { useState } from 'react';
import { beforeEach, expect, test, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { NationalIdField, type NationalIdChange } from './NationalIdField';
import { personService } from './personService';

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }));
vi.mock('./personService', () => ({ personService: { nationalId: vi.fn() } }));

const changes: NationalIdChange[] = [];
const Form = (props: { hint?: string }) => {
  const [value, setValue] = useState<NationalIdChange>(undefined);
  return <NationalIdField personId="p1" savedCountry={props.hint ? 'GT' : null} hint={props.hint} siteCountry="PE" value={value}
    onChange={(next) => { changes.push(next); setValue(next); }}/>;
};

beforeEach(() => { changes.length = 0; vi.clearAllMocks(); });

test('a new document proposes the country of the site and points out a wrong number', () => {
  render(<Form/>);
  fireEvent.change(screen.getByLabelText('persons.national_id.PE'), { target: { value: '123' } });
  expect(screen.getByText('persons.national_id.invalid_PE')).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('persons.national_id.PE'), { target: { value: '12345678' } });
  expect(changes[changes.length - 1]).toEqual({ country: 'PE', number: '12345678' });
  expect(screen.queryByText('persons.national_id.invalid_PE')).toBeNull();
});

test('the saved document stays masked until it is asked for, and can be removed or kept', async () => {
  vi.mocked(personService.nationalId).mockResolvedValue({ country: 'GT', number: '1234567890101' });
  render(<Form hint="•••• 5678"/>);
  expect(screen.getByTestId('national-id-saved')).toHaveTextContent('•••• 5678');
  expect(personService.nationalId).not.toHaveBeenCalled();
  fireEvent.click(screen.getByText('persons.national_id.show'));
  await waitFor(() => expect(screen.getByTestId('national-id-saved')).toHaveTextContent('1234567890101'));
  fireEvent.click(screen.getByText('persons.national_id.remove'));
  expect(changes[changes.length - 1]).toBeNull();
  fireEvent.click(screen.getByText('common.undo'));
  expect(changes[changes.length - 1]).toBeUndefined();
});
