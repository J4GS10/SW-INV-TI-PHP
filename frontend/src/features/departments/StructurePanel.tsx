import { useCallback, useEffect, useState } from 'react';
import { Box, Button, Checkbox, Chip, DialogActions, DialogContent, DialogTitle, FormControlLabel, IconButton, Stack, TableCell, TableRow, TextField, Tooltip } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import EditIcon from '@mui/icons-material/Edit';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { getApiErrorMessage } from '../../api/errors';
import { withRowVersion } from '../../api/rowVersion';
import { useConfirm } from '../../components/confirm-context';
import { DataTableShell } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { usePermissions } from '../../hooks/usePermissions';
import { structureService, type StructureItem, type StructureKind } from './structureService';

interface Draft { item: StructureItem | null; name: string; costCenter: string; flag: boolean }

/** Departments or positions of the company: IT adds, corrects and removes them; the auditor only reads them. */
export const StructurePanel = ({ kind }: { kind: StructureKind }) => {
  const { t } = useTranslation();
  const confirm = useConfirm();
  const { enqueueSnackbar } = useSnackbar();
  const { canAdminInventory } = usePermissions();
  const [items, setItems] = useState<StructureItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [saving, setSaving] = useState(false);
  const department = kind === 'departments';

  const latest = useLatestRequest();
  const load = useCallback(async () => {
    const isLatest = latest();
    try {
      const list = await structureService.list(kind);
      if (isLatest()) { setItems(list); setFailed(false); }
    } catch {
      if (isLatest()) setFailed(true);
    } finally {
      if (isLatest()) setLoading(false);
    }
  }, [kind, latest]);
  useEffect(() => { void load(); }, [load]);
  useLiveRefresh(load, { resources: ['org'] });

  const open = (item: StructureItem | null) => setDraft({ item, name: item?.name ?? '', costCenter: item?.costCenter ?? '', flag: item ? item.flag : department });
  const save = async () => {
    if (!draft) return;
    setSaving(true);
    try {
      const values = { name: draft.name.trim(), costCenter: draft.costCenter.trim() || null, flag: draft.flag };
      if (draft.item) await structureService.update(kind, draft.item.id, withRowVersion(structureService.payload(kind, values, true), draft.item));
      else await structureService.create(kind, structureService.payload(kind, values, false));
      enqueueSnackbar(t(draft.item ? 'common.success_update' : 'common.success_create'), { variant: 'success' });
      setDraft(null);
      await load();
    } catch (error: unknown) {
      enqueueSnackbar(getApiErrorMessage(error, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };
  const remove = async (item: StructureItem) => {
    if (!(await confirm({ message: t('common.confirm_delete'), destructive: true, confirmText: t('common.delete') }))) return;
    try {
      await structureService.remove(kind, item.id);
      await load();
    } catch (error: unknown) {
      enqueueSnackbar(getApiErrorMessage(error, t('common.error_delete')), { variant: 'error' });
    }
  };

  return (<Box>
    {canAdminInventory && (
      <Box display="flex" justifyContent="flex-end" mb={2}>
        <Button variant="contained" startIcon={<AddIcon/>} onClick={() => open(null)}>{t(`departments.manage.${kind}.new`)}</Button>
      </Box>
    )}
    <DataTableShell
      error={failed}
      onRetry={() => { void load(); }}
      loading={loading}
      rows={items}
      emptyTitle={t('common.no_records')}
      columns={[
        { key: 'name', label: t('common.name'), phone: 'title', sortValue: (row: StructureItem) => row.name },
        ...(department ? [{ key: 'cost', label: t('departments.manage.cost_center') }] : []),
        { key: 'flag', label: t(`departments.manage.${kind}.flag_column`) },
        ...(canAdminInventory ? [{ key: 'actions', label: t('common.actions'), align: 'right' as const }] : []),
      ]}
      renderRow={(row) => (
        <TableRow key={row.id} hover>
          <TableCell sx={{ fontWeight: 600 }}>{row.name}</TableCell>
          {department && <TableCell>{row.costCenter ?? '—'}</TableCell>}
          <TableCell>{department
            ? <Chip size="small" variant="outlined" color={row.flag ? 'success' : 'default'} label={t(row.flag ? 'common.active' : 'common.inactive')}/>
            : row.flag ? <Chip size="small" variant="outlined" label={t('departments.manage.positions.flag')}/> : '—'}</TableCell>
          {canAdminInventory && (
            <TableCell align="right">
              <Tooltip title={t('common.edit')}><IconButton size="small" color="primary" aria-label={`${t('common.edit')}: ${row.name}`} onClick={() => open(row)}><EditIcon fontSize="small"/></IconButton></Tooltip>
              <Tooltip title={t('common.delete')}><IconButton size="small" color="error" aria-label={`${t('common.delete')}: ${row.name}`} onClick={() => { void remove(row); }}><DeleteIcon fontSize="small"/></IconButton></Tooltip>
            </TableCell>
          )}
        </TableRow>
      )}
    />
    <Dialog open={draft !== null} onClose={() => setDraft(null)} maxWidth="xs" fullWidth>
      <DialogTitle>{t(`departments.manage.${kind}.${draft?.item ? 'edit' : 'new'}`)}</DialogTitle>
      {draft && (
        <form onSubmit={(e) => { e.preventDefault(); if (draft.name.trim().length >= 3 && !saving) void save(); }}>
          <DialogContent>
            <Stack spacing={2} sx={{ mt: 1 }}>
              <TextField autoFocus required fullWidth label={t('common.name')} value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} slotProps={{ htmlInput: { maxLength: 100 } }}/>
              {department && <TextField fullWidth label={t('departments.manage.cost_center_optional')} value={draft.costCenter} onChange={(e) => setDraft({ ...draft, costCenter: e.target.value })} slotProps={{ htmlInput: { maxLength: 50 } }}/>}
              {(!department || draft.item) && <FormControlLabel control={<Checkbox checked={draft.flag} onChange={(e) => setDraft({ ...draft, flag: e.target.checked })}/>} label={t(`departments.manage.${kind}.flag`)}/>}
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button color="inherit" onClick={() => setDraft(null)}>{t('common.cancel')}</Button>
            <Button type="submit" variant="contained" disabled={draft.name.trim().length < 3 || saving}>{t('common.save')}</Button>
          </DialogActions>
        </form>
      )}
    </Dialog>
  </Box>);
};
