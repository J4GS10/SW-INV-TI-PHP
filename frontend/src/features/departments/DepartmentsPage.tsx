import { useCallback, useEffect, useState } from 'react';
import { Box, Card, CardContent, Chip, CircularProgress, Stack, Typography, CardActionArea } from '@mui/material';
import { PageHeader, EmptyState, PageTabs } from '../../components/ui';
import { usePageTab } from '../../hooks/usePageTab';
import { StructurePanel } from './StructurePanel';
import ChevronRightIcon from '@mui/icons-material/ChevronRight';
import PersonIcon from '@mui/icons-material/Person';
import ComputerIcon from '@mui/icons-material/Computer';
import BusinessIcon from '@mui/icons-material/Business';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { DepartamentoResumen, departmentService } from './departmentService';
import { DepartmentDetailDialog } from './DepartmentDetailDialog';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { useLatestRequest } from '../../hooks/useLatestRequest';
const VIEWS = ['resumen', 'departamentos', 'cargos'] as const;
export const DepartmentsPage = () => {
    const [view, setView] = usePageTab(VIEWS);
    const { t } = useTranslation();
    const { enqueueSnackbar } = useSnackbar();
    const [data, setData] = useState<DepartamentoResumen[]>([]);
    const [loading, setLoading] = useState(true);
    const [detailId, setDetailId] = useState<number | null>(null);
    const latest = useLatestRequest();
    const load = useCallback(async () => {
        const isLatest = latest();
        setLoading(true);
        try {
            const data = await departmentService.list();
            // Una respuesta que llega tarde (recarga en vivo, filtro cambiado) no pisa la más reciente.
            if (!isLatest())
                return;
            setData(data);
        }
        catch {
            if (isLatest())
                enqueueSnackbar(t('common.error_loading'), { variant: 'error' });
        }
        finally {
            if (isLatest())
                setLoading(false);
        }
    }, [enqueueSnackbar, latest, t]);
    useEffect(() => { load(); }, [load]);
    // Personas y equipos asignados por departamento: cambian con la organización, las entregas y devoluciones
    // (trazabilidad) y las bajas aprobadas. El resumen admite 10 lecturas por minuto: con cualquier cambio se agotaba.
    useLiveRefresh(load, { resources: ['org', 'trazabilidad', 'aprobaciones'] });
    return (<Box>
      <PageHeader
        title={t('departments.title')}
        subtitle={t('departments.subtitle')}
        badge={data.length}
      />
      <PageTabs value={view} onChange={setView} tabs={[
        { value: 'resumen', label: t('departments.sections.summary') },
        { value: 'departamentos', label: t('departments.title') },
        { value: 'cargos', label: t('departments.manage.positions.title') },
      ]}/>
      {view === 'departamentos' && <StructurePanel key="departments" kind="departments"/>}
      {view === 'cargos' && <StructurePanel key="positions" kind="positions"/>}

      {view !== 'resumen' ? null : loading ? (<Box display="flex" justifyContent="center" py={6}><CircularProgress /></Box>) : data.length === 0 ? (<EmptyState title={t('common.no_records')} compact />) : (<Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 2 }}>
          {data.map((d) => (<Card key={d.DEP_Departamento} sx={{
                    flex: '1 1 320px',
                    maxWidth: 420,
                    '&:hover': { borderColor: 'primary.main' },
                }}>
              <CardActionArea onClick={() => setDetailId(d.DEP_Departamento)}>
                <CardContent>
                  <Stack direction="row" justifyContent="space-between" alignItems="flex-start" mb={2}>
                    <Box>
                      <Stack direction="row" spacing={1} alignItems="center">
                        <BusinessIcon color="primary"/>
                        <Typography variant="subtitle1" fontWeight={700}>
                          {d.DEP_Nombre}
                        </Typography>
                      </Stack>
                      {d.DEP_Codigo_Costos && (<Typography variant="caption" color="text.secondary">
                          {d.DEP_Codigo_Costos}
                        </Typography>)}
                    </Box>
                    <ChevronRightIcon fontSize="small" sx={{ color: 'text.secondary' }} aria-hidden/>
                  </Stack>

                  <Stack direction="row" spacing={1.5} mb={2}>
                    <Chip icon={<PersonIcon />} label={t('departments.persons', { count: d.personas_activas })} color="primary" size="small"/>
                    <Chip icon={<ComputerIcon />} label={t('departments.assets', { count: d.activos_asignados })} color="success" size="small"/>
                  </Stack>

                  {Object.keys(d.por_tipo).length > 0 && (<Box>
                      <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1 }}>
                        {t('departments.by_type')}
                      </Typography>
                      <Stack direction="row" spacing={0.5} flexWrap="wrap" useFlexGap>
                        {Object.entries(d.por_tipo).map(([tipo, count]) => (<Chip key={tipo} label={`${tipo}: ${count}`} size="small" variant="outlined" sx={{ fontSize: '0.7rem' }}/>))}
                      </Stack>
                    </Box>)}
                </CardContent>
              </CardActionArea>
            </Card>))}
        </Box>)}

      <DepartmentDetailDialog open={detailId !== null} departamentoId={detailId} onClose={() => setDetailId(null)}/>
    </Box>);
};
