import { useMemo, useState } from 'react';
import { Box, MenuItem, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';

import { PHONE_COUNTRIES, countryByCode, countryName, digitsOnly, flagOf, formatNational, phoneProblem } from '../../utils/phone';

interface Props {
  label: string;
  /** Calling code without «+» (502). */
  country: string;
  /** National number, digits only. */
  number: string;
  onChange: (country: string, number: string) => void;
  helperText?: string;
  disabled?: boolean;
}

/**
 * Phone in two parts: the country (flag, name and +code) and the national number, typed with the phone
 * keypad and shown in groups of four. It warns when the length does not match the country.
 */
export const PhoneField = ({ label, country, number, onChange, helperText, disabled }: Props) => {
  const { t, i18n } = useTranslation();
  const [touched, setTouched] = useState(false);
  // Several countries share +1: remember which one was picked, for its flag and name.
  const [iso, setIso] = useState<string | null>(null);
  const selected = (iso && PHONE_COUNTRIES.find((c) => c.iso === iso && c.code === country)) || countryByCode(country);
  const options = useMemo(() => [...PHONE_COUNTRIES]
    .map((c) => ({ ...c, name: countryName(c.iso, i18n.language) }))
    .sort((a, b) => a.name.localeCompare(b.name, i18n.language)), [i18n.language]);
  const problem = phoneProblem(country, number);
  const showProblem = problem !== null && (touched || digitsOnly(number).length >= (selected?.max ?? 15));
  const message = problem === 'country' ? t('phone.invalid_country')
    : t(selected && selected.min === selected.max ? 'phone.invalid_length_exact' : 'phone.invalid_length_range', { min: selected?.min ?? 0, max: selected?.max ?? 0 });

  return (
    <Stack direction="row" spacing={1} alignItems="flex-start">
      <TextField select label={t('phone.country')} value={selected?.iso ?? ''} disabled={disabled} sx={{ width: 132, flexShrink: 0 }}
        onChange={(e) => {
          const picked = PHONE_COUNTRIES.find((c) => c.iso === e.target.value);
          if (!picked) return;
          setIso(picked.iso);
          onChange(picked.code, number);
        }}
        slotProps={{ select: { renderValue: (value) => {
          const c = PHONE_COUNTRIES.find((x) => x.iso === value);
          return c ? `${flagOf(c.iso)} +${c.code}` : '';
        } }, htmlInput: { 'aria-label': t('phone.country') } }}>
        {options.map((c) => (
          <MenuItem key={c.iso} value={c.iso}>
            <Box component="span" sx={{ mr: 1 }}>{flagOf(c.iso)}</Box>
            <Box component="span" sx={{ flex: 1 }}>{c.name}</Box>
            <Box component="span" sx={{ ml: 2, color: 'text.secondary' }}>+{c.code}</Box>
          </MenuItem>
        ))}
      </TextField>
      <TextField fullWidth label={label} value={formatNational(number)} disabled={disabled} placeholder={selected?.code === '502' ? '5555 1234' : undefined}
        onChange={(e) => onChange(country, digitsOnly(e.target.value).slice(0, selected?.max ?? 15))}
        onBlur={() => setTouched(true)}
        error={showProblem}
        helperText={showProblem ? message : helperText ?? t('phone.help')}
        slotProps={{ htmlInput: { inputMode: 'tel', autoComplete: 'tel-national' } }}/>
    </Stack>
  );
};
