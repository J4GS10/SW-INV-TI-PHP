import { useCallback } from 'react';
import { useTranslation } from 'react-i18next';
import { getApiErrorCode } from '../../api/errors';
import { useConfirm } from '../../components/confirm-context';

/**
 * Runs a change on an account; if the server answers that it would leave no IT administrator, asks and repeats it
 * confirmed. Declining ends in that same error, whose text explains why.
 */
export const useLastItAdminConfirmation = () => {
  const { t } = useTranslation();
  const confirm = useConfirm();
  return useCallback(async (action: (confirmed: boolean) => Promise<void>): Promise<void> => {
    try {
      await action(false);
    } catch (error) {
      if (getApiErrorCode(error) !== 'LAST_IT_ADMIN_NEEDS_CONFIRMATION') throw error;
      if (!(await confirm({ title: t('users.last_it_admin.title'), message: t('users.last_it_admin.message'), confirmText: t('users.last_it_admin.confirm'), destructive: true }))) throw error;
      await action(true);
    }
  }, [confirm, t]);
};
