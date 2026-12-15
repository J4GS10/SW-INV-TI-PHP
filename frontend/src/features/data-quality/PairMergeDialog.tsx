import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { MergeDialog, type MergeApi, type MergePreview } from '../../components/MergeDialog';
import { catalogService } from '../catalogs/catalogService';
import { catalogoService } from '../../api/catalogoService';
import { componentService } from '../component-catalog/componentService';
import { personService } from '../persons/personService';
import { procurementService } from '../procurement/procurementService';
import type { DuplicatePair } from './dataQualityService';

const brandMerges: MergeApi<MergePreview> = {
  preview: (from, into) => catalogoService.previaFusion('marcas', from, into),
  merge: (from, into) => catalogoService.fusionar('marcas', from, into),
};

/** The merge dialog of each catalog, with both records already chosen. */
export const PairMergeDialog = ({ pair, onClose }: { pair: DuplicatePair; onClose: (done: boolean) => void }) => {
  const { t } = useTranslation();
  const { kind, from, into } = pair;
  const person = useMemo(() => ({ from: { id: from.id, name: from.name }, into: { id: into.id, name: into.name } }), [from, into]);
  const record = useMemo(() => ({ from: { id: Number(from.id), name: from.name }, into: { id: Number(into.id), name: into.name } }), [from, into]);
  switch (kind) {
    case 'person': return <MergeDialog {...person} api={personService.merges} help={t('merge.help_people')} onClose={onClose}/>;
    case 'supplier': return <MergeDialog {...record} api={procurementService.supplierMerges} onClose={onClose}/>;
    case 'model': return <MergeDialog {...record} api={catalogService.modelMerges} onClose={onClose}/>;
    case 'component': return <MergeDialog {...record} api={componentService.merges} onClose={onClose}/>;
    case 'brand': return <MergeDialog {...record} api={brandMerges} onClose={onClose}/>;
  }
};
