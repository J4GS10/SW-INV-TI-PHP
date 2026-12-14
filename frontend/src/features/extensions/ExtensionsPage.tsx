import { useCallback, useEffect, useMemo, useState } from 'react';
import { Box, Button, Chip, FormControlLabel, IconButton, Link, MenuItem, Stack, Switch, TableCell, TableRow, TextField, Tooltip } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import BlockIcon from '@mui/icons-material/Block';
import EditIcon from '@mui/icons-material/Edit';
import HistoryIcon from '@mui/icons-material/History';
import RestoreIcon from '@mui/icons-material/Restore';
import { Link as RouterLink } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { DataTableShell, PageHeader } from '../../components/ui';
import { useConfirm } from '../../components/confirm-context';
import { getApiErrorMessage } from '../../api/errors';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { usePermissions } from '../../hooks/usePermissions';
import { useSedes } from '../../hooks/useSedes';
import { ExtensionDialog } from './ExtensionDialog';
import { ExtensionHistoryDialog } from './ExtensionHistoryDialog';
import { extensionService, type Extension } from './extensionService';

/** The internal phone directory: everybody looks up an extension; IT keeps it. */
export const ExtensionsPage = () => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { canOperate, canSeeInventory } = usePermissions();
  const { sedes } = useSedes();
  const confirm = useConfirm();
  const tick = useLiveTick({ resources: [...LIVE.catalogos] });
  const [rows, setRows] = useState<Extension[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [search, setSearch] = useState('');
  const [site, setSite] = useState<number | ''>('');
  const [inactive, setInactive] = useState(false);
  const [editing, setEditing] = useState<Extension | null | undefined>(undefined);
  const [history, setHistory] = useState<Extension | null>(null);

  const load = useCallback(async () => {
    try {
      setRows(await extensionService.list({ site_id: site === '' ? undefined : site, inactive }));
      setFailed(false);
    } catch {
      setFailed(true);
    } finally {
      setLoading(false);
    }
  }, [site, inactive]);
  useEffect(() => { void load(); }, [load, tick]);

  const shown = useMemo(() => {
    const q = search.trim().toLowerCase();
    return q ? rows.filter((r) => [r.number, r.position, r.area, r.site, r.asset_code, r.notes].some((v) => v?.toLowerCase().includes(q))) : rows;
  }, [rows, search]);

  const toggle = async (x: Extension) => {
    if (x.active && !(await confirm({ message: t('extensions.deactivate_confirm', { number: x.number }), destructive: true }))) return;
    try {
      await extensionService.setActive(x.id, !x.active, x.row_version);
      await load();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    }
  };
  const toggleLabel = (x: Extension) => t(x.active ? 'component_catalog.deactivate' : 'component_catalog.reactivate');

  return (
    <Box>
      <PageHeader title={t('menu.extensions')} subtitle={t('extensions.page_help')}
        actions={canOperate ? <Button variant="contained" startIcon={<AddIcon/>} onClick={() => setEditing(null)}>{t('extensions.new_title')}</Button> : undefined}/>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }} sx={{ mb: 2 }}>
        <TextField size="small" label={t('extensions.search')} value={search} onChange={(e) => setSearch(e.target.value)} sx={{ minWidth: 260 }}/>
        {sedes.length > 1 && (
          <TextField select size="small" label={t('scope.sede')} value={site} onChange={(e) => setSite(e.target.value === '' ? '' : Number(e.target.value))} sx={{ minWidth: 200 }}>
            <MenuItem value="">{t('month_end.all_sites')}</MenuItem>
            {sedes.map((s) => <MenuItem key={s.SED_Sede} value={s.SED_Sede}>{s.SED_Nombre}</MenuItem>)}
          </TextField>
        )}
        {canOperate && <FormControlLabel control={<Switch checked={inactive} onChange={(_, v) => setInactive(v)}/>} label={t('component_catalog.show_inactive')}/>}
      </Stack>
      <DataTableShell loading={loading} rows={shown} error={failed} onRetry={() => { void load(); }} emptyTitle={t('extensions.empty')}
        columns={[
          { key: 'number', label: t('extensions.number') },
          { key: 'position', label: t('extensions.position') },
          { key: 'area', label: t('extensions.area') },
          { key: 'site', label: t('scope.sede') },
          ...(canSeeInventory ? [{ key: 'phone', label: t('extensions.phone') }] : []),
          { key: 'actions', label: '', align: 'right' as const },
        ]}
        renderRow={(x) => (
          <TableRow key={x.id} hover sx={x.active ? undefined : { opacity: 0.6 }}>
            <TableCell sx={{ fontWeight: 600, fontVariantNumeric: 'tabular-nums' }}>
              {x.number}{!x.active && <Chip size="small" sx={{ ml: 1 }} label={t('component_catalog.inactive_chip')}/>}
            </TableCell>
            <TableCell>{x.position ?? '—'}</TableCell>
            <TableCell>{x.area ?? '—'}</TableCell>
            <TableCell>{x.site}</TableCell>
            {canSeeInventory && <TableCell>{x.asset_code ? <Link component={RouterLink} to={`/activos/${encodeURIComponent(x.asset_code)}`}>{x.asset_code}</Link> : '—'}</TableCell>}
            <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
              <Tooltip title={t('extensions.history')}><IconButton size="small" aria-label={t('extensions.history')} onClick={() => setHistory(x)}><HistoryIcon fontSize="small"/></IconButton></Tooltip>
              {canOperate && x.active && <Tooltip title={t('common.edit')}><IconButton size="small" aria-label={t('common.edit')} onClick={() => setEditing(x)}><EditIcon fontSize="small"/></IconButton></Tooltip>}
              {canOperate && (<Tooltip title={toggleLabel(x)}>
                  <IconButton size="small" aria-label={toggleLabel(x)} onClick={() => { void toggle(x); }}>{x.active ? <BlockIcon fontSize="small"/> : <RestoreIcon fontSize="small"/>}</IconButton>
                </Tooltip>)}
            </TableCell>
          </TableRow>
        )}/>
      {editing !== undefined && <ExtensionDialog extension={editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); void load(); }}/>}
      {history && <ExtensionHistoryDialog extension={history} onClose={() => setHistory(null)}/>}
    </Box>
  );
};
