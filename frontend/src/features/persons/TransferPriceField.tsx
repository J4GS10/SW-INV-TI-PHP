import { useEffect, useState } from 'react';
import { Alert, CircularProgress, MenuItem, Stack, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { MoneyField } from '../../components/ui/MoneyField';
import { DEFAULT_CURRENCY, formatMoney } from '../../utils/currency';
import { accountingService, type AssetValuationResult, type TransferBasis } from '../accounting/accountingService';
import type { AssetTransfer } from './personService';

/** What the sites agreed for an asset; `null` while it is not complete. */
export type TransferPrice = Omit<AssetTransfer, 'asset'> | null;

interface Props {
  asset: string;
  code: string;
  /** The asset already belongs to a site of the new country: it only changes hands. */
  alreadyThere: (siteId: number | null) => boolean;
  onChange: (price: TransferPrice) => void;
}

/** The agreed price of a transferred asset: its book value or its cost as the books say today, another amount, or no charge (a gift). */
export const TransferPriceField = ({ asset, code, alreadyThere, onChange }: Props) => {
  const { t, i18n } = useTranslation();
  const [value, setValue] = useState<AssetValuationResult | null>(null);
  const [failed, setFailed] = useState(false);
  const [basis, setBasis] = useState<TransferBasis | ''>('');
  const [amount, setAmount] = useState('');
  const [currency, setCurrency] = useState<string>(DEFAULT_CURRENCY);

  useEffect(() => {
    let alive = true;
    accountingService.asset(asset).then((v) => {
      if (!alive) return;
      setValue(v);
      setCurrency(v.asset.currency || DEFAULT_CURRENCY);
      // Without a single figure to start from, the only way is to write the amount.
      if (v.totals.length !== 1) setBasis('OTHER');
    }).catch(() => { if (alive) setFailed(true); });
    return () => { alive = false; };
  }, [asset]);

  const free = value !== null && alreadyThere(value.asset.site_id);
  useEffect(() => {
    if (free) onChange({});
    else if (basis === '' || (basis === 'OTHER' && (amount === '' || !(Number(amount) >= 0)))) onChange(null);
    else if (basis === 'OTHER') onChange({ basis, amount, currency });
    // No charge: zero in the currency of the books, or in the one chosen when the asset has no cost.
    else onChange(basis === 'NO_CHARGE' ? { basis, currency } : { basis });
    // `onChange` is a new function on every render of the dialog: only what the person chose matters.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [free, basis, amount, currency]);

  if (failed) return <Alert severity="error">{t('common.error_loading')}</Alert>;
  if (!value) return <CircularProgress size={20}/>;
  if (free) return <Typography variant="body2" color="text.secondary">{t('country_change.price_not_needed', { code })}</Typography>;
  const total = value.totals.length === 1 ? value.totals[0] : null;
  const money = (v: string) => formatMoney(v, total?.currency, i18n.language);

  return (
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
      <TextField select required fullWidth size="small" label={t('country_change.price_of', { code })} value={basis} onChange={(e) => setBasis(e.target.value as TransferBasis)}>
        {total && <MenuItem value="BOOK_VALUE">{`${t('accounting.transfers.basis.BOOK_VALUE')}: ${money(total.book_value)}`}</MenuItem>}
        {total && <MenuItem value="COST">{`${t('accounting.transfers.basis.COST')}: ${money(total.acquisition_cost)}`}</MenuItem>}
        <MenuItem value="OTHER">{t('accounting.transfers.basis.OTHER')}</MenuItem>
        <MenuItem value="NO_CHARGE">{t('accounting.transfers.basis.NO_CHARGE')}</MenuItem>
      </TextField>
      {basis === 'OTHER' && <MoneyField required fullWidth size="small" label={t('country_change.price_amount', { code })} value={amount} onChange={setAmount}
        currency={currency} onCurrencyChange={setCurrency}/>}
    </Stack>
  );
};
