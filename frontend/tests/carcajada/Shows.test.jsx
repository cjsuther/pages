import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { screen } from '@testing-library/react';
import Shows from '../../src/carcajada/Shows';
import { renderConProviders, crearAuth, usuarioDePrueba } from '../helpers/render';

function respuesta(cuerpo, ok = true) {
  return Promise.resolve({ ok, json: () => Promise.resolve(cuerpo) });
}

const show = (datos) => ({
  ciclo: 'JaJaJaJueves', hora: '21:00:00', lugar: 'Humboldt 1574', comediantes: 3, evaluados: 0, ...datos,
});

describe('Shows', () => {
  beforeEach(() => {
    global.fetch = vi.fn();
    // 22:30 del 2 de octubre en Argentina: en UTC ya es el 3.
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-10-03T01:30:00Z'));
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  /** El show de esta noche no pasó: pedir que se evalúe a las 22 es un error. */
  it('no pide evaluar el show de esta noche, aunque en UTC ya sea mañana', async () => {
    global.fetch.mockReturnValueOnce(respuesta({
      shows: [show({ id: 1, ciclo: 'Esta noche', fecha: '2026-10-02' }), show({ id: 2, ciclo: 'Anoche', fecha: '2026-10-01' })],
      ciclos: [],
    }));

    renderConProviders(<Shows />, { auth: crearAuth({ token: 'tok', user: usuarioDePrueba() }) });

    const estaNoche = (await screen.findByText('Esta noche')).closest('li');
    const anoche = screen.getByText('Anoche').closest('li');

    expect(estaNoche).not.toHaveTextContent('falta evaluar');
    expect(anoche).toHaveTextContent('falta evaluar');
  });
});
