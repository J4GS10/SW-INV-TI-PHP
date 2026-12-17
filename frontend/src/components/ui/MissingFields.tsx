import { Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';

/** What still blocks a form, named: a disabled button alone does not say what to complete. */
export const MissingFields = ({ fields }: { fields: string[] }) => {
  const { t } = useTranslation();
  if (fields.length === 0) return null;
  return <Typography variant="caption" color="text.secondary" role="status">{t('common.missing_fields', { fields: fields.join(', ') })}</Typography>;
};
