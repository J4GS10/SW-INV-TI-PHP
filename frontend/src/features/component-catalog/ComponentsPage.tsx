import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  Autocomplete, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle, FormControlLabel,
  IconButton, MenuItem, Stack, Switch, Tab, TableCell, TableRow, Tabs, TextField, Tooltip, Typography,
} from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import EditIcon from '@mui/icons-material/Edit';
import MergeIcon from '@mui/icons-material/CallMerge';
import BlockIcon from '@mui/icons-material/Block';
import RestoreIcon from '@mui/icons-material/Restore';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { DataTableShell, EmptyState } from '../../components/ui';
import { getApiErrorMessage } from '../../api/errors';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { usePermissions } from '../../hooks/usePermissions';
import { useSedes } from '../../hooks/useSedes';
import { ComponentDialog } from './ComponentDialog';
import { componentService, type CatalogComponent, type CatalogSpecType, type ComponentUsage, type UsageLevel } from './componentService';

const LEVELS: UsageLevel[] = ['manufacturer', 'family', 'generation', 'model'];

/**
 * Master catalog of components, inside the catalog center: each processor, operating system or graphics card
 * once, with how many assets use it. IT administrators correct, deactivate and merge duplicates; the usage
 * view counts assets and the people who hold them by maker, family, generation or exact model.
 */
export const ComponentsPage = () => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { canOperate, canAdminInventory } = usePermissions();
  const { sedes } = useSedes();
  const tick = useLiveTick();
  const [types, setTypes] = useState<CatalogSpecType[]>([]);
  const [type, setType] = useState<number | null>(null);
  const [view, setView] = useState<'list' | 'usage'>('list');
  const [inactive, setInactive] = useState(false);
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<CatalogComponent[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<CatalogComponent | null | undefined>(undefined);
  const [merging, setMerging] = useState<CatalogComponent | null>(null);
  const [target, setTarget] = useState<CatalogComponent | null>(null);
  const [level, setLevel] = useState<UsageLevel>('family');
  const [site, setSite] = useState<number | ''>('');
  const [usage, setUsage] = useState<ComponentUsage[]>([]);

  useEffect(() => {
    componentService.types().then((list) => {
      setTypes(list);
      setType((current) => current ?? list[0]?.id ?? null);
    }).catch(() => setTypes([]));
  }, [tick]);

  const load = useCallback(async () => {
    if (type === null) return;
    setLoading(true);
    try {
      if (view === 'list') setRows(await componentService.list(type, inactive));
      else setUsage(await componentService.usage(type, level, site === '' ? undefined : site));
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' });
    } finally {
      setLoading(false);
    }
  }, [type, view, inactive, level, site, enqueueSnackbar, t]);
  useEffect(() => { void load(); }, [load, tick]);

  const current = types.find((x) => x.id === type);
  const shown = useMemo(() => {
    const q = search.trim().toLowerCase();
    return q ? rows.filter((r) => `${r.name} ${r.manufacturer} ${r.family} ${r.model ?? ''}`.toLowerCase().includes(q)) : rows;
  }, [rows, search]);

  const toggle = async (c: CatalogComponent) => {
    try {
      await componentService.setActive(c.id, !c.active, c.row_version);
      enqueueSnackbar(t(c.active ? 'component_catalog.deactivated' : 'component_catalog.reactivated', { name: c.name }), { variant: 'success' });
      await load();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    }
  };

  const merge = async () => {
    if (!merging || !target) return;
    try {
      const result = await componentService.merge(merging.id, target.id);
      enqueueSnackbar(t('component_catalog.merged', { from: merging.name, into: target.name, count: result.assets }), { variant: 'success' });
      setMerging(null);
      setTarget(null);
      await load();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    }
  };

  if (types.length === 0) return <EmptyState compact title={t('component_catalog.no_types')}/>;

  const totals = usage.reduce((acc, u) => ({ assets: acc.assets + u.assets, people: acc.people + u.people }), { assets: 0, people: 0 });
  const usageLabel = (u: ComponentUsage) => u.name ?? [u.manufacturer, u.family, u.generation].filter(Boolean).join(' · ');

  return (
    <Box>
      <Tabs value={type ?? false} onChange={(_, v: number) => setType(v)} variant="scrollable" allowScrollButtonsMobile sx={{ mb: 2 }}>
        {types.map((x) => <Tab key={x.id} value={x.id} label={`${x.name} (${x.active})`}/>)}
      </Tabs>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }} sx={{ mb: 2 }}>
        <TextField select size="small" label={t('component_catalog.view')} value={view} onChange={(e) => setView(e.target.value as 'list' | 'usage')} sx={{ minWidth: 180 }}>
          <MenuItem value="list">{t('component_catalog.view_list')}</MenuItem>
          <MenuItem value="usage">{t('component_catalog.view_usage')}</MenuItem>
        </TextField>
        {view === 'list' ? (<>
          <TextField size="small" label={t('common.search')} value={search} onChange={(e) => setSearch(e.target.value)} sx={{ minWidth: 220 }}/>
          {canAdminInventory && <FormControlLabel control={<Switch checked={inactive} onChange={(_, v) => setInactive(v)}/>} label={t('component_catalog.show_inactive')}/>}
          <Box sx={{ flex: 1 }}/>
          {canOperate && <Button variant="contained" startIcon={<AddIcon/>} onClick={() => setEditing(null)}>{t('component_catalog.add')}</Button>}
        </>) : (<>
          <TextField select size="small" label={t('component_catalog.level')} value={level} onChange={(e) => setLevel(e.target.value as UsageLevel)} sx={{ minWidth: 180 }}>
            {LEVELS.map((l) => <MenuItem key={l} value={l}>{t(`component_catalog.levels.${l}`)}</MenuItem>)}
          </TextField>
          <TextField select size="small" label={t('inventory_count.site')} value={site} onChange={(e) => setSite(e.target.value === '' ? '' : Number(e.target.value))} sx={{ minWidth: 200 }}>
            <MenuItem value="">{t('month_end.all_sites')}</MenuItem>
            {sedes.map((s) => <MenuItem key={s.SED_Sede} value={s.SED_Sede}>{s.SED_Nombre}</MenuItem>)}
          </TextField>
        </>)}
      </Stack>

      {view === 'list' ? (
        <DataTableShell
          loading={loading}
          rows={shown}
          emptyTitle={t('component_catalog.empty')}
          columns={[
            { key: 'name', label: t('component_catalog.name') },
            { key: 'manufacturer', label: t('component_catalog.manufacturer') },
            { key: 'family', label: t('component_catalog.family') },
            { key: 'generation', label: t('component_catalog.generation') },
            { key: 'model', label: t('component_catalog.model') },
            { key: 'assets', label: t('component_catalog.assets'), align: 'right' as const },
            ...(canAdminInventory ? [{ key: 'actions', label: '', align: 'right' as const }] : []),
          ]}
          renderRow={(c) => (
            <TableRow key={c.id} hover sx={c.active ? undefined : { opacity: 0.6 }}>
              <TableCell>
                {c.name}
                {!c.active && <Chip size="small" sx={{ ml: 1 }} label={t(c.merged_into ? 'component_catalog.merged_chip' : 'component_catalog.inactive_chip')}/>}
              </TableCell>
              <TableCell>{c.manufacturer}</TableCell>
              <TableCell>{c.family}</TableCell>
              <TableCell>{c.generation ?? '—'}</TableCell>
              <TableCell>{c.model ?? '—'}</TableCell>
              <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{c.assets}</TableCell>
              {canAdminInventory && (
                <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                  {!c.merged_into && (<>
                    <Tooltip title={t('common.edit')}><IconButton size="small" onClick={() => setEditing(c)} aria-label={t('common.edit')}><EditIcon fontSize="small"/></IconButton></Tooltip>
                    {c.active && <Tooltip title={t('component_catalog.merge')}><IconButton size="small" onClick={() => { setMerging(c); setTarget(null); }} aria-label={t('component_catalog.merge')}><MergeIcon fontSize="small"/></IconButton></Tooltip>}
                    <Tooltip title={t(c.active ? 'component_catalog.deactivate' : 'component_catalog.reactivate')}>
                      <IconButton size="small" onClick={() => { void toggle(c); }} aria-label={t(c.active ? 'component_catalog.deactivate' : 'component_catalog.reactivate')}>
                        {c.active ? <BlockIcon fontSize="small"/> : <RestoreIcon fontSize="small"/>}
                      </IconButton>
                    </Tooltip>
                  </>)}
                </TableCell>
              )}
            </TableRow>
          )}
        />
      ) : (
        <>
          <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('component_catalog.usage_help', { spec: current?.name ?? '' })}</Typography>
          <DataTableShell
            loading={loading}
            rows={usage}
            emptyTitle={t('component_catalog.usage_empty')}
            columns={[
              { key: 'name', label: t(`component_catalog.levels.${level}`) },
              { key: 'assets', label: t('component_catalog.assets'), align: 'right' as const },
              { key: 'people', label: t('component_catalog.people'), align: 'right' as const },
            ]}
            renderRow={(u, i) => (
              <TableRow key={i} hover>
                <TableCell>{usageLabel(u)}</TableCell>
                <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{u.assets}</TableCell>
                <TableCell align="right" sx={{ fontVariantNumeric: 'tabular-nums' }}>{u.people}</TableCell>
              </TableRow>
            )}
          />
          {usage.length > 0 && (
            <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 1 }}>
              {t('component_catalog.usage_totals', { assets: totals.assets })}
            </Typography>
          )}
        </>
      )}

      {type !== null && editing !== undefined && (
        <ComponentDialog open specificationType={type} specificationName={current?.name ?? ''} catalog={rows} component={editing}
          onClose={() => setEditing(undefined)}
          onSaved={() => { setEditing(undefined); void load(); }}
          onExisting={() => { setEditing(undefined); void load(); }}/>
      )}

      <Dialog open={!!merging} onClose={() => setMerging(null)} maxWidth="sm" fullWidth>
        <DialogTitle>{t('component_catalog.merge_title', { name: merging?.name ?? '' })}</DialogTitle>
        <DialogContent>
          <DialogContentText sx={{ mb: 2 }}>{t('component_catalog.merge_help', { count: merging?.assets ?? 0 })}</DialogContentText>
          <Autocomplete options={rows.filter((r) => r.active && r.id !== merging?.id)} value={target} onChange={(_, v) => setTarget(v)}
            getOptionLabel={(c) => c.name} groupBy={(c) => c.manufacturer} autoHighlight
            renderInput={(params) => <TextField {...params} label={t('component_catalog.merge_into')}/>}/>
        </DialogContent>
        <DialogActions>
          <Button color="inherit" onClick={() => setMerging(null)}>{t('common.cancel')}</Button>
          <Button variant="contained" color="warning" disabled={!target} onClick={() => { void merge(); }}>{t('component_catalog.merge')}</Button>
        </DialogActions>
      </Dialog>
    </Box>
  );
};
