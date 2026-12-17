import { AxiosError, type AxiosResponse } from 'axios';
import { beforeAll, describe, expect, it } from 'vitest';

import i18n from '../i18n';
import { getApiErrorMessage } from './errors';

const rejected = (errors: { loc: string[]; msg: string }[]) =>
  new AxiosError('x', 'ERR', undefined, undefined, { status: 422, data: { detail: 'VALIDATION_ERROR', errors } } as AxiosResponse);

describe('validation errors', () => {
  beforeAll(async () => { await i18n.changeLanguage('es'); });

  it('names the data to check', () => {
    expect(getApiErrorMessage(rejected([{ loc: ['body', 'SED_Sede'], msg: 'Field required' }]), 'x')).toBe('Revise estos datos: Sede.');
  });
  it('says which rule was broken when it has a text', () => {
    expect(getApiErrorMessage(rejected([{ loc: ['body'], msg: 'Value error, DESTINATION_NEEDS_THE_ASSET' }]), 'x')).toBe(i18n.t('api_errors.DESTINATION_NEEDS_THE_ASSET'));
  });
  it('never shows a technical name', () => {
    expect(getApiErrorMessage(rejected([{ loc: ['body', 'XYZ_Interno'], msg: 'Field required' }]), 'x')).toBe(i18n.t('api_errors.VALIDATION_ERROR'));
  });
});
