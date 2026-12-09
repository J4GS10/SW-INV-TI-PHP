import type { ChipProps } from '@mui/material';

/** Lower case, no accents, no outer spaces: to compare catalog names ("En reparación" → "en reparacion"). */
export const normalizeName = (value: string) => value
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .trim();

/** Chip colour of an asset's operating state. */
export const statusChipColor = (name?: string): ChipProps['color'] => {
    const normalized = normalizeName(name ?? '');
    if (normalized === 'asignado')
        return 'info';
    if (normalized === 'en bodega')
        return 'success';
    if (normalized === 'en reparacion')
        return 'secondary';
    if (normalized === 'baja')
        return 'error';
    return 'default';
};
