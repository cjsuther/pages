import React from 'react';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { screen, fireEvent, within } from '@testing-library/react';
import { renderConProviders } from '../helpers/render';
import { AccionDeEvento, LinkDelEvento } from '../../src/components/BotonEntradas';
import TarjetaEvento from '../../src/components/TarjetaEvento';
import ModernTemplate from '../../src/components/templates/ModernTemplate';
import AfichesTemplate from '../../src/components/templates/AfichesTemplate';
import CardsTemplate from '../../src/components/templates/CardsTemplate';
import MinimalTemplate from '../../src/components/templates/MinimalTemplate';
import CondensedTemplate from '../../src/components/templates/CondensedTemplate';
import { trackEvent } from '../../src/utils/analytics';

vi.mock('../../src/utils/analytics', () => ({
  trackEvent: { event: vi.fn(), clickLink: vi.fn() },
}));

/**
 * La acción directa en la tarjeta de un evento: comprar, ir al link o ver el
 * estado, sin tener que entrar al detalle.
 */

const CON_VENTA = {
  activo: true,
  es_gratis: false,
  precio: 1500,
  moneda: 'ARS',
  disponibles: 50,
  max_por_compra: 6,
  agotado: false,
};

const EVENTO = { id: 100, text: 'Fiesta de fin de año', url: '', entradas: null };

function montar(evento) {
  return renderConProviders(<AccionDeEvento evento={{ ...EVENTO, ...evento }} color="#000000" />);
}

beforeEach(() => {
  vi.clearAllMocks();
});

describe('AccionDeEvento', () => {
  describe('vende por Rezonar', () => {
    it('ofrece comprar con un botón de verdad', () => {
      montar({ entradas: CON_VENTA });

      const boton = screen.getByRole('button', { name: /COMPRAR ENTRADAS/ });

      expect(boton).toHaveAttribute('type', 'button');
      boton.focus();
      expect(boton).toHaveFocus();
    });

    it('abre el mismo selector de compra que el detalle', () => {
      montar({ entradas: CON_VENTA });

      fireEvent.click(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ }));

      expect(screen.getByLabelText('NOMBRE Y APELLIDO')).toBeInTheDocument();
    });

    it('una reserva sin costo invita a reservar', () => {
      montar({ entradas: { ...CON_VENTA, es_gratis: true, precio: 0 } });

      expect(screen.getByRole('button', { name: /RESERVAR LUGAR/ })).toBeInTheDocument();
    });

    /** La venta interna tapa al link, igual que en el detalle. */
    it('no muestra además el link cargado', () => {
      montar({ entradas: CON_VENTA, url: 'https://afuera.example' });

      expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('mide la apertura del selector con su origen', () => {
      montar({ entradas: CON_VENTA });

      fireEvent.click(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ }));

      expect(trackEvent.event).toHaveBeenCalledWith('abrir_compra_entradas', { event_id: 100, origen: 'tarjeta' });
    });

    it('avisa cuando quedan pocas', () => {
      montar({ entradas: { ...CON_VENTA, disponibles: 2 } });

      expect(screen.getByText('Quedan 2 entradas')).toBeInTheDocument();
    });
  });

  describe('link externo', () => {
    it('abre el link en otra pestaña con el texto cargado', () => {
      montar({ url: 'https://ticketera.example/show', url_text: 'Entradas en Ticketera' });

      const link = screen.getByRole('link', { name: 'Entradas en Ticketera' });

      expect(link).toHaveAttribute('href', 'https://ticketera.example/show');
      expect(link).toHaveAttribute('target', '_blank');
      expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    });

    it('sin texto cargado usa el mismo que el detalle', () => {
      montar({ url: 'https://ticketera.example/show', url_text: null });

      expect(screen.getByRole('link', { name: 'Más información' })).toBeInTheDocument();
    });

    it('mide el click igual que en el detalle', () => {
      montar({ url: 'https://ticketera.example/show', url_text: 'Entradas' });

      fireEvent.click(screen.getByRole('link', { name: 'Entradas' }));

      expect(trackEvent.clickLink).toHaveBeenCalledWith('https://ticketera.example/show', 'Entradas');
      expect(trackEvent.event).toHaveBeenCalledWith('abrir_link_evento', { event_id: 100, origen: 'tarjeta' });
    });

    it('con la venta desactivada vuelve a ofrecer el link', () => {
      montar({ entradas: { ...CON_VENTA, activo: false }, url: 'https://ticketera.example/show' });

      expect(screen.getByRole('link')).toHaveAttribute('href', 'https://ticketera.example/show');
    });

    it.each([
      ['javascript:alert(1)'],
      ['www.sin-protocolo.com'],
      ['#'],
    ])('no ofrece un link que no es http(s): %s', (url) => {
      const { container } = montar({ url });

      expect(container).toBeEmptyDOMElement();
    });
  });

  describe('estado sin acción', () => {
    it('agotado lo dice y no deja comprar ni ir al link', () => {
      montar({ entradas: { ...CON_VENTA, agotado: true, disponibles: 0 }, url: 'https://afuera.example' });

      expect(screen.getByText('Agotado')).toBeInTheDocument();
      expect(screen.queryByRole('button')).not.toBeInTheDocument();
      expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('finalizado lo dice y no deja comprar', () => {
      montar({ entradas: CON_VENTA, event_due: 1 });

      expect(screen.getByText('Finalizado')).toBeInTheDocument();
      expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('sin venta ni link no ocupa lugar', () => {
      const { container } = montar({});

      expect(container).toBeEmptyDOMElement();
    });
  });

  describe('adentro de una tarjeta que abre el detalle', () => {
    it('ni el botón ni el selector abren la tarjeta', () => {
      const abrirDetalle = vi.fn();

      renderConProviders(
        <div onClick={abrirDetalle} onKeyDown={abrirDetalle}>
          <AccionDeEvento evento={{ ...EVENTO, entradas: CON_VENTA }} />
        </div>
      );

      fireEvent.click(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ }));
      fireEvent.change(screen.getByLabelText('NOMBRE Y APELLIDO'), { target: { value: 'Ana' } });
      fireEvent.keyDown(screen.getByLabelText('NOMBRE Y APELLIDO'), { key: ' ' });
      fireEvent.click(screen.getByLabelText('NOMBRE Y APELLIDO'));

      expect(abrirDetalle).not.toHaveBeenCalled();
    });
  });
});

describe('LinkDelEvento en el detalle', () => {
  it('mide el click con origen detalle', () => {
    renderConProviders(<LinkDelEvento evento={{ id: 7, url: 'https://x.example', url_text: 'Ir' }} />);

    fireEvent.click(screen.getByRole('link', { name: 'Ir' }));

    expect(trackEvent.event).toHaveBeenCalledWith('abrir_link_evento', { event_id: 7, origen: 'detalle' });
  });
});

describe('TarjetaEvento (home y buscador)', () => {
  function tarjeta(evento) {
    return renderConProviders(<TarjetaEvento evento={{ ...EVENTO, ...evento }} />);
  }

  it('el resto de la tarjeta sigue llevando al detalle', () => {
    tarjeta({ entradas: CON_VENTA });

    expect(screen.getByRole('link', { name: /Fiesta de fin de año/ })).toHaveAttribute('href', '/evento/100');
  });

  /** Un botón adentro de un link no es HTML válido ni se lee bien. */
  it('el botón de compra no queda adentro del link al detalle', () => {
    tarjeta({ entradas: CON_VENTA });

    const detalle = screen.getByRole('link', { name: /Fiesta de fin de año/ });

    expect(within(detalle).queryByRole('button')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ })).toBeInTheDocument();
  });

  it('vende por Rezonar: abre el selector sin pasar por el detalle', () => {
    tarjeta({ entradas: CON_VENTA });

    fireEvent.click(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ }));

    expect(screen.getByLabelText('NOMBRE Y APELLIDO')).toBeInTheDocument();
  });

  it('link externo: ofrece el link', () => {
    tarjeta({ url: 'https://ticketera.example', url_text: 'Comprar en Ticketera' });

    expect(screen.getByRole('link', { name: 'Comprar en Ticketera' })).toHaveAttribute('target', '_blank');
  });

  it('agotado: muestra el estado', () => {
    tarjeta({ entradas: { ...CON_VENTA, agotado: true, disponibles: 0 } });

    expect(screen.getByText('Agotado')).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  it('sin nada: sólo el link al detalle', () => {
    tarjeta({});

    expect(screen.getAllByRole('link')).toHaveLength(1);
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });
});

describe('tarjeta de evento en la página pública', () => {
  const pagina = (link) => ({
    id: 1,
    title: 'La Sala',
    url_slug: 'la-sala',
    background_color: '#ffffff',
    text_color: '#111111',
    primary_color: '#3b82f6',
    groups: [{ id: 20, title: 'Agenda', type: 'eventos', collaborated_events: [], links: [link] }],
  });
  const link = (overrides = {}) => ({
    id: 200, text: 'Mi Evento', url: '', event_date: '2030-01-01', event_time: '21:00', ...overrides,
  });

  it.each([
    ['MinimalTemplate', MinimalTemplate],
    ['ModernTemplate', ModernTemplate],
    ['CardsTemplate', CardsTemplate],
    ['CondensedTemplate', CondensedTemplate],
    ['AfichesTemplate', AfichesTemplate],
  ])('%s: comprar desde la tarjeta no abre el detalle', (nombre, Plantilla) => {
    renderConProviders(<Plantilla page={pagina(link({ entradas: CON_VENTA }))} />);

    fireEvent.click(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ }));

    expect(screen.getByLabelText('NOMBRE Y APELLIDO')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { level: 2, name: 'Mi Evento' })).not.toBeInTheDocument();
  });

  it('tocar el resto de la tarjeta sigue abriendo el detalle', () => {
    renderConProviders(<ModernTemplate page={pagina(link({ entradas: CON_VENTA }))} />);

    fireEvent.click(screen.getByText('Mi Evento'));

    expect(screen.getByRole('heading', { level: 2, name: 'Mi Evento' })).toBeInTheDocument();
  });

  it('el link de la tarjeta abre afuera sin abrir el detalle', () => {
    renderConProviders(<ModernTemplate page={pagina(link({ url: 'https://ticketera.example', url_text: 'Entradas' }))} />);

    const enlace = screen.getByRole('link', { name: 'Entradas' });
    // jsdom no navega: alcanza con que el click no llegue a la tarjeta.
    enlace.addEventListener('click', (e) => e.preventDefault());
    fireEvent.click(enlace);

    expect(enlace).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.queryByRole('heading', { level: 2, name: 'Mi Evento' })).not.toBeInTheDocument();
  });
});

/**
 * En una fila de tarjetas con textos de distinto largo, la acción de todas
 * queda a la misma altura, pegada abajo: la grilla estira las tarjetas, la
 * tarjeta es una columna que ocupa toda la celda, el contenido crece y la
 * acción se empuja al fondo. jsdom no calcula el layout, así que se mira que
 * cada pieza tenga su clase.
 */
describe('la acción queda pegada al fondo de la tarjeta', () => {
  function esperarAlineada(accion, { grilla = true } = {}) {
    const tarjeta = accion.parentElement;

    expect(accion).toHaveClass('mt-auto');
    expect(tarjeta).toHaveClass('flex', 'flex-col', 'h-full');
    // El contenido es el hermano anterior que crece (el enlace directo de
    // las plantillas va en absoluto y no cuenta).
    const contenido = [...tarjeta.children].filter((hijo) => hijo !== accion && hijo.classList.contains('flex-1'));
    expect(contenido).toHaveLength(1);
    if (grilla) {
      expect(tarjeta.parentElement).toHaveClass('grid', 'items-stretch');
    }
  }

  const accionDe = (boton) => boton.closest('.mt-auto');

  describe('TarjetaEvento', () => {
    const enGrilla = (...eventos) => renderConProviders(
      <div className="grid items-stretch sm:grid-cols-2">
        {eventos.map((evento) => <TarjetaEvento key={evento.id} evento={{ ...EVENTO, ...evento }} />)}
      </div>,
    );

    it('con botón de compra', () => {
      enGrilla({ entradas: CON_VENTA });

      esperarAlineada(accionDe(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ })));
    });

    it('con el link del evento', () => {
      enGrilla({ url: 'https://ticketera.example', url_text: 'Entradas' });

      esperarAlineada(accionDe(screen.getByRole('link', { name: 'Entradas' })));
    });

    it('con la franja de agotado', () => {
      enGrilla({ entradas: { ...CON_VENTA, agotado: true, disponibles: 0 } });

      esperarAlineada(accionDe(screen.getByText('Agotado')));
    });

    it('sin acción la tarjeta igual ocupa la celda y el detalle crece', () => {
      const { container } = enGrilla({ id: 1, text: 'Un título bastante más largo que el otro, en dos renglones' }, { id: 2 });

      const tarjetas = [...container.firstChild.children];
      expect(tarjetas).toHaveLength(2);
      tarjetas.forEach((tarjeta) => {
        expect(tarjeta).toHaveClass('flex', 'flex-col', 'h-full');
        expect(tarjeta.children).toHaveLength(1);
        expect(tarjeta.firstChild).toHaveClass('flex-1');
      });
    });
  });

  describe('páginas públicas', () => {
    const pagina = (links) => ({
      id: 1,
      title: 'La Sala',
      url_slug: 'la-sala',
      background_color: '#ffffff',
      text_color: '#111111',
      primary_color: '#3b82f6',
      groups: [{ id: 20, title: 'Agenda', type: 'eventos', collaborated_events: [], links }],
    });
    const evento = (overrides) => ({ text: 'Mi Evento', url: '', event_date: '2030-01-01', event_time: '21:00', ...overrides });

    // La de píldoras es una lista de filas, no una grilla: no hay tarjetas
    // vecinas con las que alinear, y la acción va centrada en la fila.
    it.each([
      ['MinimalTemplate', MinimalTemplate],
      ['ModernTemplate', ModernTemplate],
      ['CardsTemplate', CardsTemplate],
      ['AfichesTemplate', AfichesTemplate],
    ])('%s: botón, link y finalizado al fondo; sin acción no se rompe', (nombre, Plantilla) => {
      renderConProviders(<Plantilla page={pagina([
        evento({ id: 1, text: 'Un título larguísimo que ocupa varios renglones en la tarjeta', entradas: CON_VENTA }),
        evento({ id: 2, url: 'https://ticketera.example', url_text: 'Entradas' }),
        evento({ id: 3, event_due: 1 }),
        evento({ id: 4, text: 'Sin acción' }),
      ])} />);

      esperarAlineada(accionDe(screen.getByRole('button', { name: /COMPRAR ENTRADAS/ })));
      esperarAlineada(accionDe(screen.getByRole('link', { name: 'Entradas' })));
      esperarAlineada(accionDe(screen.getByText('Finalizado')));

      const sinAccion = screen.getByRole('heading', { level: 3, name: 'Sin acción' }).closest('.h-full');
      expect(sinAccion).toHaveClass('flex', 'flex-col');
      expect(sinAccion.querySelector('.mt-auto')).toBeNull();
      expect(sinAccion.querySelector('.flex-1')).toContainElement(screen.getByRole('heading', { level: 3, name: 'Sin acción' }));
    });
  });
});
