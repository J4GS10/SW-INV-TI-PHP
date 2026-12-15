import { Box, Chip, IconButton, Stack, Tooltip, Typography } from '@mui/material';
import ArrowForwardIcon from '@mui/icons-material/ArrowForward';
import SwapHorizIcon from '@mui/icons-material/SwapHoriz';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import type { DuplicatePair, PairSide } from './dataQualityService';

const Side = ({ side, stays = false }: { side: PairSide; stays?: boolean }) => {
  const { t } = useTranslation();
  return (
    <Box sx={{ flex: '1 1 160px', minWidth: 0 }}>
      <Typography component="div" variant="body2" fontWeight={600} sx={{ overflowWrap: 'anywhere' }}>
        {side.name}
        {stays && <Chip size="small" color="success" variant="outlined" label={t('quality.stays')} sx={{ ml: 1, height: 20 }}/>}
        {!side.active && <Chip size="small" label={t('quality.inactive')} sx={{ ml: 1, height: 20 }}/>}
      </Typography>
      {side.detail && <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{side.detail}</Typography>}
    </Box>
  );
};

/** Two similar records: which one would disappear, which one stays, and what to do with them. */
export const PairRow = ({ pair, caption, onSwap, actions }: {
  pair: DuplicatePair;
  caption?: string;
  /** Exchanges which one stays; without it the pair is only shown. */
  onSwap?: () => void;
  actions: ReactNode;
}) => {
  const { t } = useTranslation();
  const swap = t('quality.swap', { name: pair.from.name });
  return (
    <Stack component="li" direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }} sx={{ py: 1.5 }}>
      <Box sx={{ flex: 1, minWidth: 0 }}>
        <Stack direction="row" spacing={1} alignItems="center">
          <Side side={pair.from}/>
          {onSwap && pair.from.active && pair.into.active
            ? <Tooltip title={swap}><IconButton size="small" aria-label={swap} onClick={onSwap}><SwapHorizIcon fontSize="small"/></IconButton></Tooltip>
            : onSwap && <ArrowForwardIcon fontSize="small" color="disabled"/>}
          <Side side={pair.into} stays={!!onSwap}/>
        </Stack>
        {caption && <Typography variant="caption" color="text.secondary">{caption}</Typography>}
      </Box>
      <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap">{actions}</Stack>
    </Stack>
  );
};
