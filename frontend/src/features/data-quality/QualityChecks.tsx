import { useState } from 'react';
import { Box, ButtonBase, Chip, Collapse, Divider, Stack, Typography } from '@mui/material';
import ExpandMoreIcon from '@mui/icons-material/ExpandMore';
import { Link as RouterLink } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import type { QualityCheck, QualityItem } from './dataQualityService';

const COLOR = { high: 'error', medium: 'warning', low: 'info' } as const;

const linkOf = (i: QualityItem): string => {
  switch (i.type) {
    case 'asset': return `/activos/${encodeURIComponent(i.title)}`;
    case 'person': return `/empleados/${i.id}`;
    case 'extension': return '/extensiones';
    case 'model': return '/config/modelos';
  }
};

/** What is missing or does not add up: each point opens its records, and each record its screen. */
export const QualityChecks = ({ checks }: { checks: QualityCheck[] }) => {
  const { t } = useTranslation();
  const [open, setOpen] = useState<string | null>(null);
  return (
    <Stack divider={<Divider flexItem/>}>
      {checks.map((c) => {
        const expanded = open === c.key;
        return (
          <Box key={c.key}>
            <ButtonBase onClick={() => setOpen(expanded ? null : c.key)} aria-expanded={expanded} aria-controls={`quality-${c.key}`}
              sx={{ width: '100%', justifyContent: 'flex-start', gap: 1.5, py: 1.25, px: 0.5, borderRadius: 1, textAlign: 'left' }}>
              <Chip size="small" color={COLOR[c.severity]} label={c.total} sx={{ minWidth: 40, fontWeight: 700 }}/>
              <Box sx={{ flex: 1, minWidth: 0 }}>
                <Typography variant="body2" fontWeight={600}>{t(`quality.checks.${c.key}.title`)}</Typography>
                <Typography variant="caption" color="text.secondary">{t(`quality.checks.${c.key}.help`)}</Typography>
              </Box>
              <ExpandMoreIcon fontSize="small" sx={{ color: 'text.secondary', transition: 'transform 150ms', transform: expanded ? 'rotate(180deg)' : 'none' }}/>
            </ButtonBase>
            <Collapse in={expanded} unmountOnExit id={`quality-${c.key}`}>
              <Stack direction="row" useFlexGap flexWrap="wrap" gap={0.75} sx={{ pb: 1.5, pl: { xs: 0.5, sm: 6.5 } }}>
                {c.items.map((i, n) => (
                  <Chip key={`${i.id}-${n}`} size="small" variant="outlined" clickable component={RouterLink} to={linkOf(i)} sx={{ maxWidth: '100%' }}
                    label={i.detail && i.detail !== i.title ? `${i.title} · ${i.detail}` : i.title}/>
                ))}
                {c.total > c.items.length && (
                  <Typography variant="caption" color="text.secondary" sx={{ alignSelf: 'center' }}>{t('quality.more', { count: c.total - c.items.length })}</Typography>
                )}
              </Stack>
            </Collapse>
          </Box>
        );
      })}
    </Stack>
  );
};
