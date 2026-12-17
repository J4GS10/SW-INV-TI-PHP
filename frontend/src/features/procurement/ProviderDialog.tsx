import { useEffect, useState } from 'react';
import { useForm, type Resolver } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { issueText, providerSchema } from '../../validation/schemas';
import { Box, DialogTitle, DialogContent, DialogActions, Button, TextField, CircularProgress, Stack } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { getApiErrorDetail, getApiErrorMessage } from '../../api/errors';
import { procurementService } from './procurementService';
import { Proveedor, ProveedorCreate } from '../../types/procurement';
import { DraftNotice, SectionCard } from '../../components/ui';
import { useFormDraft } from '../../hooks/useFormDraft';
import { Dialog } from '../../components/ui/Dialog';
import { withRowVersion } from '../../api/rowVersion';
import { normalizeTaxId } from '../../utils/autofill';
import { mostUsedCode } from '../../utils/phone';
import { PhoneField } from '../../components/ui/PhoneField';
interface Props {
    open: boolean;
    onClose: (refresh?: boolean) => void;
    toEdit?: Proveedor | null;
}
export const ProviderDialog = ({ open, onClose, toEdit }: Props) => {
    const { t } = useTranslation();
    const { enqueueSnackbar } = useSnackbar();
    const isEdit = !!toEdit;
    const { register, handleSubmit, reset, watch, setValue, formState: { errors, isDirty } } = useForm<ProveedorCreate>({ mode: 'onChange',
        resolver: zodResolver(providerSchema) as unknown as Resolver<ProveedorCreate> });
    const [loading, setLoading] = useState(false);
    const draft = useFormDraft<ProveedorCreate>({
        form: 'provider', record: toEdit?.PRV_Proveedor, base: toEdit?.row_version, version: 2, values: watch(), dirty: isDirty && !loading, active: open,
        onRestore: (values) => reset(values, { keepDefaultValues: true }),
    });
    // No hay fuente pública gratuita del NIT: se normaliza y se avisa si ya lo tiene otro proveedor.
    const [others, setOthers] = useState<Proveedor[]>([]);
    const taxId = normalizeTaxId(watch('PRV_Identificacion_Fiscal') ?? '');
    const taxIdOwner = taxId ? others.find((p) => p.PRV_Proveedor !== toEdit?.PRV_Proveedor && normalizeTaxId(p.PRV_Identificacion_Fiscal ?? '') === taxId) : undefined;
    const taxIdField = register('PRV_Identificacion_Fiscal');
    // El proveedor no tiene sede: su teléfono se propone con el código más usado entre los proveedores.
    const phoneCountry = mostUsedCode(others.map((p) => p.PRV_Telefono_Pais));
    useEffect(() => {
        if (!open)
            return;
        procurementService.listProveedores().then(setOthers).catch(() => setOthers([]));
        reset(toEdit ? {
            PRV_Nombre: toEdit.PRV_Nombre,
            PRV_Identificacion_Fiscal: toEdit.PRV_Identificacion_Fiscal ?? '',
            PRV_Contacto: toEdit.PRV_Contacto ?? '',
            PRV_Email: toEdit.PRV_Email ?? '',
            PRV_Telefono_Pais: toEdit.PRV_Telefono_Pais ?? '',
            PRV_Telefono_Numero: toEdit.PRV_Telefono_Numero ?? '',
            PRV_Direccion: toEdit.PRV_Direccion ?? '',
        } : {
            PRV_Nombre: '', PRV_Identificacion_Fiscal: '', PRV_Contacto: '',
            PRV_Email: '', PRV_Telefono_Pais: '', PRV_Telefono_Numero: '', PRV_Direccion: '',
        });
    }, [open, toEdit, reset]);
    const onSubmit = async (data: ProveedorCreate) => {
        setLoading(true);
        try {
            // Limpiar strings vacíos para que el backend reciba null/omitido.
            const payload: ProveedorCreate = { PRV_Nombre: data.PRV_Nombre.trim() };
            const optionalFields: Array<keyof Omit<ProveedorCreate, 'PRV_Nombre'>> = [
                'PRV_Identificacion_Fiscal',
                'PRV_Contacto',
                'PRV_Email',
                'PRV_Direccion',
            ];
            optionalFields.forEach((field) => {
                const value = data[field]?.trim();
                if (value)
                    payload[field] = value;
            });
            // País y número viajan juntos; sin número, los dos vacíos (el servidor borra el teléfono).
            payload.PRV_Telefono_Numero = data.PRV_Telefono_Numero || null;
            payload.PRV_Telefono_Pais = data.PRV_Telefono_Numero ? (data.PRV_Telefono_Pais || phoneCountry) : null;
            if (isEdit && toEdit) {
                await procurementService.updateProveedor(toEdit.PRV_Proveedor, withRowVersion(payload, toEdit));
                enqueueSnackbar(t('common.success_update'), { variant: 'success' });
            }
            else {
                await procurementService.createProveedor(payload);
                enqueueSnackbar(t('procurement.provider_created'), { variant: 'success' });
            }
            draft.clear();
            onClose(true);
        }
        catch (err: unknown) {
            const code = getApiErrorDetail(err);
            enqueueSnackbar(code === 'SUPPLIER_ALREADY_EXISTS'
                ? t('procurement.err_provider_exists')
                : getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
        finally {
            setLoading(false);
        }
    };
    return (<Dialog open={open} onClose={() => onClose()} onDiscard={draft.discard} maxWidth="sm" fullWidth>
      <DialogTitle>{isEdit ? t('common.edit') : t('procurement.new_provider')}</DialogTitle>
      <form onSubmit={handleSubmit(onSubmit)}>
        <DialogContent>
          <DraftNotice draft={draft}/>
          <Stack spacing={2} sx={{ mt: 1 }}>
            <SectionCard title={t('procurement.sections.general')}>
              <TextField autoFocus fullWidth margin="dense" label={t('procurement.provider_name')} {...register('PRV_Nombre', { required: true, minLength: 2 })} error={!!errors.PRV_Nombre} helperText={issueText(t, errors.PRV_Nombre?.message)}/>
              <TextField fullWidth margin="dense" label={t('procurement.tax_id')} {...taxIdField}
                onBlur={(e) => { void taxIdField.onBlur(e); setValue('PRV_Identificacion_Fiscal', normalizeTaxId(e.target.value), { shouldDirty: true }); }}
                error={!!taxIdOwner} helperText={taxIdOwner ? t('procurement.tax_id_taken', { name: taxIdOwner.PRV_Nombre }) : undefined}/>
            </SectionCard>
            <SectionCard title={t('procurement.sections.contact')}>
              <Stack direction="row" spacing={2}>
                <TextField fullWidth margin="dense" label={t('procurement.contact')} {...register('PRV_Contacto')}
                  error={!!errors.PRV_Contacto} helperText={issueText(t, errors.PRV_Contacto?.message)}/>
                <TextField fullWidth margin="dense" type="email" label={t('procurement.email')} {...register('PRV_Email')}
                  error={!!errors.PRV_Email} helperText={issueText(t, errors.PRV_Email?.message)}/>
              </Stack>
              <Stack direction="row" spacing={2}>
                <Box sx={{ width: '100%', mt: 1 }}>
                  <PhoneField label={t('procurement.phone')} country={watch('PRV_Telefono_Pais') || phoneCountry} number={watch('PRV_Telefono_Numero') ?? ''}
                    onChange={(pais, numero) => {
                      setValue('PRV_Telefono_Pais', pais, { shouldDirty: true });
                      setValue('PRV_Telefono_Numero', numero, { shouldDirty: true });
                    }}/>
                </Box>
                <TextField fullWidth margin="dense" label={t('procurement.address')} {...register('PRV_Direccion')}
                  error={!!errors.PRV_Direccion} helperText={issueText(t, errors.PRV_Direccion?.message)}/>
              </Stack>
            </SectionCard>
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => onClose()} color="inherit">{t('common.cancel')}</Button>
          <Button type="submit" variant="contained" disabled={loading}>
            {loading ? <CircularProgress size={24}/> : t('common.save')}
          </Button>
        </DialogActions>
      </form>
    </Dialog>);
};
