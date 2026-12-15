import { useCallback, useEffect, useState } from 'react';
import { Alert, Box, Button, Card, CardContent, CircularProgress, Divider, Stack, Typography } from '@mui/material';
import CheckCircleOutlineIcon from '@mui/icons-material/CheckCircleOutline';
import { useSnackbar } from 'notistack';
import { useTranslation } from 'react-i18next';
import { getApiErrorMessage } from '../../api/errors';
import { PageHeader } from '../../components/ui';
import { PageTabs } from '../../components/ui/PageTabs';
import { LIVE } from '../../hooks/liveResources';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { formatDateTimeValue } from '../../utils/dates';
import { PairMergeDialog } from './PairMergeDialog';
import { PairRow } from './PairRow';
import { QualityChecks } from './QualityChecks';
import { dataQualityService, type DataQuality, type DuplicatePair } from './dataQualityService';

type View = 'checks' | 'duplicates' | 'set_aside';

const RESOURCES = [...LIVE.equipos, ...LIVE.personas, ...LIVE.catalogos, ...LIVE.compras, ...LIVE.calidad];
const keyOf = (p: DuplicatePair) => [p.from.id, p.into.id].sort().join('|');

const Done = ({ text }: { text: string }) => (
  <Stack direction="row" spacing={1} alignItems="center" sx={{ color: 'success.main' }}>
    <CheckCircleOutlineIcon fontSize="small"/><Typography variant="body2">{text}</Typography>
  </Stack>
);

/**
 * What is left to put in order, for whoever can do it: what is missing or does not add up and, with global scope,
 * the records that look repeated. The server sends each role only its part, so an empty part has no tab.
 */
export const DataQualityPage = () => {
  const { t, i18n } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [data, setData] = useState<DataQuality | null>(null);
  const [failed, setFailed] = useState(false);
  const [chosen, setChosen] = useState<View | null>(null);
  const [swapped, setSwapped] = useState<string[]>([]);
  const [merging, setMerging] = useState<DuplicatePair | null>(null);
  const [busy, setBusy] = useState(false);
  const latest = useLatestRequest();

  const load = useCallback(async () => {
    const isLatest = latest();
    try {
      const fresh = await dataQualityService.get();
      if (!isLatest()) return;
      setData(fresh);
      setFailed(false);
    } catch {
      if (isLatest()) setFailed(true);
    }
  }, [latest]);
  useEffect(() => { void load(); }, [load]);
  useLiveRefresh(load, { resources: RESOURCES });

  const decide = async (pair: DuplicatePair, action: 'markDistinct' | 'restore', done: string) => {
    setBusy(true);
    try {
      await dataQualityService[action](pair);
      enqueueSnackbar(t(done, { from: pair.from.name, into: pair.into.name }), { variant: 'success' });
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setBusy(false);
      void load();
    }
  };

  const shownAs = (p: DuplicatePair): DuplicatePair => (p.from.active && p.into.active && swapped.includes(keyOf(p)) ? { ...p, from: p.into, into: p.from } : p);
  const swap = (p: DuplicatePair) => setSwapped((keys) => (keys.includes(keyOf(p)) ? keys.filter((k) => k !== keyOf(p)) : [...keys, keyOf(p)]));
  /** The same two buttons repeat in every row: a screen reader needs to know which pair each one is for. */
  const labelOf = (action: string, p: DuplicatePair) => t('quality.actions_for', { action, from: p.from.name, into: p.into.name });

  const checks = data?.checks.filter((c) => c.total > 0) ?? [];
  const duplicates = data?.duplicates.filter((d) => d.total > 0) ?? [];
  const total = (list: { total: number }[]) => list.reduce((sum, x) => sum + x.total, 0);
  const tabs = !data ? [] : [
    ...(data.checks.length > 0 ? [{ value: 'checks' as const, label: t('quality.tabs.checks'), count: total(checks), alert: checks.some((c) => c.severity === 'high') }] : []),
    ...(data.duplicates.length > 0 ? [
      { value: 'duplicates' as const, label: t('quality.tabs.duplicates'), count: total(duplicates), alert: duplicates.length > 0 },
      { value: 'set_aside' as const, label: t('quality.tabs.set_aside'), count: data.set_aside.length },
    ] : []),
  ];
  const view = tabs.find((x) => x.value === chosen)?.value ?? tabs[0]?.value;

  return (
    <Box>
      <PageHeader title={t('menu.data_quality')} subtitle={t('quality.subtitle')}/>
      {failed && <Alert severity="error" sx={{ mb: 2 }} action={<Button color="inherit" size="small" onClick={() => { void load(); }}>{t('common.retry')}</Button>}>{t('common.error_loading')}</Alert>}
      {!data && !failed && <Box sx={{ display: 'flex', justifyContent: 'center', py: 4 }}><CircularProgress size={28}/></Box>}
      {tabs.length > 1 && view && <PageTabs tabs={tabs} value={view} onChange={setChosen}/>}
      {data && !view && <Card variant="outlined"><CardContent><Done text={t('quality.all_good')}/></CardContent></Card>}
      {data && view && (
        <Card variant="outlined">
          <CardContent>
            {view !== 'checks' && <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t(`quality.help.${view}`)}</Typography>}
            {view === 'checks' && (checks.length === 0 ? <Done text={t('quality.all_good')}/> : <QualityChecks checks={checks}/>)}
            {view === 'duplicates' && duplicates.length === 0 && <Done text={t('quality.no_duplicates')}/>}
            {view === 'duplicates' && duplicates.map((d) => (
              <Box key={d.kind} component="section" aria-labelledby={`pairs-${d.kind}`} sx={{ '& + &': { mt: 3 } }}>
                <Typography id={`pairs-${d.kind}`} variant="subtitle2" component="h2">{t(`quality.kinds.${d.kind}`)} · {d.total}</Typography>
                <Stack component="ul" divider={<Divider flexItem component="li" aria-hidden/>} sx={{ listStyle: 'none', p: 0, m: 0 }}>
                  {d.pairs.map(shownAs).map((p) => (
                    <PairRow key={keyOf(p)} pair={p} onSwap={() => swap(p)} actions={<>
                      <Button size="small" variant="contained" disabled={busy} aria-label={labelOf(t('quality.merge'), p)} onClick={() => setMerging(p)}>{t('quality.merge')}</Button>
                      <Button size="small" variant="outlined" disabled={busy} aria-label={labelOf(t('quality.distinct'), p)}
                        onClick={() => { void decide(p, 'markDistinct', 'quality.distinct_done'); }}>{t('quality.distinct')}</Button>
                    </>}/>
                  ))}
                </Stack>
                {d.total > d.pairs.length && <Typography variant="caption" color="text.secondary">{t('quality.more', { count: d.total - d.pairs.length })}</Typography>}
              </Box>
            ))}
            {view === 'set_aside' && data.set_aside.length === 0 && <Typography variant="body2">{t('quality.no_set_aside')}</Typography>}
            {view === 'set_aside' && data.set_aside.length > 0 && (
              <Stack component="ul" divider={<Divider flexItem component="li" aria-hidden/>} sx={{ listStyle: 'none', p: 0, m: 0 }}>
                {data.set_aside.map((p) => (
                  <PairRow key={`${p.kind}-${keyOf(p)}`} pair={p}
                    caption={`${t(`quality.kinds.${p.kind}`)} · ${t('quality.set_aside_by', { user: p.by, date: formatDateTimeValue(p.at, i18n.language) })}`}
                    actions={<Button size="small" variant="outlined" disabled={busy} aria-label={labelOf(t('quality.restore'), p)}
                      onClick={() => { void decide(p, 'restore', 'quality.restored'); }}>{t('quality.restore')}</Button>}/>
                ))}
              </Stack>
            )}
          </CardContent>
        </Card>
      )}
      {merging && <PairMergeDialog pair={merging} onClose={(done) => { setMerging(null); if (done) void load(); }}/>}
    </Box>
  );
};
