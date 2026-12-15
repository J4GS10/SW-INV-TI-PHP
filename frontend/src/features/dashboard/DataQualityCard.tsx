import { useEffect, useState } from 'react';
import { Button, Card, CardContent, Chip, Stack, Typography } from '@mui/material';
import RuleIcon from '@mui/icons-material/Rule';
import { Link as RouterLink } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { LIVE } from '../../hooks/liveResources';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { dataQualityService } from '../data-quality/dataQualityService';

/** How many records are left to put in order, with the way to their screen. Nothing pending, nothing shown. */
export const DataQualityCard = () => {
  const { t } = useTranslation();
  const [pending, setPending] = useState(0);
  const tick = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.personas, ...LIVE.calidad] });
  useEffect(() => {
    dataQualityService.get().then((q) => setPending(q.pending)).catch(() => undefined);
  }, [tick]);

  if (pending === 0) return null;
  return (
    <Card sx={{ mb: 3 }}>
      <CardContent sx={{ '&:last-child': { pb: 2 } }}>
        <Stack direction="row" alignItems="center" spacing={1} useFlexGap flexWrap="wrap">
          <RuleIcon color="primary" fontSize="small"/>
          <Typography variant="h6" component="h2" sx={{ flex: '1 1 160px' }}>{t('quality.title')}</Typography>
          <Chip size="small" color="warning" label={t('quality.pending', { count: pending })}/>
          <Button size="small" component={RouterLink} to="/calidad-datos">{t('quality.open')}</Button>
        </Stack>
      </CardContent>
    </Card>
  );
};
