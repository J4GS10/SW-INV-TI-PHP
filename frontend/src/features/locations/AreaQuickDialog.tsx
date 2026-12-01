import { useEffect, useState } from 'react';
import { Alert, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, MenuItem, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { apiCache } from '../../api/cache';
import { getApiErrorMessage } from '../../api/errors';
import { CatalogField } from '../../components/CatalogField';
import { SedeField } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { useSedes } from '../../hooks/useSedes';
import type { Area, Edificio, Nivel } from '../../types/geo';
import { movementService } from '../operations/movementService';
import { locationService } from './locationService';

/** Choice of building or floor: an existing one, or «new» (typed right there). */
type Choice = number | '' | 'new';

export type AreaWithPath = Area & { ruta?: string; SED_Sede?: number };

interface Props {
  open: boolean;
  /** What was typed in the area selector. */
  initialName?: string;
  /** Site to start from (e.g. the person's); otherwise the only one in scope. */
  defaultSite?: number | null;
  onClose: () => void;
  onCreated: (area: AreaWithPath) => void;
}

/**
 * Short form to create an area without leaving the form below: site (in scope), building and floor —
 * each can be created right there if the site has none yet —, name, type and access.
 * Same server rules as Ubicaciones (POST /geo/edificios, /geo/niveles, /geo/areas, all checked against the scope).
 */
export const AreaQuickDialog = ({ open, initialName, defaultSite, onClose, onCreated }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { sedes, loading: loadingSedes, unica } = useSedes(open);
  const [site, setSite] = useState<number | ''>('');
  const [buildings, setBuildings] = useState<Edificio[]>([]);
  const [building, setBuilding] = useState<Choice>('');
  const [newBuilding, setNewBuilding] = useState('');
  const [floors, setFloors] = useState<Nivel[]>([]);
  const [floor, setFloor] = useState<Choice>('');
  const [newFloor, setNewFloor] = useState('');
  const [name, setName] = useState('');
  const [areaType, setAreaType] = useState<number | null>(null);
  const [access, setAccess] = useState('General');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    setName((initialName ?? '').trim());
    setAreaType(null);
    setAccess('General');
    setNewBuilding('');
    setNewFloor('');
  }, [open, initialName]);

  // Starting site: the given one if it is in scope, else the only one.
  useEffect(() => {
    if (!open || loadingSedes) return;
    const preferred = defaultSite && sedes.some((s) => s.SED_Sede === defaultSite) ? defaultSite : unica?.SED_Sede ?? '';
    setSite(preferred);
  }, [open, loadingSedes, defaultSite, sedes, unica]);

  // Buildings of the site: with one it is chosen; with none, it is created here.
  useEffect(() => {
    if (!open || site === '') return undefined;
    let alive = true;
    locationService.getEdificios(site).then((list) => {
      if (!alive) return;
      setBuildings(list);
      setBuilding(list.length === 1 ? list[0].EDI_Edificio : list.length === 0 ? 'new' : '');
    }).catch(() => { if (alive) { setBuildings([]); setBuilding('new'); } });
    return () => { alive = false; };
  }, [open, site]);

  // Floors of the building, same rule.
  useEffect(() => {
    if (typeof building !== 'number') return undefined;
    let alive = true;
    locationService.getNiveles(building).then((list) => {
      if (!alive) return;
      setFloors(list);
      setFloor(list.length === 1 ? list[0].NIV_Nivel : list.length === 0 ? 'new' : '');
    }).catch(() => { if (alive) { setFloors([]); setFloor('new'); } });
    return () => { alive = false; };
  }, [building]);

  const changeSite = (value: number | '') => { setSite(value); setBuildings([]); setBuilding(''); setFloors([]); setFloor(''); };
  const changeBuilding = (value: Choice) => { setBuilding(value); setFloors([]); setFloor(value === 'new' ? 'new' : ''); };

  const buildingOk = typeof building === 'number' || (building === 'new' && newBuilding.trim() !== '');
  const floorOk = typeof floor === 'number' || (floor === 'new' && newFloor.trim() !== '');
  const canSave = site !== '' && buildingOk && floorOk && name.trim().length >= 2 && !saving;

  const save = async () => {
    if (site === '') return;
    setSaving(true);
    try {
      // Each step keeps what it created, so a retry after a failure does not duplicate the building or floor.
      let buildingId: number;
      if (building === 'new') {
        const created = await locationService.createEdificio({ EDI_Nombre: newBuilding.trim(), SED_Sede: site });
        buildingId = created.EDI_Edificio;
        setBuildings((all) => [...all, created]);
        setBuilding(buildingId);
      } else {
        buildingId = building as number;
      }
      let floorId: number;
      if (floor === 'new' || floor === '') {
        const created = await locationService.createNivel({ NIV_Numero_Piso: newFloor.trim(), EDI_Edificio: buildingId });
        floorId = created.NIV_Nivel;
        setFloors((all) => [...all, created]);
        setFloor(floorId);
      } else {
        floorId = floor;
      }
      const area = await locationService.createArea({
        ARE_Nombre: name.trim(), ARE_Tipo_Acceso: access, NIV_Nivel: floorId,
        ...(areaType !== null ? { TAR_Tipo_Area: areaType } : {}),
      } as Partial<Area>);
      apiCache.clear();
      const withPath = (await movementService.getAreas().catch(() => [])).find((a) => a.ARE_Area === area.ARE_Area);
      enqueueSnackbar(t('area_quick.created', { name: area.ARE_Nombre }), { variant: 'success' });
      onCreated(withPath ?? area);
      onClose();
    } catch (err: unknown) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const typingFloor = floor === 'new' || (typeof building === 'number' && floors.length === 0) || building === 'new';

  return (
    <Dialog open={open} onClose={() => onClose()} maxWidth="xs" fullWidth>
      <DialogTitle>{t('area_quick.title')}</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ mt: 1 }}>
          <SedeField value={site} onChange={changeSite} sedes={sedes} loading={loadingSedes} required helperText={t('area_quick.site_help')}/>
          {site !== '' && (
            <TextField select fullWidth required label={t('area_quick.building')} value={building}
              onChange={(e) => changeBuilding(e.target.value === 'new' ? 'new' : Number(e.target.value))}>
              {buildings.map((b) => <MenuItem key={b.EDI_Edificio} value={b.EDI_Edificio}>{b.EDI_Nombre}</MenuItem>)}
              <MenuItem value="new">{t('area_quick.new_building')}</MenuItem>
            </TextField>
          )}
          {building === 'new' && (
            <TextField fullWidth required label={t('area_quick.building_name')} value={newBuilding}
              onChange={(e) => setNewBuilding(e.target.value)} inputProps={{ maxLength: 100 }}
              helperText={buildings.length === 0 ? t('area_quick.no_buildings') : undefined}/>
          )}
          {building !== '' && !typingFloor && (
            <TextField select fullWidth required label={t('area_quick.floor')} value={floor}
              onChange={(e) => setFloor(e.target.value === 'new' ? 'new' : Number(e.target.value))}>
              {floors.map((f) => <MenuItem key={f.NIV_Nivel} value={f.NIV_Nivel}>{f.NIV_Alias ? `${f.NIV_Numero_Piso} · ${f.NIV_Alias}` : f.NIV_Numero_Piso}</MenuItem>)}
              <MenuItem value="new">{t('area_quick.new_floor')}</MenuItem>
            </TextField>
          )}
          {building !== '' && typingFloor && (
            <TextField fullWidth required label={t('area_quick.floor_number')} value={newFloor} placeholder="1"
              onChange={(e) => { setFloor('new'); setNewFloor(e.target.value); }} inputProps={{ maxLength: 50 }}
              helperText={t('area_quick.floor_help')}/>
          )}
          <TextField fullWidth required label={t('area_quick.name')} value={name} onChange={(e) => setName(e.target.value)}
            inputProps={{ maxLength: 150 }} error={name !== '' && name.trim().length < 2}
            helperText={t('area_quick.name_help')}/>
          <CatalogField clave="tipos-area" label={t('locations.field_area_type')} value={areaType} onChange={(v) => setAreaType(v === null || v === '' ? null : Number(v))}/>
          <TextField select fullWidth label={t('locations.field_access_type')} value={access} onChange={(e) => setAccess(e.target.value)}
            helperText={t('area_quick.access_help')}>
            <MenuItem value="General">{t('locations.access.General')}</MenuItem>
            <MenuItem value="Restringido">{t('locations.access.Restringido')}</MenuItem>
          </TextField>
          {sedes.length === 0 && !loadingSedes && <Alert severity="warning">{t('area_quick.no_sites')}</Alert>}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={() => onClose()} color="inherit">{t('common.cancel')}</Button>
        <Button variant="contained" disabled={!canSave} onClick={() => { void save(); }}>
          {saving ? <CircularProgress size={20}/> : t('area_quick.save')}
        </Button>
      </DialogActions>
    </Dialog>
  );
};
