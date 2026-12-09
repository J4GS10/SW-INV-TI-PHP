import { useMemo, useState } from 'react';
import { Autocomplete, Box, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { InlineCreateButton } from '../../components/ui/InlineCreateButton';
import { usePermissions } from '../../hooks/usePermissions';
import { ComponentDialog } from './ComponentDialog';
import type { CatalogComponent } from './componentService';
import { useComponents } from './useComponents';

interface Props {
  specificationType: number;
  label: string;
  /** The component's name, as the asset keeps it ('' when none). */
  value: string;
  onChange: (name: string) => void;
  required?: boolean;
  disabled?: boolean;
  size?: 'small' | 'medium';
  error?: boolean;
  helperText?: string;
  fullWidth?: boolean;
}

/** Text compared without case, accents, spaces or hyphens, as the server does: «i7 1185» finds «i7-1185G7». */
/** Stands for a value no longer offered, so the field still shows it. */
const UNKNOWN: CatalogComponent = { id: -1, specification_type: 0, specification_name: '', manufacturer: '', family: '', generation: null, model: null,
  name: '', active: false, merged_into: null, assets: 0, models: 0, row_version: 0 };

const loose = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toUpperCase().replace(/[^A-Z0-9]/g, '');

/**
 * Picks a component of the master catalog (a processor, an operating system…) with search, instead of typing
 * it: every asset with the same chip has the same value. Whoever completes specifications adds a missing one
 * right here; if it already existed under another spelling, that one is picked.
 */
export const ComponentField = ({ specificationType, label, value, onChange, required, disabled, size = 'small', error, helperText, fullWidth = true }: Props) => {
  const { t } = useTranslation();
  const { canOperate } = usePermissions();
  const { components, loading, reload } = useComponents(specificationType);
  const [input, setInput] = useState('');
  const [creating, setCreating] = useState(false);

  const selected = useMemo(() => {
    if (!value) return null;
    return components.find((c) => c.name === value) ?? components.find((c) => loose(c.name) === loose(value))
      // A value no longer offered (an inactive component) is still shown as it is.
      ?? { ...UNKNOWN, name: value };
  }, [components, value]);

  const pick = async (id: number) => {
    const list = await reload();
    const found = list.find((c) => c.id === id);
    if (found) onChange(found.name);
    setCreating(false);
  };

  return (
    <Box sx={{ width: fullWidth ? '100%' : undefined, minWidth: 220 }}>
      <Autocomplete
        size={size}
        options={components}
        value={selected}
        loading={loading}
        disabled={disabled}
        autoHighlight
        inputValue={input}
        onInputChange={(_, v) => setInput(v)}
        onChange={(_, c) => onChange(c?.name ?? '')}
        getOptionLabel={(c) => c.name}
        isOptionEqualToValue={(a, b) => a.name === b.name}
        groupBy={(c) => c.manufacturer}
        filterOptions={(options, state) => {
          const tokens = state.inputValue.split(/\s+/).map(loose).filter(Boolean);
          if (tokens.length === 0) return options;
          return options.filter((c) => {
            const text = loose(`${c.name} ${c.manufacturer} ${c.family} ${c.generation ?? ''} ${c.model ?? ''}`);
            return tokens.every((token) => text.includes(token));
          });
        }}
        renderOption={(props, c) => (
          <Box component="li" {...props} key={c.id}>
            <Box>
              <Typography variant="body2">{c.name}</Typography>
              {c.model && <Typography variant="caption" color="text.secondary">{c.family}{c.generation ? ` · ${c.generation}` : ''}</Typography>}
            </Box>
          </Box>
        )}
        noOptionsText={canOperate && input.trim()
          ? <InlineCreateButton label={t('component_catalog.add_named', { name: input.trim() })} onClick={() => setCreating(true)}/>
          : t('component_catalog.none_found')}
        renderInput={(params) => <TextField {...params} label={label} required={required} error={error} helperText={helperText}/>}
      />
      {canOperate && !disabled && !value && (
        <InlineCreateButton label={t('component_catalog.add_missing')} onClick={() => setCreating(true)}/>
      )}
      <ComponentDialog open={creating} specificationType={specificationType} specificationName={label} catalog={components} draft={input}
        onClose={() => setCreating(false)}
        onSaved={(c) => { void reload(); onChange(c.name); setCreating(false); }}
        onExisting={(id) => { void pick(id); }}/>
    </Box>
  );
};
