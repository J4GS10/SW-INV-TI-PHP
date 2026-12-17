import { useCallback } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * What a selector says when it offers nothing: an empty list never leaves someone without knowing what is missing
 * and who registers it. Whoever may create the record has the «+ Create…» button next to the selector.
 */
export function useEmptyListText() {
  const { t } = useTranslation();
  return useCallback((isEmpty: boolean, canCreate: boolean): string => {
    if (canCreate) return t(isEmpty ? 'inline_create.empty_own' : 'common.no_options');
    return t(isEmpty ? 'inline_create.empty_ask' : 'inline_create.not_listed_ask');
  }, [t]);
}

/** Same for the people selectors, which search while typing. */
export function useNobodyFoundText() {
  const { t } = useTranslation();
  return useCallback((typed: string): string =>
    (typed.trim().length < 2 ? t('common.type_to_search') : t('inline_create.person_not_found', { name: typed.trim() })), [t]);
}
