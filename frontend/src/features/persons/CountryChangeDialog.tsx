import { useEffect, useState } from 'react';
import { Alert, Autocomplete, Button, Checkbox, CircularProgress, DialogActions, DialogContent, DialogTitle, FormControlLabel, Stack, TextField, Typography } from '@mui/material';
import DescriptionIcon from '@mui/icons-material/Description';
import dayjs from 'dayjs';
import { useSnackbar } from 'notistack';
import { useTranslation } from 'react-i18next';
import { getApiErrorMessage } from '../../api/errors';
import type { SedeAlcance } from '../../api/scopeService';
import { withRowVersion } from '../../api/rowVersion';
import { useFilePreview } from '../../components/file-preview/file-preview-context';
import { SectionCard, SedeField } from '../../components/ui';
import { DateField } from '../../components/ui/DateField';
import { Dialog } from '../../components/ui/Dialog';
import { normalizeLanguage } from '../../types/language';
import type { PersonaResumen } from '../../types/users';
import { isNationalId } from '../../utils/nationalId';
import { accountingService } from '../accounting/accountingService';
import { movementService } from '../operations/movementService';
import { NationalIdField, type NationalIdChange } from './NationalIdField';
import { personService, type ActivoVigente } from './personService';
import { TransferPriceField, type TransferPrice } from './TransferPriceField';

type AreaWithPath = Awaited<ReturnType<typeof movementService.getAreas>>[number];

interface Props {
  person: PersonaResumen;
  /** Sites of other countries. */
  sites: SedeAlcance[];
  onClose: (done: boolean) => void;
}

/**
 * The person stops working in one country and goes on in another. Their previous job is kept in the same file, and each asset
 * they hold stays with the country that owns it or is transferred to the new site. Mount it to open it: it starts empty.
 */
export const CountryChangeDialog = ({ person, sites, onClose }: Props) => {
  const { t, i18n } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { showBlob } = useFilePreview();
  const today = dayjs().format('YYYY-MM-DD');
  const [site, setSite] = useState<number | ''>('');
  const [startedOn, setStartedOn] = useState(today);
  const [code, setCode] = useState('');
  const [nationalId, setNationalId] = useState<NationalIdChange>(undefined);
  const [assets, setAssets] = useState<ActivoVigente[] | null>(null);
  const [failed, setFailed] = useState(false);
  const [transfer, setTransfer] = useState<string[]>([]);
  const [prices, setPrices] = useState<Record<string, TransferPrice>>({});
  const [areas, setAreas] = useState<AreaWithPath[]>([]);
  const [area, setArea] = useState<AreaWithPath | null>(null);
  const [sending, setSending] = useState(false);

  useEffect(() => {
    let alive = true;
    personService.asignacionesVigentes(person.PER_Persona).then((a) => { if (alive) setAssets(a); }).catch(() => { if (alive) setFailed(true); });
    movementService.getAreas().then((a) => { if (alive) setAreas(a); }).catch(() => { if (alive) setFailed(true); });
    return () => { alive = false; };
  }, [person.PER_Persona]);

  const chosen = sites.find((s) => s.SED_Sede === site);
  const wrongId = !!nationalId && !isNationalId(nationalId);
  const incomplete = site === '' || !startedOn || assets === null || wrongId || (transfer.length > 0 && !area) || transfer.some((id) => !prices[id]);

  const report = async () => {
    try {
      showBlob(await accountingService.transferReport(transfer, normalizeLanguage(i18n.resolvedLanguage)), `${t('country_change.report_file')}.pdf`);
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
    }
  };

  const save = async () => {
    if (site === '') return;
    setSending(true);
    try {
      await personService.changeCountry(person.PER_Persona, withRowVersion({
        site, started_on: startedOn, employee_code: code.trim() || null, ...(nationalId ? { national_id: nationalId } : {}),
        area: transfer.length > 0 ? area?.ARE_Area ?? null : null, transfer: transfer.map((asset) => ({ asset, ...prices[asset] })),
      }, person));
      enqueueSnackbar(t('country_change.done', { site: chosen?.SED_Nombre ?? '' }), { variant: 'success' });
      onClose(true);
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setSending(false);
    }
  };

  return (
    <Dialog open onClose={() => onClose(false)} maxWidth="sm" fullWidth>
      <DialogTitle>{t('country_change.title')}</DialogTitle>
      <DialogContent dividers>
        <Stack spacing={2}>
          <Typography variant="body2" color="text.secondary">{t('country_change.help')}</Typography>
          {failed && <Alert severity="error">{t('common.error_loading')}</Alert>}
          <SectionCard title={t('country_change.new_job')}>
            <Stack spacing={2}>
              <SedeField required label={t('country_change.site')} sedes={sites} value={site} onChange={(v) => { setSite(v); setArea(null); }}/>
              <DateField required fullWidth label={t('country_change.started_on')} value={startedOn} onChange={(e) => setStartedOn(e.target.value)}
                inputProps={{ max: today }} helperText={t('country_change.started_on_help')}/>
              <TextField label={t('persons.employee_code')} value={code} onChange={(e) => setCode(e.target.value)} inputProps={{ maxLength: 30 }}/>
              <NationalIdField siteCountry={chosen?.pais_iso} value={nationalId} onChange={setNationalId}/>
            </Stack>
          </SectionCard>
          <SectionCard title={t('country_change.assets')}>
            {assets === null ? !failed && <CircularProgress size={20}/> : assets.length === 0 ? <Typography variant="body2">{t('persons.no_assets')}</Typography> : (
              <Stack spacing={1}>
                <Typography variant="body2" color="text.secondary">{t('country_change.assets_help')}</Typography>
                {assets.map((a) => (
                  <FormControlLabel key={a.MOV_Movimiento} label={[a.activo?.ACT_Codigo_Interno, a.activo?.ACT_Hostname].filter(Boolean).join(' · ')}
                    control={<Checkbox checked={transfer.includes(a.ACT_Activo)}
                      onChange={(e) => setTransfer((ids) => (e.target.checked ? [...ids, a.ACT_Activo] : ids.filter((id) => id !== a.ACT_Activo)))}/>}/>
                ))}
                {transfer.length > 0 && (<>
                  {assets.filter((a) => transfer.includes(a.ACT_Activo)).map((a) => (
                    <TransferPriceField key={a.ACT_Activo} asset={a.ACT_Activo} code={a.activo?.ACT_Codigo_Interno ?? ''}
                      alreadyThere={(id) => !!chosen && sites.some((s) => s.SED_Sede === id && s.pais_iso === chosen.pais_iso)}
                      onChange={(price) => setPrices((all) => ({ ...all, [a.ACT_Activo]: price }))}/>
                  ))}
                  <Autocomplete options={areas.filter((a) => a.SED_Sede === site)} value={area} onChange={(_e, v) => setArea(v)}
                    getOptionLabel={(a) => a.ruta} isOptionEqualToValue={(a, b) => a.ARE_Area === b.ARE_Area}
                    noOptionsText={t(site === '' ? 'country_change.area_help' : 'country_change.no_areas')}
                    renderInput={(p) => <TextField {...p} required label={t('country_change.area')}/>}/>
                  <Alert severity="info" action={<Button size="small" color="inherit" startIcon={<DescriptionIcon/>} onClick={() => void report()}>{t('country_change.report')}</Button>}>
                    {t('country_change.report_help')}
                  </Alert>
                </>)}
              </Stack>
            )}
          </SectionCard>
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" onClick={() => onClose(false)}>{t('common.cancel')}</Button>
        <Button variant="contained" disabled={incomplete || sending} onClick={() => void save()}>{t('country_change.confirm')}</Button>
      </DialogActions>
    </Dialog>
  );
};
