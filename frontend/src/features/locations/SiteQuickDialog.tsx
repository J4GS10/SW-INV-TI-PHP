import { useEffect, useMemo, useState } from 'react';
import { Autocomplete, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, MenuItem, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { apiCache } from '../../api/cache';
import { getApiErrorMessage } from '../../api/errors';
import { scopeService, type KnownPlace } from '../../api/scopeService';
import { Dialog } from '../../components/ui/Dialog';
import { CURRENCIES, CURRENCY_LABEL_KEY, type Currency } from '../../utils/currency';
import { PHONE_COUNTRIES } from '../../utils/phone';

interface Props {
  open: boolean;
  onClose: () => void;
  onCreated: (siteId: number) => void;
}

const LOCAL_CURRENCY: Partial<Record<string, Currency>> = { GT: 'GTQ', PE: 'PEN', CH: 'CHF', US: 'USD', SV: 'USD', EC: 'USD', PA: 'USD' };
const unique = (values: (string | null)[]) => [...new Set(values.filter((v): v is string => !!v))];
const same = (a: string | null, b: string) => (a ?? '').trim().toLowerCase() === b.trim().toLowerCase();

/** A site in one form: country, region, city and name. Known places are proposed; the server creates the missing ones together with the site. */
export const SiteQuickDialog = ({ open, onClose, onCreated }: Props) => {
  const { t, i18n } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [places, setPlaces] = useState<KnownPlace[]>([]);
  const [country, setCountry] = useState<string | null>(null);
  const [currency, setCurrency] = useState<Currency | ''>('');
  const [region, setRegion] = useState('');
  const [city, setCity] = useState('');
  const [name, setName] = useState('');
  const [street, setStreet] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return undefined;
    let alive = true;
    scopeService.getPlaces().then((list) => {
      if (!alive) return;
      setPlaces(list);
      // Se propone el país donde la empresa ya tiene ciudades. Uno que solo venga en la instalación no dice dónde está: se elige.
      const inUse = list.find((p) => p.city)?.iso ?? null;
      setCountry(inUse);
      setCurrency((inUse && LOCAL_CURRENCY[inUse]) || '');
    }).catch(() => { if (alive) setPlaces([]); });
    return () => { alive = false; };
  }, [open]);

  const countryName = useMemo(() => {
    const names = new Intl.DisplayNames([i18n.language], { type: 'region' });
    return (iso: string) => { try { return names.of(iso) ?? iso; } catch { return iso; } };
  }, [i18n.language]);
  const countries = useMemo(() => unique([...places.map((p) => p.iso), ...PHONE_COUNTRIES.map((c) => c.iso)])
    .filter((iso) => iso.length === 2).sort((a, b) => countryName(a).localeCompare(countryName(b))), [places, countryName]);
  const ofCountry = places.filter((p) => p.iso === country);
  const knownCountry = ofCountry.length > 0;
  const valid = country !== null && region.trim().length >= 2 && city.trim().length >= 2 && name.trim().length >= 3;

  const save = async () => {
    if (country === null) return;
    setSaving(true);
    try {
      const site = await scopeService.createSite({ country, country_name: countryName(country), currency: currency || null,
        region: region.trim(), city: city.trim(), name: name.trim(), street: street.trim() || null });
      apiCache.clear();
      enqueueSnackbar(t('site_quick.created', { name: name.trim() }), { variant: 'success' });
      setRegion(''); setCity(''); setName(''); setStreet('');
      onCreated(site.SED_Sede);
      onClose();
    } catch (err: unknown) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={open} onClose={onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{t('site_quick.title')}</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ mt: 1 }}>
          <TextField autoFocus fullWidth required label={t('site_quick.name')} value={name} onChange={(e) => setName(e.target.value)}
            helperText={t('site_quick.name_help')} slotProps={{ htmlInput: { maxLength: 150 } }}/>
          <Autocomplete options={countries} value={country} getOptionLabel={countryName}
            onChange={(_, iso) => { setCountry(iso); setCurrency((iso && LOCAL_CURRENCY[iso]) || ''); setRegion(''); setCity(''); }}
            renderInput={(params) => <TextField {...params} required label={t('site_quick.country')}/>}/>
          {country !== null && !knownCountry && (
            <TextField select fullWidth label={t('locations.field_currency')} value={currency} onChange={(e) => setCurrency(e.target.value as Currency | '')}
              helperText={t('locations.currency_help')}>
              <MenuItem value="">{t('locations.no_currency')}</MenuItem>
              {CURRENCIES.map((c) => <MenuItem key={c} value={c}>{t(CURRENCY_LABEL_KEY[c])}</MenuItem>)}
            </TextField>
          )}
          <Autocomplete freeSolo options={unique(ofCountry.map((p) => p.region))} inputValue={region} onInputChange={(_, v) => setRegion(v)}
            renderInput={(params) => <TextField {...params} required label={t('site_quick.region')}/>}/>
          <Autocomplete freeSolo options={unique(ofCountry.filter((p) => same(p.region, region)).map((p) => p.city))} inputValue={city}
            onInputChange={(_, v) => setCity(v)} renderInput={(params) => <TextField {...params} required label={t('site_quick.city')}/>}/>
          <TextField fullWidth label={t('site_quick.street')} value={street} onChange={(e) => setStreet(e.target.value)} slotProps={{ htmlInput: { maxLength: 200 } }}/>
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" onClick={onClose}>{t('common.cancel')}</Button>
        <Button variant="contained" disabled={!valid || saving} onClick={() => { void save(); }}>{saving ? <CircularProgress size={20}/> : t('site_quick.save')}</Button>
      </DialogActions>
    </Dialog>
  );
};
