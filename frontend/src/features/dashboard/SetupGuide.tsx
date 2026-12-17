import { useCallback, useEffect, useState } from 'react';
import { Box, Button, List, ListItem, ListItemIcon, ListItemText, Typography } from '@mui/material';
import CheckCircleIcon from '@mui/icons-material/CheckCircle';
import RadioButtonUncheckedIcon from '@mui/icons-material/RadioButtonUnchecked';
import { Link as RouterLink } from 'react-router-dom';
import { useTranslation } from 'react-i18next';

import { SETUP_STEPS, setupService, type SetupProgress, type SetupStep } from '../../api/setupService';
import { SectionCard } from '../../components/ui';
import { announceNewSite } from '../../hooks/useSedes';
import { SiteQuickDialog } from '../locations/SiteQuickDialog';
import { AreaQuickDialog } from '../locations/AreaQuickDialog';

/** Where each step is done; sites and areas are a short form right here. */
const PATHS: Record<Exclude<SetupStep, 'sites' | 'areas'>, string> = {
  departments: '/departamentos?vista=departamentos', models: '/config/modelos', people: '/empleados', assets: '/activos?nuevo=1',
};

/** What IT still has to register in a new installation, in order. It goes away by itself when everything is there. */
export const SetupGuide = () => {
  const { t } = useTranslation();
  const [steps, setSteps] = useState<SetupProgress | null>(null);
  const [siteOpen, setSiteOpen] = useState(false);
  const [areaOpen, setAreaOpen] = useState(false);
  // Es una ayuda: si no carga, la pantalla de tareas sigue igual.
  const load = useCallback(() => { setupService.progress().then(setSteps).catch(() => setSteps(null)); }, []);
  useEffect(() => { load(); }, [load]);

  const next = steps && SETUP_STEPS.find((step) => !steps[step]);
  if (!steps || !next) return null;
  return (
    <Box sx={{ mb: 3 }}>
      <SectionCard title={t('setup.guide.title')}>
        <Typography variant="body2" color="text.secondary">{t('setup.guide.intro')}</Typography>
        <List disablePadding>
          {SETUP_STEPS.map((step) => (
            <ListItem key={step} disableGutters sx={{ flexWrap: 'wrap', gap: 1 }}>
              <ListItemIcon sx={{ minWidth: 36 }}>
                {steps[step] ? <CheckCircleIcon color="success" titleAccess={t('setup.guide.done')}/> : <RadioButtonUncheckedIcon color="disabled" titleAccess={t('setup.guide.pending')}/>}
              </ListItemIcon>
              <ListItemText sx={{ flex: '1 1 220px' }} primary={t(`setup.guide.steps.${step}.title`)} secondary={t(`setup.guide.steps.${step}.help`)}/>
              {!steps[step] && (step === 'sites' || step === 'areas'
                ? <Button variant={step === next ? 'contained' : 'outlined'} disabled={step === 'areas' && !steps.sites}
                  onClick={() => (step === 'sites' ? setSiteOpen : setAreaOpen)(true)}>{t(`setup.guide.steps.${step}.action`)}</Button>
                : <Button variant={step === next ? 'contained' : 'outlined'} component={RouterLink} to={PATHS[step]}>{t(`setup.guide.steps.${step}.action`)}</Button>)}
            </ListItem>
          ))}
        </List>
      </SectionCard>
      <SiteQuickDialog open={siteOpen} onClose={() => setSiteOpen(false)} onCreated={() => { announceNewSite(); load(); }}/>
      <AreaQuickDialog open={areaOpen} onClose={() => setAreaOpen(false)} onCreated={() => { setAreaOpen(false); load(); }}/>
    </Box>
  );
};
