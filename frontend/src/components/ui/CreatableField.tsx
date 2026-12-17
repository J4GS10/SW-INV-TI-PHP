import { useState } from 'react';
import { Autocomplete, CircularProgress, TextField, createFilterOptions } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { getApiErrorMessage } from '../../api/errors';

export interface CreatableOption { id: number; label: string }
type Option = CreatableOption | { typed: string };

interface Props {
  label: string;
  options: CreatableOption[];
  value: number | '';
  onChange: (value: number | '') => void;
  /** Creates it with just its name; undefined when this account may not. */
  onCreate?: (name: string) => Promise<CreatableOption>;
  minLength?: number;
  required?: boolean;
  error?: boolean;
  helperText?: string;
}

const filter = createFilterOptions<Option>({ ignoreAccents: true, ignoreCase: true, trim: true });
const text = (option: Option) => ('typed' in option ? option.typed : option.label);

/**
 * Selector that adds what is missing from the list without leaving the form: type the name and choose «Add…».
 * In a new installation the list is empty, so the field says it. Who may not add is told to ask for it.
 */
export const CreatableField = ({ label, options, value, onChange, onCreate, minLength = 2, required, error, helperText }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [creating, setCreating] = useState(false);

  const create = async (name: string) => {
    if (!onCreate) return;
    setCreating(true);
    try {
      onChange((await onCreate(name)).id);
      enqueueSnackbar(t('catalog_center.created', { name }), { variant: 'success' });
    } catch (err: unknown) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setCreating(false);
    }
  };

  const emptyHelp = options.length > 0 ? undefined : t(onCreate ? 'inline_create.empty_type_name' : 'inline_create.empty_ask');
  return (
    <Autocomplete<Option>
      fullWidth
      autoHighlight
      options={options}
      value={options.find((o) => o.id === value) ?? null}
      disabled={creating}
      getOptionLabel={text}
      getOptionKey={(o) => ('typed' in o ? 'typed' : o.id)}
      renderOption={(props, option) => {
        const { key, ...rest } = props;
        return <li key={key} {...rest}>{'typed' in option ? t('catalog_center.add_named', { name: option.typed }) : option.label}</li>;
      }}
      isOptionEqualToValue={(a, b) => !('typed' in a) && !('typed' in b) && a.id === b.id}
      noOptionsText={emptyHelp ?? t(onCreate ? 'common.no_records' : 'inline_create.not_listed_ask')}
      filterOptions={(all, state) => {
        const found = filter(all, state);
        const typed = state.inputValue.trim();
        const exists = options.some((o) => o.label.toLowerCase() === typed.toLowerCase());
        return onCreate && typed.length >= minLength && !exists ? [...found, { typed }] : found;
      }}
      onChange={(_, option) => {
        if (option && 'typed' in option) void create(option.typed);
        else onChange(option?.id ?? '');
      }}
      renderInput={(params) => (
        <TextField {...params} label={label} required={required} error={error} helperText={helperText ?? emptyHelp}
          InputProps={{ ...params.InputProps, endAdornment: <>{creating && <CircularProgress size={16}/>}{params.InputProps.endAdornment}</> }}/>
      )}
    />
  );
};
