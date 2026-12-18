import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Alert, Autocomplete, Box, Button, IconButton, MenuItem, Stack, TextField, Tooltip } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import ContentCopyIcon from '@mui/icons-material/ContentCopy';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import UploadFileIcon from '@mui/icons-material/UploadFile';
import { useTranslation } from 'react-i18next';
import { useUnsavedChanges } from '../../hooks/useUnsavedChanges';
import { useSnackbar } from 'notistack';
import { DraftNotice, PageHeader, SectionCard, SedeField } from '../../components/ui';
import { useFormDraft } from '../../hooks/useFormDraft';
import { getApiErrorCode, getApiErrorMessage } from '../../api/errors';
import { useSedes } from '../../hooks/useSedes';
import { procurementService } from '../procurement/procurementService';
import type { Proveedor } from '../../types/procurement';
import { goodsReceiptService, receiptRules } from './goodsReceiptService';
import type { OriginRequirements, ReceiptOrigin, ReplaceableAsset } from './goodsReceiptService';
import { ReplacedAssetField } from './ReplacedAssetField';
import { currenciesForSite, normalizePurchaseOrder, orderYearDiffers, purchaseOrderProblem } from './purchaseOrder';
import { CURRENCIES } from '../../utils/currency';
import { catalogCodeLabel } from '../../utils/catalogLabels';
import { DateField } from '../../components/ui/DateField';
import { MissingFields } from '../../components/ui/MissingFields';
import { usePermissions } from '../../hooks/usePermissions';

interface LineDraft {
  key: number;
  item_text: string;
  quantity: string;
  unit_cost: string;
  warranty_months: string;
}

interface ReceiptDraft {
  originId: number | null;
  purchaseOrder: string;
  donor: string;
  replaced: ReplaceableAsset | null;
  supplierId: number | null;
  documentNumber: string;
  receivedDate: string;
  site: number | '';
  currency: string;
  notes: string;
  lines: Omit<LineDraft, 'key'>[];
}

/** A purchase, until the origins load: the same the server assumes when none is sent. */
const PURCHASE: OriginRequirements = { purchase_order: true, invoice: true, supplier: true, book_value: true, replaced_asset: false, attachment: false, donor: false };
let nextKey = 1;
const emptyLine = (): LineDraft => ({ key: nextKey++, item_text: '', quantity: '1', unit_cost: '', warranty_months: '' });

const LINE_FIELD_LABEL = {
  item_text: 'goods_receipt.item', quantity: 'goods_receipt.quantity', unit_cost: 'goods_receipt.unit_cost', warranty_months: 'goods_receipt.warranty_months',
} as const;

/** Compras solo dice qué llegó y cuánto: TI lo clasifica después. Fecha, sede y último proveedor vienen precargados. */
export const GoodsReceiptFormPage = () => {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { enqueueSnackbar } = useSnackbar();
  const { canOperate } = usePermissions();
  const { sedes, loading: loadingSedes } = useSedes();
  const [origins, setOrigins] = useState<ReceiptOrigin[]>([]);
  const [originId, setOriginId] = useState<number | null>(null);
  const [purchaseOrder, setPurchaseOrder] = useState('');
  const [donor, setDonor] = useState('');
  const [replaced, setReplaced] = useState<ReplaceableAsset | null>(null);
  const [suppliers, setSuppliers] = useState<Proveedor[]>([]);
  const [supplierId, setSupplierId] = useState<number | null>(null);
  const [supplierText, setSupplierText] = useState('');
  const [documentNumber, setDocumentNumber] = useState('');
  const [documentTaken, setDocumentTaken] = useState(false);
  const [receivedDate, setReceivedDate] = useState(receiptRules.today());
  const [site, setSite] = useState<number | ''>('');
  const [currency, setCurrency] = useState('GTQ');
  const [notes, setNotes] = useState('');
  const [lines, setLines] = useState<LineDraft[]>([emptyLine()]);
  const [file, setFile] = useState<File | null>(null);
  const [saving, setSaving] = useState(false);
  const dirty = !saving && (!!documentNumber.trim() || !!purchaseOrder.trim() || !!donor.trim() || !!replaced || !!notes.trim() || !!file || lines.some((l) => !!l.item_text.trim()));
  useUnsavedChanges(dirty, t('common.unsaved_leave'));
  const idempotencyKey = useRef(crypto.randomUUID());

  // Borrador: todo lo escrito menos el archivo, que no se guarda en el navegador.
  const restored = useRef(false);
  // What the person already chose is not replaced by a suggestion that arrives later.
  const touched = useRef({ site: false, currency: false, supplier: false, date: false });
  const draft = useFormDraft<ReceiptDraft>({
    form: 'goods-receipt', version: 2, dirty, warnOnLeave: false,
    values: { originId, purchaseOrder, donor, replaced, supplierId, documentNumber, receivedDate, site, currency, notes, lines: lines.map((line) => ({ item_text: line.item_text, quantity: line.quantity, unit_cost: line.unit_cost, warranty_months: line.warranty_months })) },
    onRestore: (values) => {
      restored.current = true;
      touched.current = { site: true, currency: true, supplier: true, date: true };
      setOriginId(values.originId);
      setPurchaseOrder(values.purchaseOrder);
      setDonor(values.donor);
      setReplaced(values.replaced);
      setSupplierId(values.supplierId);
      setDocumentNumber(values.documentNumber);
      setReceivedDate(values.receivedDate);
      setSite(values.site);
      setCurrency(values.currency);
      setNotes(values.notes);
      setLines(values.lines.length > 0 ? values.lines.map((line) => ({ ...line, key: nextKey++ })) : [emptyLine()]);
      setDocumentTaken(false);
    },
  });

  useEffect(() => {
    procurementService.listProveedores(true).then(setSuppliers).catch(() => {
      setSuppliers([]);
      enqueueSnackbar(t('common.error_loading'), { variant: 'warning' });
    });
  }, [enqueueSnackbar, t]);

  useEffect(() => {
    // Valores sugeridos (proveedor, moneda, fecha, sede): si no llegan, el formulario se llena a mano.
    goodsReceiptService.formContext().then((context) => {
      setOrigins(context.origins);
      const purchase = context.origins.find((o) => o.code === 'COMPRA') ?? context.origins[0];
      setOriginId((current) => (context.origins.some((o) => o.id === current) ? current : purchase?.id ?? null));
      if (restored.current) return;
      if (!touched.current.supplier) setSupplierId(context.supplier_id);
      if (!touched.current.currency) setCurrency(context.currency);
      if (!touched.current.date) setReceivedDate(context.received_date);
      if (context.site_id && !touched.current.site) setSite(context.site_id);
    }).catch(() => enqueueSnackbar(t('common.error_loading'), { variant: 'warning' }));
  }, [enqueueSnackbar, t]);

  // El origen decide qué se pide; lo que no aplica no se muestra ni se envía.
  const needs = origins.find((o) => o.id === originId)?.requirements ?? PURCHASE;
  const show = { supplier: needs.supplier || !needs.donor, document: needs.invoice || !needs.donor, order: needs.purchase_order || needs.book_value };
  const selectedSite = sedes.find((s) => s.SED_Sede === site);
  const siteCurrencies = currenciesForSite(CURRENCIES, selectedSite?.moneda);
  // La moneda elegida puede no servir en la sede nueva: se usa la local sin perder lo que la persona eligió.
  const effectiveCurrency = siteCurrencies.includes(currency) ? currency : selectedSite?.moneda ?? siteCurrencies[0];
  const orderProblem = show.order ? purchaseOrderProblem(purchaseOrder, needs.purchase_order, selectedSite?.pais_iso) : null;

  // Al elegir proveedor: moneda y sede de su último ingreso, salvo que el usuario ya las haya cambiado.
  const [fromSupplier, setFromSupplier] = useState(false);
  const applySupplierContext = async (supplier: number) => {
    const context = await goodsReceiptService.supplierContext(supplier).catch(() => null);
    let applied = false;
    if (context?.currency && !touched.current.currency) {
      setCurrency(context.currency);
      applied = true;
    }
    if (context?.site_id && !touched.current.site && sedes.some((s) => s.SED_Sede === context.site_id)) {
      setSite(context.site_id);
      applied = true;
    }
    setFromSupplier(applied);
  };

  const createSupplier = async () => {
    try {
      const created = await procurementService.createProveedor({ PRV_Nombre: supplierText.trim() });
      setSuppliers((prev) => [...prev, created].sort((a, b) => a.PRV_Nombre.localeCompare(b.PRV_Nombre)));
      setSupplierId(created.PRV_Proveedor);
      enqueueSnackbar(t('goods_receipt.supplier_created'), { variant: 'success' });
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    }
  };

  const bookValue = needs.book_value;
  const lineError = useCallback((line: LineDraft) => ({
    item_text: line.item_text.trim() ? null : 'item_required',
    quantity: receiptRules.quantityError(line.quantity),
    unit_cost: bookValue ? receiptRules.costError(line.unit_cost) : null,
    warranty_months: receiptRules.warrantyError(line.warranty_months),
  }), [bookValue]);
  const dateError = receiptRules.dateError(receivedDate);
  // What still blocks saving, named: a disabled button alone does not say what to fix.
  const missing = useMemo(() => {
    const fields: string[] = [];
    if (needs.supplier && !supplierId) fields.push(t('goods_receipt.supplier'));
    if (needs.donor && !donor.trim()) fields.push(t('goods_receipt.donor'));
    if (needs.replaced_asset && !replaced) fields.push(t('goods_receipt.replaced_asset'));
    if (orderProblem) fields.push(t('goods_receipt.purchase_order'));
    if ((needs.invoice && documentNumber.trim() === '') || (show.document && documentTaken)) fields.push(t('goods_receipt.document'));
    if (needs.attachment && !file) fields.push(t('goods_receipt.attachment'));
    if (site === '') fields.push(t('scope.sede'));
    if (dateError) fields.push(t('goods_receipt.received_date'));
    lines.forEach((line, index) => {
      const wrong = Object.entries(lineError(line)).filter(([, e]) => e !== null).map(([key]) => t(LINE_FIELD_LABEL[key as keyof typeof LINE_FIELD_LABEL]));
      if (wrong.length) fields.push(t('goods_receipt.missing_line', { n: index + 1, fields: wrong.join(', ') }));
    });
    return fields;
  }, [needs, supplierId, donor, replaced, orderProblem, documentNumber, show.document, documentTaken, file, site, dateError, lines, lineError, t]);
  const canSave = originId !== null && missing.length === 0 && lines.length > 0;

  const checkDocument = async () => {
    if (!supplierId || !documentNumber.trim()) return;
    setDocumentTaken(await goodsReceiptService.documentExists(supplierId, documentNumber.trim()).catch(() => false));
  };
  const change = (key: number, field: keyof LineDraft, value: string) =>
    setLines((all) => all.map((line) => (line.key === key ? { ...line, [field]: value } : line)));
  const copy = (line: LineDraft) => setLines((all) => [...all, { ...line, key: nextKey++ }]);

  const save = async () => {
    if (originId === null) return;
    setSaving(true);
    try {
      const saved = await goodsReceiptService.register({
        origin_id: originId, supplier_id: show.supplier ? supplierId : null, document_number: (show.document && documentNumber.trim()) || null,
        purchase_order: (show.order && normalizePurchaseOrder(purchaseOrder)) || null, donor: (needs.donor && donor.trim()) || null, replaced_asset_id: needs.replaced_asset ? replaced?.id ?? null : null,
        received_date: receivedDate, site_id: site === '' ? null : site, currency: effectiveCurrency, notes: notes.trim() || undefined,
        lines: lines.map((line) => ({ item_text: line.item_text.trim(), quantity: Number(line.quantity), unit_cost: bookValue ? line.unit_cost : '0', warranty_months: line.warranty_months === '' ? null : Number(line.warranty_months) })),
      }, idempotencyKey.current);
      if (file) {
        try {
          await goodsReceiptService.attach(saved.id, file);
        } catch (error: unknown) {
          enqueueSnackbar(getApiErrorMessage(error, t('goods_receipt.attach_failed')), { variant: 'warning' });
        }
      }
      draft.clear();
      enqueueSnackbar(t('goods_receipt.registered', { code: saved.code }), { variant: 'success' });
      navigate(`/ingresos/${saved.id}`);
    } catch (error: unknown) {
      if (getApiErrorCode(error) === 'GOODS_RECEIPT_DOCUMENT_ALREADY_REGISTERED') setDocumentTaken(true);
      enqueueSnackbar(getApiErrorMessage(error, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const message = (code: string | null) => (code ? t(`goods_receipt.errors.${code}`) : undefined);

  return (<Box sx={{ maxWidth: 1100, mx: 'auto' }}>
      <PageHeader title={t('goods_receipt.new')} subtitle={t('goods_receipt.new_help')} crumb={t('goods_receipt.new')} help="goods_receipts"/>
      <DraftNotice draft={draft}/>
      {canOperate && <Alert severity="info" sx={{ mb: 2 }}>{t('goods_receipt.own_needs_other')}</Alert>}
      <Stack spacing={3}>
        <SectionCard title={t('goods_receipt.document_section')}>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} sx={{ mb: 2 }}>
            <TextField sx={{ flex: 1 }} select required label={t('goods_receipt.origin')} value={origins.some((o) => o.id === originId) ? originId : ''} helperText={t('goods_receipt.origin_help')}
              onChange={(e) => setOriginId(Number(e.target.value))}>
              {origins.map((o) => <MenuItem key={o.id} value={o.id}>{catalogCodeLabel(t, 'origenes-ingreso', o.code, o.name)}</MenuItem>)}
            </TextField>
            <Box sx={{ flex: 1 }}><SedeField required value={site} onChange={(value) => { touched.current.site = true; setSite(value); }} sedes={sedes} loading={loadingSedes}/></Box>
            {show.order && <TextField sx={{ flex: 1 }} required={needs.purchase_order} label={t('goods_receipt.purchase_order')} value={purchaseOrder} placeholder={`OC${selectedSite?.pais_iso ?? 'GT'}${receivedDate.slice(2, 4)}0001`}
              onChange={(e) => setPurchaseOrder(e.target.value)} onBlur={() => setPurchaseOrder(normalizePurchaseOrder(purchaseOrder))} inputProps={{ maxLength: 30 }}
              error={!!orderProblem && purchaseOrder.trim() !== ''}
              helperText={orderProblem && purchaseOrder.trim() !== '' ? t(`goods_receipt.errors.${orderProblem}`, { country: selectedSite?.pais_iso })
                : t(orderYearDiffers(purchaseOrder, receivedDate) ? 'goods_receipt.warnings.PURCHASE_ORDER_YEAR_DIFFERS' : 'goods_receipt.purchase_order_help')}/>}
            {needs.donor && <TextField sx={{ flex: 1 }} required label={t('goods_receipt.donor')} value={donor} onChange={(e) => setDonor(e.target.value)} helperText={t('goods_receipt.donor_help')} inputProps={{ maxLength: 200 }}/>}
            {needs.replaced_asset && <ReplacedAssetField value={replaced} onChange={setReplaced}/>}
          </Stack>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
            {show.supplier && <Autocomplete sx={{ flex: 2 }} options={suppliers} value={suppliers.find((s) => s.PRV_Proveedor === supplierId) ?? null}
              getOptionLabel={(s) => s.PRV_Nombre} isOptionEqualToValue={(a, b) => a.PRV_Proveedor === b.PRV_Proveedor}
              onChange={(_, s) => { touched.current.supplier = true; setSupplierId(s?.PRV_Proveedor ?? null); setDocumentTaken(false); if (s) void applySupplierContext(s.PRV_Proveedor); }}
              onInputChange={(_, text, reason) => { if (reason === 'input') touched.current.supplier = true; setSupplierText(text); }}
              noOptionsText={supplierText.trim().length >= 2
                ? <Button size="small" onMouseDown={(e) => e.preventDefault()} onClick={() => { void createSupplier(); }}>{t('goods_receipt.create_supplier', { name: supplierText.trim() })}</Button>
                : t('goods_receipt.no_supplier')}
              renderInput={(params) => <TextField {...params} required={needs.supplier} label={t('goods_receipt.supplier')} error={needs.supplier && !supplierId && documentNumber !== ''} helperText={needs.supplier && !supplierId && documentNumber !== '' ? t('goods_receipt.errors.supplier_required') : undefined}/>}/>}
            {show.document && <TextField sx={{ flex: 1 }} required={needs.invoice} label={t('goods_receipt.document')} value={documentNumber} placeholder="F-001234"
              onChange={(e) => { setDocumentNumber(e.target.value); setDocumentTaken(false); }} onBlur={() => { void checkDocument(); }}
              error={documentTaken} helperText={documentTaken ? t('goods_receipt.errors.document_taken') : t('goods_receipt.document_help')} inputProps={{ maxLength: 60 }}/>}
            <DateField sx={{ flex: 1 }} required label={t('goods_receipt.received_date')} value={receivedDate} onChange={(e) => { touched.current.date = true; setReceivedDate(e.target.value); }}
              error={!!dateError} helperText={message(dateError)} slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: receiptRules.today() } }}/>
          </Stack>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} sx={{ mt: 2 }}>
            {bookValue && <TextField sx={{ flex: 1 }} select label={t('goods_receipt.currency')} value={effectiveCurrency} onChange={(e) => { touched.current.currency = true; setCurrency(e.target.value); }}
              helperText={fromSupplier ? t('suggestions.hint', { reason: t('suggestions.reasons.supplier_last_receipt') }) : undefined}>
              {siteCurrencies.map((c) => <MenuItem key={c} value={c}>{c}</MenuItem>)}
            </TextField>}
            <Button sx={{ flex: 1 }} component="label" variant="outlined" startIcon={<UploadFileIcon />}>
              {file ? file.name : `${t('goods_receipt.attach')}${needs.attachment ? ' *' : ''}`}
              <input hidden type="file" accept="image/*,application/pdf" onChange={(e) => setFile(e.target.files?.[0] ?? null)}/>
            </Button>
          </Stack>
        </SectionCard>

        <SectionCard title={t('goods_receipt.lines_section')} subtitle={t(bookValue ? 'goods_receipt.lines_help' : 'goods_receipt.lines_no_value')}>
          <Stack spacing={1.5}>
            {lines.map((line, index) => {
              const errors = lineError(line);
              const touched = line.item_text !== '' || line.unit_cost !== '';
              return (<Stack key={line.key} direction={{ xs: 'column', md: 'row' }} spacing={1} alignItems="flex-start">
                  <TextField sx={{ flex: 3 }} size="small" required autoFocus={index === lines.length - 1 && index > 0} label={t('goods_receipt.item')} placeholder={t('goods_receipt.item_placeholder')} value={line.item_text} onChange={(e) => change(line.key, 'item_text', e.target.value)} inputProps={{ maxLength: 255 }}
                    error={touched && !!errors.item_text} helperText={touched ? message(errors.item_text) : undefined}/>
                  <TextField sx={{ flex: 1 }} size="small" required label={t('goods_receipt.quantity')} value={line.quantity} onChange={(e) => change(line.key, 'quantity', e.target.value)} inputProps={{ inputMode: 'numeric' }}
                    error={!!errors.quantity} helperText={message(errors.quantity)}/>
                  {bookValue && <TextField sx={{ flex: 1 }} size="small" required label={t('goods_receipt.unit_cost')} placeholder="1250.00" value={line.unit_cost} onChange={(e) => change(line.key, 'unit_cost', e.target.value)} inputProps={{ inputMode: 'decimal' }}
                    error={touched && !!errors.unit_cost} helperText={touched ? message(errors.unit_cost) : undefined}/>}
                  <TextField sx={{ flex: 1 }} size="small" label={t('goods_receipt.warranty_months')} value={line.warranty_months} onChange={(e) => change(line.key, 'warranty_months', e.target.value)} inputProps={{ inputMode: 'numeric' }}
                    error={!!errors.warranty_months} helperText={message(errors.warranty_months)}/>
                  <Tooltip title={t('goods_receipt.copy_line')}><IconButton aria-label={t('goods_receipt.copy_line')} onClick={() => copy(line)}><ContentCopyIcon fontSize="small"/></IconButton></Tooltip>
                  <Tooltip title={t('goods_receipt.remove_line')}><span><IconButton aria-label={t('goods_receipt.remove_line')} disabled={lines.length === 1} onClick={() => setLines((all) => all.filter((l) => l.key !== line.key))}><DeleteOutlineIcon fontSize="small"/></IconButton></span></Tooltip>
                </Stack>);
            })}
            <Box><Button startIcon={<AddIcon />} onClick={() => setLines((all) => [...all, emptyLine()])}>{t('goods_receipt.add_line')}</Button></Box>
          </Stack>
          <TextField fullWidth multiline minRows={2} sx={{ mt: 2 }} label={t('goods_receipt.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} inputProps={{ maxLength: 500 }}/>
        </SectionCard>

        <Stack direction="row" justifyContent="flex-end" alignItems="center" spacing={2}>
          {!canSave && <MissingFields fields={missing}/>}
          <Button variant="text" onClick={() => navigate('/ingresos')}>{t('common.cancel')}</Button>
          <Button variant="contained" disabled={!canSave || saving} onClick={() => { void save(); }}>{t('goods_receipt.save')}</Button>
        </Stack>
      </Stack>
    </Box>);
};
