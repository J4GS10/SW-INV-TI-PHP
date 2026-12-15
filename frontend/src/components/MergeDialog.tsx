import { useEffect, useState } from 'react';
import {
  Alert, Autocomplete, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, FormControlLabel, FormLabel,
  List, ListItem, ListItemText, Radio, RadioGroup, Stack, TextField, Typography,
} from '@mui/material';
import { useTranslation } from 'react-i18next';
import { MIN_SEARCH_LENGTH, useServerSearch } from '../hooks/useServerSearch';
import { useSnackbar } from 'notistack';
import { getApiErrorCode, getApiErrorMessage } from '../api/errors';
import { Dialog } from './ui/Dialog';

/** Catalogs have numeric ids; people have a UUID. */
type MergeId = number | string;

export interface MergeOption<I extends MergeId = number> {
  id: I;
  name: string;
}

export interface MergePair {
  name: string;
  from: string;
  into: string;
}

/** What the server says would happen: each catalog answers with the parts that apply to it. */
export interface MergePreview {
  /** «TABLE.Column» → records that move. */
  conteos: Record<string, number>;
  total: number;
  /** Models both brands have: each pair becomes one. */
  gemelos?: string[];
  /** Data the absorbed record adds (`into` null) or has different. */
  fields?: { key: string; from: string; into: string | null }[];
  /** Values both have: the target's stay. */
  discarded?: MergePair[];
  /** What has to be corrected before merging. */
  clashes?: (MergePair & { kind: string })[];
  /** People only: which of their accounts stays and which one is deactivated. */
  account?: { kept: string; deactivated: string | null } | null;
}

const noSearch = () => Promise.resolve([]);
const sameOption = (a: MergeOption<MergeId>, b: MergeOption<MergeId>) => a.id === b.id;

/** The version of each record that the preview showed, so nobody confirms over a later change. */
export interface VersionedMergePreview<I extends MergeId = number> extends MergePreview {
  from: MergeOption<I> & { version: number };
  into: MergeOption<I> & { version: number };
}

export interface MergeApi<P extends MergePreview = MergePreview, I extends MergeId = number> {
  preview: (from: I, into: I) => Promise<P>;
  merge: (from: I, into: I, preview: P, take: string[]) => Promise<unknown>;
}

interface Props<P extends MergePreview, I extends MergeId> {
  /** The duplicate that disappears; null keeps the dialog closed. */
  from: MergeOption<I> | null;
  /** The target, when it is already known (data quality): its preview shows at once. Keep the same object between renders. */
  into?: MergeOption<I>;
  /** Where it may go, when the list is short (a catalog). */
  options?: MergeOption<I>[];
  /**
   * Where it may go, searched on the server as the person types (long lists such as people). Keep the same
   * function between renders. Takes the place of `options`.
   */
  search?: (q: string, signal: AbortSignal) => Promise<MergeOption<I>[]>;
  /** Keep the same object between renders: the preview is asked again when it changes. */
  api: MergeApi<P, I>;
  help?: string;
  onClose: (done: boolean) => void;
}

/**
 * Merges a duplicate («Kingstom» into «Kingston»), the same way for every catalog: choose the target, see what
 * moves, what differs and what would stop it, and confirm. It cannot be undone.
 */
export const MergeDialog = <P extends MergePreview, I extends MergeId = number>({ from, into, options = into ? [into] : [], search, api, help, onClose }: Props<P, I>) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [target, setTarget] = useState<MergeOption<I> | null>(null);
  const [preview, setPreview] = useState<P | null>(null);
  const [take, setTake] = useState<string[]>([]);
  const [loading, setLoading] = useState(false);
  const [sending, setSending] = useState(false);
  const [reload, setReload] = useState(0);
  const fromId = from?.id;
  const targetId = target?.id;
  const [text, setText] = useState('');
  const found = useServerSearch(text, search ?? noSearch, { selected: target, sameAs: sameOption, enabled: !!search && !!from });
  const candidates = (search ? found.options : options).filter((o) => o.id !== fromId);

  useEffect(() => { setTarget(into ?? null); setText(''); }, [fromId, into]);

  useEffect(() => {
    setPreview(null);
    setTake([]);
    if (fromId === undefined || targetId === undefined) return;
    // Changing the target quickly must not leave the preview of the previous one.
    let current = true;
    setLoading(true);
    api.preview(fromId, targetId)
      .then((p) => { if (current) setPreview(p); })
      .catch((err) => { if (current) enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' }); })
      .finally(() => { if (current) setLoading(false); });
    return () => { current = false; setLoading(false); };
  }, [api, fromId, targetId, reload, enqueueSnackbar, t]);

  const merge = async () => {
    if (!from || !target || !preview) return;
    setSending(true);
    try {
      await api.merge(from.id, target.id, preview, take);
      enqueueSnackbar(t('catalog_center.merge_done', { from: from.name, to: target.name }), { variant: 'success' });
      onClose(true);
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
      // Somebody saved one of the two in between: show how they are now.
      if (getApiErrorCode(err) === 'RECORD_CHANGED_BY_ANOTHER_USER') setReload((n) => n + 1);
    } finally {
      setSending(false);
    }
  };

  const clashes = preview?.clashes ?? [];
  const different = (preview?.fields ?? []).filter((f) => f.into !== null);
  const added = (preview?.fields ?? []).filter((f) => f.into === null);
  const list = (items: { key: string; primary: string; secondary?: string }[]) => (
    <List dense disablePadding>
      {items.map((i) => (
        <ListItem key={i.key} disableGutters><ListItemText primary={i.primary} secondary={i.secondary}/></ListItem>
      ))}
    </List>
  );

  return (
    <Dialog open={!!from} onClose={() => onClose(false)} maxWidth="sm" fullWidth>
      <DialogTitle>{t('catalog_center.merge_title', { name: from?.name ?? '' })}</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ mt: 1 }}>
          <Typography variant="body2" color="text.secondary">{t('catalog_center.merge_help')}</Typography>
          {help && <Typography variant="body2" color="text.secondary">{help}</Typography>}
          <Autocomplete
            options={candidates}
            value={target}
            onChange={(_e, v) => setTarget(v)}
            {...(search ? {
              // The server already filtered by what was typed.
              filterOptions: (o: MergeOption<I>[]) => o,
              loading: found.loading,
              onInputChange: (_e: unknown, v: string, reason: string) => { if (reason === 'input' || reason === 'clear') setText(v); },
            } : {})}
            getOptionLabel={(o) => o.name}
            getOptionKey={(o) => o.id}
            isOptionEqualToValue={(a, b) => a.id === b.id}
            noOptionsText={search && text.trim().length < MIN_SEARCH_LENGTH ? t('common.type_to_search') : t('catalog_center.merge_no_target')}
            renderInput={(params) => <TextField {...params} label={t('catalog_center.merge_target')} autoFocus/>}
          />
          {loading && <CircularProgress size={20}/>}

          {preview && clashes.length > 0 && (
            <Alert severity="error">
              {t('merge.clashes')}
              {list(clashes.map((c, i) => ({ key: `${c.kind}-${i}`, primary: t(`merge.clash.${c.kind}`, { name: c.name, from: c.from, into: c.into }) })))}
            </Alert>
          )}

          {preview && clashes.length === 0 && (<>
            {preview.total === 0 ? (
              <Typography variant="body2">{t('catalog_center.merge_nothing')}</Typography>
            ) : (
              <div>
                <Typography variant="body2" fontWeight={600}>{t('catalog_center.merge_preview', { count: preview.total })}</Typography>
                {list(Object.entries(preview.conteos).map(([where, n]) => ({
                  key: where, primary: t(`catalog_center.refs.${where.replace('.', '__')}`, { defaultValue: where }), secondary: String(n),
                })))}
              </div>
            )}
            {(preview.gemelos ?? []).length > 0 && (
              <Typography variant="body2">{t('merge.twins', { names: (preview.gemelos ?? []).join(', ') })}</Typography>
            )}
            {different.length > 0 && (
              <div>
                <Typography variant="body2" fontWeight={600}>{t('merge.different')}</Typography>
                {different.map((f) => (
                  <div key={f.key}>
                    <FormLabel id={`merge-${f.key}`} sx={{ typography: 'caption' }}>{t(`merge.fields.${f.key}`)}</FormLabel>
                    <RadioGroup aria-labelledby={`merge-${f.key}`} value={take.includes(f.key) ? 'from' : 'into'}
                      onChange={(_e, v) => setTake((keys) => (v === 'from' ? [...keys, f.key] : keys.filter((k) => k !== f.key)))}>
                      <FormControlLabel value="into" control={<Radio size="small"/>} label={t('merge.keep', { value: f.into })}/>
                      <FormControlLabel value="from" control={<Radio size="small"/>} label={t('merge.take', { value: f.from })}/>
                    </RadioGroup>
                  </div>
                ))}
              </div>
            )}
            {added.length > 0 && (
              <div>
                <Typography variant="body2" fontWeight={600}>{t('merge.added')}</Typography>
                {list(added.map((f) => ({ key: f.key, primary: t(`merge.fields.${f.key}`), secondary: f.from })))}
              </div>
            )}
            {(preview.discarded ?? []).length > 0 && (
              <div>
                <Typography variant="body2" fontWeight={600}>{t('merge.discarded')}</Typography>
                {list((preview.discarded ?? []).map((d) => ({ key: d.name, primary: d.name, secondary: t('merge.discarded_value', { from: d.from, into: d.into }) })))}
              </div>
            )}
            {preview.account && (
              <Typography variant="body2">
                {preview.account.deactivated
                  ? t('merge.account_deactivated', { kept: preview.account.kept, deactivated: preview.account.deactivated })
                  : t('merge.account_kept', { kept: preview.account.kept })}
              </Typography>
            )}
            <Alert severity="warning">{t('merge.irreversible')}</Alert>
          </>)}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" onClick={() => onClose(false)}>{t('common.cancel')}</Button>
        <Button variant="contained" color="warning" onClick={() => void merge()} disabled={!preview || clashes.length > 0 || sending || loading}>
          {t('catalog_center.merge_confirm')}
        </Button>
      </DialogActions>
    </Dialog>
  );
};
