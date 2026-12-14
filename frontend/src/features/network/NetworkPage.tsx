import { useCallback, useEffect, useState } from 'react';
import { Box, Button, Chip, IconButton, Link, MenuItem, Stack, TableCell, TableRow, TextField, Tooltip } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import EditIcon from '@mui/icons-material/Edit';
import { Link as RouterLink } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { DataTableShell, PageHeader, PageTabs } from '../../components/ui';
import { useConfirm } from '../../components/confirm-context';
import { getApiErrorMessage } from '../../api/errors';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { usePermissions } from '../../hooks/usePermissions';
import { useSedes } from '../../hooks/useSedes';
import { RangeDialog } from './RangeDialog';
import { networkService, type ListedInterface, type NetworkRange } from './networkService';

/** The addresses of the devices in service, found by IP, MAC, code or hostname. */
const AddressesTab = () => {
  const { t } = useTranslation();
  const { sedes } = useSedes();
  const tick = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.catalogos] });
  const [text, setText] = useState('');
  const search = useDebouncedValue(text.trim());
  const [site, setSite] = useState<number | ''>('');
  const [page, setPage] = useState(0);
  const [size, setSize] = useState(25);
  const [data, setData] = useState<{ total: number; items: ListedInterface[] }>({ total: 0, items: [] });
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  const load = useCallback(async () => {
    try {
      setData(await networkService.page({ q: search || undefined, site_id: site === '' ? undefined : site, skip: page * size, limit: size }));
      setFailed(false);
    } catch {
      setFailed(true);
    } finally {
      setLoading(false);
    }
  }, [search, site, page, size]);
  useEffect(() => { void load(); }, [load, tick]);

  return (
    <>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ mb: 2 }}>
        <TextField size="small" label={t('network.search')} value={text} onChange={(e) => { setText(e.target.value); setPage(0); }} sx={{ minWidth: 280 }}/>
        {sedes.length > 1 && (
          <TextField select size="small" label={t('scope.sede')} value={site} onChange={(e) => { setSite(e.target.value === '' ? '' : Number(e.target.value)); setPage(0); }} sx={{ minWidth: 200 }}>
            <MenuItem value="">{t('month_end.all_sites')}</MenuItem>
            {sedes.map((s) => <MenuItem key={s.SED_Sede} value={s.SED_Sede}>{s.SED_Nombre}</MenuItem>)}
          </TextField>
        )}
      </Stack>
      <DataTableShell loading={loading} rows={data.items} total={data.total} page={page} rowsPerPage={size} onPageChange={setPage} error={failed} onRetry={() => { void load(); }}
        onRowsPerPageChange={(n) => { setSize(n); setPage(0); }} emptyTitle={t('network.empty')} emptyDescription={t('network.empty_help')}
        columns={[
          { key: 'ip', label: t('network.ip') },
          { key: 'mac', label: t('network.mac') },
          { key: 'kind', label: t('network.kind') },
          { key: 'asset', label: t('network.asset') },
          { key: 'hostname', label: t('network.hostname') },
          { key: 'site', label: t('scope.sede') },
        ]}
        renderRow={(i) => (
          <TableRow key={i.id} hover>
            <TableCell sx={{ fontVariantNumeric: 'tabular-nums' }}>
              {i.ip ?? t('network.ip_modes.DHCP')}
              {i.out_of_range && <Chip size="small" color="warning" sx={{ ml: 1 }} label={t('network.out_of_range')}/>}
            </TableCell>
            <TableCell sx={{ fontFamily: 'monospace' }}>{i.mac ?? '—'}</TableCell>
            <TableCell>{t(`network.kinds.${i.kind}`)}</TableCell>
            <TableCell><span><Link component={RouterLink} to={`/activos/${encodeURIComponent(i.asset_code)}`}>{i.asset_code}</Link>{i.asset_type ? ` · ${i.asset_type}` : ''}</span></TableCell>
            <TableCell>{i.hostname ?? '—'}</TableCell>
            <TableCell>{i.site ?? '—'}</TableCell>
          </TableRow>
        )}/>
    </>
  );
};

/** The ranges each site uses: an address outside them is flagged, never refused. */
const RangesTab = () => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { canAdminInventory } = usePermissions();
  const confirm = useConfirm();
  const tick = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.catalogos] });
  const [rows, setRows] = useState<NetworkRange[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [editing, setEditing] = useState<NetworkRange | null | undefined>(undefined);

  const load = useCallback(async () => {
    try {
      setRows(await networkService.ranges());
      setFailed(false);
    } catch {
      setFailed(true);
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => { void load(); }, [load, tick]);

  const remove = async (range: NetworkRange) => {
    if (!(await confirm({ message: t('network.range_remove_confirm', { name: range.name, cidr: range.cidr }), destructive: true }))) return;
    try {
      await networkService.removeRange(range.id);
      await load();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    }
  };

  return (
    <>
      {canAdminInventory && (<Stack direction="row" justifyContent="flex-end" sx={{ mb: 2 }}>
          <Button variant="contained" startIcon={<AddIcon/>} onClick={() => setEditing(null)}>{t('network.range_new')}</Button>
        </Stack>)}
      <DataTableShell loading={loading} rows={rows} error={failed} onRetry={() => { void load(); }} emptyTitle={t('network.ranges_empty')} emptyDescription={t('network.ranges_empty_help')}
        columns={[
          { key: 'site', label: t('scope.sede') },
          { key: 'name', label: t('network.range_name') },
          { key: 'cidr', label: t('network.cidr') },
          { key: 'vlan', label: t('network.vlan') },
          { key: 'notes', label: t('network.notes') },
          ...(canAdminInventory ? [{ key: 'actions', label: '', align: 'right' as const }] : []),
        ]}
        renderRow={(r) => (
          <TableRow key={r.id} hover>
            <TableCell>{r.site}</TableCell>
            <TableCell>{r.name}</TableCell>
            <TableCell sx={{ fontFamily: 'monospace' }}>{r.cidr}</TableCell>
            <TableCell>{r.vlan ?? '—'}</TableCell>
            <TableCell>{r.notes ?? '—'}</TableCell>
            {canAdminInventory && (<TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>
                <Tooltip title={t('common.edit')}><IconButton size="small" aria-label={t('common.edit')} onClick={() => setEditing(r)}><EditIcon fontSize="small"/></IconButton></Tooltip>
                <Tooltip title={t('common.delete')}><IconButton size="small" aria-label={t('common.delete')} onClick={() => { void remove(r); }}><DeleteIcon fontSize="small"/></IconButton></Tooltip>
              </TableCell>)}
          </TableRow>
        )}/>
      {editing !== undefined && <RangeDialog range={editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); void load(); }}/>}
    </>
  );
};

export const NetworkPage = () => {
  const { t } = useTranslation();
  const [tab, setTab] = useState<'addresses' | 'ranges'>('addresses');
  return (
    <Box>
      <PageHeader title={t('menu.network')} subtitle={t('network.page_help')}/>
      <PageTabs value={tab} onChange={setTab} tabs={[{ value: 'addresses', label: t('network.tab_addresses') }, { value: 'ranges', label: t('network.tab_ranges') }]}/>
      {tab === 'addresses' ? <AddressesTab/> : <RangesTab/>}
    </Box>
  );
};
