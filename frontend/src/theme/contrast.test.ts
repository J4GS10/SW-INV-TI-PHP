import { describe, expect, it } from 'vitest';

import { contrastRatio, readableSurface } from './contrast';
import { PALETTE_PRESETS } from './theme';

describe('readableSurface', () => {
  it('deja el color tal cual cuando ya se lee bien', () => {
    expect(readableSurface('#7ebfa0')).toEqual({ bg: '#7ebfa0', text: '#0b1220' });
  });

  it('el botón de muestra de cada paleta alcanza 4,5:1 (Terracota quedaba en 4,47)', () => {
    for (const p of PALETTE_PRESETS) {
      const { bg, text } = readableSurface(p.secondary);
      expect(contrastRatio(text, bg), p.name).toBeGreaterThanOrEqual(4.5);
    }
  });
});
