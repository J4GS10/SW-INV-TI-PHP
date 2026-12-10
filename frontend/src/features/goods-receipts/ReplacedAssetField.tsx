import { useEffect, useState } from 'react';
import { Autocomplete, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { goodsReceiptService, type ReplaceableAsset } from './goodsReceiptService';

interface Props {
  value: ReplaceableAsset | null;
  onChange: (asset: ReplaceableAsset | null) => void;
}

/** The asset that goes back under warranty, found by code or serial number among those of the user's sites. */
export const ReplacedAssetField = ({ value, onChange }: Props) => {
  const { t } = useTranslation();
  const [text, setText] = useState('');
  const [options, setOptions] = useState<ReplaceableAsset[]>([]);
  const search = useDebouncedValue(text.trim());

  useEffect(() => {
    let active = true;
    const request = search.length < 2 ? Promise.resolve([]) : goodsReceiptService.replaceableAssets(search).catch(() => []);
    void request.then((found) => { if (active) setOptions(found); });
    return () => { active = false; };
  }, [search]);

  return (
    <Autocomplete sx={{ flex: 1 }} options={options} value={value} filterOptions={(all) => all}
      getOptionLabel={(a) => [a.code, a.product, a.serial].filter(Boolean).join(' · ')} isOptionEqualToValue={(a, b) => a.id === b.id}
      onChange={(_, asset) => onChange(asset)} onInputChange={(_, input) => setText(input)}
      noOptionsText={t(search.length < 2 ? 'goods_receipt.replaced_type' : 'common.no_records')}
      renderInput={(params) => <TextField {...params} required label={t('goods_receipt.replaced_asset')} helperText={t('goods_receipt.replaced_help')}/>}/>
  );
};
