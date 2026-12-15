import { useEffect } from 'react';
import { Alert, Button, Stack } from '@mui/material';
import DescriptionIcon from '@mui/icons-material/Description';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { useFilePreview } from '../../components/file-preview/file-preview-context';
import { usePermissions } from '../../hooks/usePermissions';
import { useSedes } from '../../hooks/useSedes';
import { normalizeLanguage } from '../../types/language';
import { accountingService } from '../accounting/accountingService';
import { TransferPriceField, type TransferPrice } from '../persons/TransferPriceField';

/** Whether the custody goes to another country and, if so, the price the sites agreed (`null` while it is missing). */
export interface CrossCountryState {
  crosses: boolean;
  price: TransferPrice;
}

interface Props {
  asset: string;
  code: string;
  /** Site that owns the asset today. */
  from: number | null | undefined;
  /** Site of the destination area. */
  to: number | null | undefined;
  onChange: (state: CrossCountryState) => void;
}

/**
 * An asset that goes to somebody in another country changes owner: the giving site and the receiving one agree a price
 * (book value, cost, another amount or no charge). Only administration agrees it; whoever sees no amounts is told so.
 */
export const CrossCountryPrice = ({ asset, code, from, to, onChange }: Props) => {
  const { t, i18n } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { showBlob } = useFilePreview();
  const { canAdminInventory } = usePermissions();
  const { sedes } = useSedes();
  const country = (site: number | null | undefined) => sedes.find((s) => s.SED_Sede === site)?.pais_iso ?? null;
  const [a, b] = [country(from), country(to)];
  const crosses = from != null && to != null && from !== to && a !== null && b !== null && a !== b;

  useEffect(() => {
    if (!crosses) onChange({ crosses: false, price: {} });
    // While it is missing, the dialog cannot be sent.
    else if (!canAdminInventory) onChange({ crosses: true, price: null });
    // `onChange` is a new function on every render of the dialog.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [crosses, canAdminInventory]);

  if (!crosses) return null;
  if (!canAdminInventory) return <Alert severity="warning">{t('operations.cross_country.admin_only')}</Alert>;

  const report = async () => {
    try {
      showBlob(await accountingService.transferReport([asset], normalizeLanguage(i18n.resolvedLanguage)), `${t('country_change.report_file')}.pdf`);
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
    }
  };

  return (
    <Stack spacing={1.5}>
      <Alert severity="info" action={<Button size="small" color="inherit" startIcon={<DescriptionIcon/>} onClick={() => void report()}>{t('country_change.report')}</Button>}>
        {t('operations.cross_country.help')}
      </Alert>
      {/* Otro equipo empieza sin precio: lo elegido para el anterior no pasa a este. */}
      <TransferPriceField key={asset} asset={asset} code={code} alreadyThere={() => false} onChange={(price) => onChange({ crosses: true, price })}/>
    </Stack>
  );
};
