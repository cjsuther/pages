import { describe, it, expect } from 'vitest';
import { hoyEnArgentina } from '../../src/utils/fechas';

describe('hoyEnArgentina', () => {
  it('durante el día coincide con la fecha UTC', () => {
    expect(hoyEnArgentina(new Date('2026-08-16T15:00:00Z'))).toBe('2026-08-16');
  });

  /** La franja que rompía: 22:30 en Argentina, ya el día siguiente en UTC. */
  it('a las 22:30 de Argentina sigue siendo el mismo día', () => {
    expect(hoyEnArgentina(new Date('2026-08-17T01:30:00Z'))).toBe('2026-08-16');
  });

  it('cambia a la medianoche de Argentina', () => {
    expect(hoyEnArgentina(new Date('2026-08-17T02:59:00Z'))).toBe('2026-08-16');
    expect(hoyEnArgentina(new Date('2026-08-17T03:00:00Z'))).toBe('2026-08-17');
  });

  it('cruza fin de año', () => {
    expect(hoyEnArgentina(new Date('2027-01-01T02:00:00Z'))).toBe('2026-12-31');
  });

  it('sin argumento usa el momento actual', () => {
    expect(hoyEnArgentina()).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  });
});
