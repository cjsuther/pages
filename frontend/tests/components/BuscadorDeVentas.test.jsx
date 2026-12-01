import React from 'react';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { screen, fireEvent, waitFor } from '@testing-library/react';
import { renderConProviders } from '../helpers/render';
import BuscadorDeVentas, { fechaLegible, vendidasLegibles, tieneVentas } from '../../src/components/BuscadorDeVentas';

const EVENTO = {
  id: 100,
  text: 'Corta la Semana',
  event_date: '2026-09-02',
  event_time: '21:00:00',
  event_address: 'Humboldt 1574',
  activo: true,
  capacidad: 80,
  precio: '5000.00',
  moneda: 'ARS',
  ordenes: 4,
  vendidas: 6,
  reservadas: 2,
  recaudado: 30000,
};

function respuestaDe(cuerpo, ok = true) {
  return Promise.resolve({ ok, status: ok ? 200 : 400, json: () => Promise.resolve(cuerpo) });
}

async function montar({ eventos = [EVENTO] } = {}) {
  global.fetch.mockReturnValue(respuestaDe({ eventos }));

  const vista = renderConProviders(
    <BuscadorDeVentas pageId={5} apiUrl="https://api.test/api" token="tok" />
  );

  await waitFor(() => expect(screen.queryByText('Buscando eventos…')).not.toBeInTheDocument());

  return vista;
}

/** La URL que pidió la última búsqueda. */
const ultimaUrl = () => global.fetch.mock.calls[global.fetch.mock.calls.length - 1][0];

describe('BuscadorDeVentas', () => {
  beforeEach(() => {
    global.fetch = vi.fn();
  });

  it('lista los eventos con entradas de la página', async () => {
    await montar();

    expect(screen.getByText('Corta la Semana')).toBeInTheDocument();
    expect(ultimaUrl()).toContain('page_id=5');
  });

  it('muestra cuánto lleva vendido cada evento', async () => {
    await montar();

    expect(screen.getByText(/6\/80 vendidas/)).toBeInTheDocument();
  });

  /**
   * Las reservadas todavía pueden caerse: sumadas a las pagadas darían un
   * número de ventas que no es.
   */
  it('cuenta las reservadas aparte de las vendidas', async () => {
    await montar();

    expect(screen.getByText(/2 reservadas/)).toBeInTheDocument();
  });

  it('busca por nombre', async () => {
    await montar();

    fireEvent.change(screen.getByLabelText('Buscar por nombre del evento'), {
      target: { value: 'Corta' },
    });

    await waitFor(() => expect(ultimaUrl()).toContain('q=Corta'));
  });

  it('busca por rango de fechas', async () => {
    await montar();

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '2026-09-01' } });

    await waitFor(() => expect(ultimaUrl()).toContain('desde=2026-09-01'));
  });

  /**
   * Escribir un nombre son varias teclas. Sin esperar, cada una es una
   * consulta y las respuestas pueden llegar desordenadas.
   */
  it('no consulta una vez por tecla', async () => {
    await montar();

    const campo = screen.getByLabelText('Buscar por nombre del evento');
    const antes = global.fetch.mock.calls.length;

    fireEvent.change(campo, { target: { value: 'C' } });
    fireEvent.change(campo, { target: { value: 'Co' } });
    fireEvent.change(campo, { target: { value: 'Cor' } });

    await waitFor(() => expect(ultimaUrl()).toContain('q=Cor'));

    expect(global.fetch.mock.calls.length).toBe(antes + 1);
  });

  it('avisa cuando la búsqueda no trae nada', async () => {
    await montar({ eventos: [] });

    // Arranca filtrando los próximos, así que el cartel apunta a los pasados.
    expect(screen.getByText(/No hay próximos shows con entradas/)).toBeInTheDocument();
  });

  it('distingue no tener eventos de que la búsqueda no encuentre', async () => {
    await montar({ eventos: [] });

    fireEvent.change(screen.getByLabelText('Buscar por nombre del evento'), {
      target: { value: 'zzz' },
    });

    await waitFor(() =>
      expect(screen.getByText(/Ningún evento con entradas coincide/)).toBeInTheDocument());
  });

  it('avisa si la búsqueda falla', async () => {
    global.fetch.mockReturnValue(respuestaDe({ error: 'No podés ver las ventas de esta página' }, false));

    renderConProviders(<BuscadorDeVentas pageId={5} apiUrl="https://api.test/api" token="tok" />);

    expect(await screen.findByText('No podés ver las ventas de esta página')).toBeInTheDocument();
  });

  it('al elegir un evento muestra sus ventas', async () => {
    await montar();

    fireEvent.click(screen.getByText('Corta la Semana'));

    // El panel de ventas pide las del evento elegido.
    await waitFor(() => expect(ultimaUrl()).toContain('ventas.php?link_id=100'));
  });

  it('desde las ventas de un evento se puede volver al listado', async () => {
    await montar();

    fireEvent.click(screen.getByText('Corta la Semana'));

    fireEvent.click(await screen.findByText('Volver a los eventos'));

    expect(screen.getByLabelText('Buscar por nombre del evento')).toBeInTheDocument();
  });
});

/**
 * Una API falsa con n eventos pasados, de a 50 como la de verdad. El 0 es el
 * más reciente; los pares vendieron.
 */
function apiConPasados(n) {
  const todos = Array.from({ length: n }, (_, i) => ({
    ...EVENTO,
    id: 1000 + i,
    text: `Pasado ${i}`,
    vendidas: i % 2 === 0 ? 2 : 0,
    reservadas: 0,
    recaudado: i % 2 === 0 ? 2000 : 0,
  }));

  global.fetch.mockImplementation((url) => {
    const q = new URL(url).searchParams;
    const pagina = Number(q.get('pagina') || 1);
    const lista = q.get('con_ventas') === '1' ? todos.filter((e) => e.vendidas > 0) : todos;
    const desde = (pagina - 1) * 50;
    const eventos = lista.slice(desde, desde + 50);

    return respuestaDe({
      estado: q.get('estado'),
      eventos,
      pagina,
      por_pagina: 50,
      total: lista.length,
      hay_mas: desde + eventos.length < lista.length,
    });
  });
}

async function montarPasados(n) {
  apiConPasados(n);

  renderConProviders(
    <BuscadorDeVentas pageId={5} apiUrl="https://api.test/api" token="tok" estadoInicial="vencidos" />
  );

  await screen.findByText('Pasado 0');
}

describe('BuscadorDeVentas con muchos eventos pasados', () => {
  beforeEach(() => {
    global.fetch = vi.fn();
  });

  it('ofrece Próximos, Pasados y Todos, y arranca en Próximos', async () => {
    await montar();

    expect(screen.getByRole('button', { name: 'Próximos' })).toHaveAttribute('aria-pressed', 'true');
    expect(ultimaUrl()).toContain('estado=vigentes');

    fireEvent.click(screen.getByRole('button', { name: 'Pasados' }));

    await waitFor(() => expect(ultimaUrl()).toContain('estado=vencidos'));
  });

  it('puede abrir directamente en los pasados', async () => {
    await montarPasados(3);

    expect(screen.getByRole('button', { name: 'Pasados' })).toHaveAttribute('aria-pressed', 'true');
    expect(ultimaUrl()).toContain('estado=vencidos');
  });

  it('trae de a tandas y dice cuántos hay', async () => {
    await montarPasados(150);

    expect(screen.getAllByText(/^Pasado \d+$/)).toHaveLength(50);
    expect(screen.getByText('Mostrando 50 de 150 eventos')).toBeInTheDocument();
    expect(ultimaUrl()).toContain('pagina=1');
  });

  it('con 150 pasados se llega al más viejo con "Ver más"', async () => {
    await montarPasados(150);

    fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
    await screen.findByText('Pasado 99');
    expect(ultimaUrl()).toContain('pagina=2');

    fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
    await screen.findByText('Pasado 149');
    expect(ultimaUrl()).toContain('pagina=3');

    expect(screen.getAllByText(/^Pasado \d+$/)).toHaveLength(150);
    expect(screen.queryByRole('button', { name: 'Ver más' })).not.toBeInTheDocument();
    expect(screen.getByText('150 eventos')).toBeInTheDocument();
  });

  it('desde el más viejo se entra a sus ventas', async () => {
    await montarPasados(150);

    fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
    await screen.findByText('Pasado 99');
    fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
    fireEvent.click(await screen.findByText('Pasado 148'));

    await waitFor(() => expect(ultimaUrl()).toContain('ventas.php?link_id=1148'));
  });

  it('"Sólo con ventas" deja los que vendieron', async () => {
    await montarPasados(150);

    fireEvent.click(screen.getByLabelText('Sólo con ventas'));

    await waitFor(() => expect(ultimaUrl()).toContain('con_ventas=1'));
    await screen.findByText('Mostrando 50 de 75 eventos');
    expect(screen.queryByText('Pasado 1')).not.toBeInTheDocument();
  });

  it('marca los que no vendieron', async () => {
    await montarPasados(2);

    expect(screen.getByText('Sin ventas')).toBeInTheDocument();
    expect(screen.getByText(/2\/80 vendidas/)).toBeInTheDocument();
  });

  it('cambiar el filtro vuelve a la primera tanda', async () => {
    await montarPasados(150);

    fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
    await screen.findByText('Pasado 99');

    fireEvent.change(screen.getByLabelText('Buscar por nombre del evento'), { target: { value: 'Pasado' } });

    await waitFor(() => expect(ultimaUrl()).toContain('q=Pasado'));
    expect(ultimaUrl()).toContain('pagina=1');
    await waitFor(() => expect(screen.getAllByText(/^Pasado \d+$/)).toHaveLength(50));
  });
});

describe('tieneVentas', () => {
  it('una compra devuelta entera cuenta: se cobró', () => {
    expect(tieneVentas({ vendidas: 0, reservadas: 0, recaudado: 1000 })).toBe(true);
  });

  it('sin entradas ni plata no vendió', () => {
    expect(tieneVentas({ vendidas: 0, reservadas: 0, recaudado: 0 })).toBe(false);
  });
});

describe('fechaLegible', () => {
  /**
   * `new Date('2026-09-02')` se interpreta como UTC y en Argentina muestra el
   * día anterior: el 2 se veía como 1.
   */
  it('no corre el día por la zona horaria', () => {
    expect(fechaLegible({ event_date: '2026-09-02' })).toBe('02/09/2026');
  });

  it('agrega la hora si está', () => {
    expect(fechaLegible({ event_date: '2026-09-02', event_time: '21:00:00' })).toBe('02/09/2026, 21:00');
  });

  it('sin fecha no inventa nada', () => {
    expect(fechaLegible({})).toBe('Sin fecha');
  });
});

describe('vendidasLegibles', () => {
  it('muestra el cupo cuando lo hay', () => {
    expect(vendidasLegibles({ vendidas: 6, capacidad: 80, reservadas: 0 })).toBe('6/80 vendidas');
  });

  it('sin cupo muestra sólo lo vendido', () => {
    expect(vendidasLegibles({ vendidas: 6, capacidad: 0, reservadas: 0 })).toBe('6 vendidas');
  });

  it('nombra las reservadas aparte', () => {
    expect(vendidasLegibles({ vendidas: 6, capacidad: 80, reservadas: 2 }))
      .toBe('6/80 vendidas · 2 reservadas');
  });
});

/** Un evento que se borró después de vender: sin link, con su registro. */
const ELIMINADO = {
  id: null,
  record_id: 40,
  eliminado: true,
  text: 'Noche Borrada',
  event_date: '2026-08-20',
  event_time: '21:00:00',
  event_address: '',
  activo: false,
  capacidad: 0,
  ordenes: 2,
  vendidas: 3,
  reservadas: 0,
  recaudado: 45000,
};

describe('BuscadorDeVentas con eventos eliminados', () => {
  beforeEach(() => {
    global.fetch = vi.fn();
  });

  it('ofrece una solapa de Eliminados que los pide a la API', async () => {
    await montar();

    fireEvent.click(screen.getByRole('button', { name: 'Eliminados' }));

    await waitFor(() => expect(ultimaUrl()).toContain('estado=eliminados'));
  });

  it('marca el evento eliminado y muestra sus totales como los demás', async () => {
    await montar({ eventos: [EVENTO, ELIMINADO] });

    expect(screen.getByText('Noche Borrada')).toBeInTheDocument();
    expect(screen.getAllByText('Evento eliminado')).toHaveLength(1);
    expect(screen.getByText('3 vendidas')).toBeInTheDocument();
    expect(screen.getByText(/45\.000/)).toBeInTheDocument();
  });

  it('"Sólo con ventas" también vale en Eliminados', async () => {
    await montar();

    fireEvent.click(screen.getByRole('button', { name: 'Eliminados' }));
    fireEvent.click(screen.getByLabelText('Sólo con ventas'));

    await waitFor(() => {
      expect(ultimaUrl()).toContain('estado=eliminados');
      expect(ultimaUrl()).toContain('con_ventas=1');
    });
  });

  it('al elegir un evento eliminado pide sus ventas por el registro, no por el link', async () => {
    await montar({ eventos: [ELIMINADO] });

    fireEvent.click(screen.getByText('Noche Borrada'));

    await waitFor(() => expect(ultimaUrl()).toContain('ventas.php?record_id=40'));
    expect(ultimaUrl()).not.toContain('link_id');
    expect(screen.getByText('Evento eliminado')).toBeInTheDocument();
  });

  it('dice que no hay eliminados con ventas cuando la lista viene vacía', async () => {
    await montar();
    global.fetch.mockReturnValue(respuestaDe({ eventos: [] }));

    fireEvent.click(screen.getByRole('button', { name: 'Eliminados' }));

    expect(await screen.findByText('No hay eventos eliminados con ventas.')).toBeInTheDocument();
  });
});
