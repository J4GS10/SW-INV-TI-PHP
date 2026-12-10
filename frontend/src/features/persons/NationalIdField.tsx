import { useState } from 'react';
import { Button, CircularProgress, MenuItem, Stack, TextField, Typography } from '@mui/material';
import VisibilityIcon from '@mui/icons-material/Visibility';
import { useSnackbar } from 'notistack';
import { useTranslation } from 'react-i18next';
import { getApiErrorMessage } from '../../api/errors';
import { isNationalId, nationalIdName, type NationalId } from '../../utils/nationalId';
import { personService } from './personService';

/** What the form will send: undefined = unchanged, null = remove it. */
export type NationalIdChange = NationalId | null | undefined;

interface Props {
  /** Person being edited; without it, a new one. */
  personId?: string;
  savedCountry?: string | null;
  /** Masked digits of the saved document. */
  hint?: string | null;
  /** Country of the person's site, proposed for a new document. */
  siteCountry?: string | null;
  value: NationalIdChange;
  onChange: (value: NationalIdChange) => void;
}

/**
 * Identity document, only for ADMIN_TI: the saved one stays masked until it is asked for (and that is audited).
 * Its value is not part of the form, so a draft never leaves it in the browser.
 */
export const NationalIdField = ({ personId, savedCountry, hint, siteCountry, value, onChange }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [shown, setShown] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const [chosen, setChosen] = useState<string | null>(null);
  const country = chosen ?? value?.country ?? savedCountry ?? siteCountry ?? 'GT';
  const countries = [...new Set(['GT', 'PE', siteCountry, savedCountry, country].filter((c): c is string => !!c))];
  const name = t(`persons.national_id.${nationalIdName(country)}`);
  const number = value?.number ?? '';
  const invalid = !!number && !isNationalId({ country, number });
  const change = (next: NationalId) => onChange(next.number.trim() ? next : undefined);

  const reveal = async () => {
    if (!personId) return;
    setLoading(true);
    try { setShown((await personService.nationalId(personId))?.number ?? null); }
    catch (err) { enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' }); }
    finally { setLoading(false); }
  };

  return (<Stack spacing={1}>
    <Stack direction="row" spacing={2} alignItems="flex-start">
      <TextField select label={t('persons.national_id.country')} value={country} sx={{ width: 110, flexShrink: 0 }}
        onChange={(e) => { setChosen(e.target.value); if (number) change({ country: e.target.value, number }); }}>
        {countries.map((c) => <MenuItem key={c} value={c}>{c}</MenuItem>)}
      </TextField>
      <TextField fullWidth label={hint && value !== null ? t('persons.national_id.replace', { name }) : name} value={number} autoComplete="off"
        onChange={(e) => change({ country, number: e.target.value })} error={invalid}
        helperText={invalid ? t(`persons.national_id.invalid_${nationalIdName(country)}`) : t('persons.national_id.help')} inputProps={{ maxLength: 25 }}/>
    </Stack>
    {hint && (<Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
      <Typography variant="body2" color="text.secondary" data-testid="national-id-saved">
        {value === null ? t('persons.national_id.will_remove') : `${t('persons.national_id.saved')}: ${savedCountry} ${shown ?? hint}`}
      </Typography>
      {value !== null && !shown && (<Button size="small" startIcon={loading ? <CircularProgress size={14}/> : <VisibilityIcon/>} disabled={loading} onClick={() => { void reveal(); }}>
        {t('persons.national_id.show')}
      </Button>)}
      <Button size="small" color={value === null ? 'primary' : 'warning'} onClick={() => onChange(value === null ? undefined : null)}>
        {value === null ? t('common.undo') : t('persons.national_id.remove')}
      </Button>
    </Stack>)}
  </Stack>);
};
