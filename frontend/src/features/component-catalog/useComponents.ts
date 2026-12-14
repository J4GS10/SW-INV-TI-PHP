import { useCallback, useEffect, useState } from 'react';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { componentService, type CatalogComponent } from './componentService';

/**
 * The specification types kept as a catalog (processor, operating system…): their value is picked from the
 * master catalog instead of typed. A role that cannot read the catalog gets an empty set and keeps the list.
 */
export const useCatalogSpecTypes = (): Set<number> => {
  const [types, setTypes] = useState<Set<number>>(new Set());
  const tick = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.catalogos] });
  useEffect(() => {
    let alive = true;
    componentService.types()
      .then((list) => { if (alive) setTypes(new Set(list.map((t) => t.id))); })
      .catch(() => { if (alive) setTypes(new Set()); });
    return () => { alive = false; };
  }, [tick]);
  return types;
};

/** The active components of one specification type, reloaded when anyone changes the catalog. */
export const useComponents = (specificationType: number | null) => {
  const [components, setComponents] = useState<CatalogComponent[]>([]);
  const [loading, setLoading] = useState(false);
  const tick = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.catalogos] });

  const reload = useCallback(async () => {
    if (specificationType === null) {
      setComponents([]);
      return [];
    }
    setLoading(true);
    try {
      const list = await componentService.list(specificationType);
      setComponents(list);
      return list;
    } catch {
      setComponents([]);
      return [];
    } finally {
      setLoading(false);
    }
  }, [specificationType]);

  useEffect(() => { void reload(); }, [reload, tick]);
  return { components, loading, reload };
};
