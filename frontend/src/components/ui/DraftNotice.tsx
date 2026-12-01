import { Alert, Button, Stack } from '@mui/material';
import { useTranslation } from 'react-i18next';

import type { FormDraft } from '../../hooks/useFormDraft';
import { draftAge } from '../../utils/formDraft';

/** Offers to continue or discard a saved draft, or tells that an old one was dropped. */
export const DraftNotice = ({ draft }: { draft: FormDraft }) => {
  const { t, i18n } = useTranslation();
  if (draft.pending) {
    return (
      <Alert severity="info" sx={{ mb: 2 }} data-testid="draft-notice"
        action={(
          <Stack direction="row" spacing={1}>
            <Button color="inherit" size="small" variant="outlined" onClick={draft.restore}>{t('draft.continue')}</Button>
            <Button color="inherit" size="small" onClick={draft.discard}>{t('draft.discard')}</Button>
          </Stack>
        )}>
        {t('draft.found', { when: draftAge(draft.pending.savedAt, i18n.language, t('draft.just_now')) })}
      </Alert>
    );
  }
  if (draft.outdated) {
    return <Alert severity="warning" sx={{ mb: 2 }} onClose={draft.dismissOutdated}>{t('draft.outdated')}</Alert>;
  }
  return null;
};
