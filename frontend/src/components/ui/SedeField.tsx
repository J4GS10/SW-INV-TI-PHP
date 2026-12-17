import { MenuItem, TextField, type TextFieldProps } from '@mui/material';
import { useTranslation } from 'react-i18next';

import type { SedeAlcance } from '../../api/scopeService';
import { SiteCreateButton } from '../../features/locations/SiteCreateButton';
import { useGlobalScope } from '../../hooks/useGlobalScope';
import { usePermissions } from '../../hooks/usePermissions';

interface Props extends Omit<TextFieldProps, 'value' | 'onChange' | 'select' | 'children'> {
  value: number | '';
  onChange: (value: number | '') => void;
  sedes: SedeAlcance[];
  loading?: boolean;
}

/** Whoever may create the site is not told to ask for it. */
const NoSitesYet = () => {
  const { t } = useTranslation();
  const { canAdminInventory } = usePermissions();
  return <>{t(useGlobalScope(canAdminInventory) ? 'scope.none_yet_own' : 'scope.none_yet')}</>;
};

/**
 * Selector de sede (alcance de datos). Solo lista las sedes del alcance del
 * usuario; con una sola sede el formulario la prellena como sugerencia.
 */
export const SedeField = ({ value, onChange, sedes, loading, helperText, ...rest }: Props) => {
  const { t } = useTranslation();
  const known = value === '' || sedes.some((s) => s.SED_Sede === value);
  const none = !loading && sedes.length === 0;
  return (<>
    <TextField
      {...rest}
      select
      fullWidth
      value={known ? value : ''}
      onChange={(event) => onChange(event.target.value === '' ? '' : Number(event.target.value))}
      label={rest.label ?? t('scope.sede')}
      helperText={none ? <NoSitesYet/> : helperText ?? (loading ? t('common.loading') : undefined)}
    >
      {sedes.map((sede) => (
        <MenuItem key={sede.SED_Sede} value={sede.SED_Sede}>
          {sede.SED_Nombre}{sede.ubicacion ? ` · ${sede.ubicacion}` : ''}
        </MenuItem>
      ))}
    </TextField>
    {!rest.disabled && none && <SiteCreateButton onCreated={onChange}/>}
  </>);
};
