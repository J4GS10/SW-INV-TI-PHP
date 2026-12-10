import { useEffect, useState } from 'react';
import { Button, Chip, DialogActions, DialogContent, DialogContentText, DialogTitle, List, ListItem, ListItemText } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { onDuplicateFound, type DuplicateFound } from '../api/duplicates';
import { Dialog } from './ui/Dialog';

/** One dialog for every creation form: reactivate a deactivated record, or confirm that a similar one is different. */
export const DuplicateDialog = () => {
  const { t } = useTranslation();
  const [pending, setPending] = useState<{ found: DuplicateFound; answer: (yes: boolean) => void } | null>(null);
  const [open, setOpen] = useState(false);

  useEffect(() => onDuplicateFound((found) => new Promise<boolean>((resolve) => {
    setPending({ found, answer: resolve });
    setOpen(true);
  })), []);

  if (!pending) return null;
  const { found } = pending;
  const answer = (yes: boolean) => { pending.answer(yes); setOpen(false); };

  return (<Dialog open={open} onClose={() => answer(false)} maxWidth="xs" fullWidth>
    <DialogTitle>{t(`duplicates.${found.kind}_title`)}</DialogTitle>
    <DialogContent>
      <DialogContentText>{t(`duplicates.${found.kind}_message`, { name: found.name })}</DialogContentText>
      {found.kind === 'similar' && (<>
        <List dense>
          {found.matches.map((match, i) => (<ListItem key={`${i}-${match.name}`} disableGutters
            secondaryAction={match.active ? undefined : <Chip size="small" label={t('duplicates.inactive')}/>}>
            <ListItemText primary={match.name} primaryTypographyProps={{ sx: { fontWeight: 600, wordBreak: 'break-word' } }}/>
          </ListItem>))}
        </List>
        <DialogContentText variant="body2">{t('duplicates.similar_hint')}</DialogContentText>
      </>)}
    </DialogContent>
    <DialogActions>
      <Button onClick={() => answer(false)} autoFocus={found.kind === 'similar'}>{t('common.cancel')}</Button>
      <Button variant="contained" onClick={() => answer(true)} autoFocus={found.kind === 'inactive'}>
        {t(found.kind === 'inactive' ? 'duplicates.reactivate' : 'duplicates.create_anyway')}
      </Button>
    </DialogActions>
  </Dialog>);
};
