import React from 'react';
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { screen, within, fireEvent } from '@testing-library/react';
import MinimalTemplate from '../../../src/components/templates/MinimalTemplate';
import ModernTemplate from '../../../src/components/templates/ModernTemplate';
import CardsTemplate from '../../../src/components/templates/CardsTemplate';
import CondensedTemplate from '../../../src/components/templates/CondensedTemplate';
import AfichesTemplate from '../../../src/components/templates/AfichesTemplate';
import { renderConProviders } from '../../helpers/render';
import { ANCHO_COLUMNA } from '../../../src/utils/plantillas';
import { alrededor } from '../../../src/utils/colores';

/**
 * Las cuatro plantillas son intercambiables: reciben la misma página y deben
 * cumplir el mismo contrato. Lo que cambia es la estética, no los datos que
 * muestran, así que estas comprobaciones corren contra todas.
 */
const PLANTILLAS = [
  ['MinimalTemplate', MinimalTemplate],
  ['ModernTemplate', ModernTemplate],
  ['CardsTemplate', CardsTemplate],
  ['CondensedTemplate', CondensedTemplate],
  ['AfichesTemplate', AfichesTemplate],
];

const pagina = (overrides = {}) => ({
  id: 5,
  title: 'Mi Página',
  description: 'Una descripción',
  url_slug: 'mi-pagina',
  profile_image: null,
  background_image: null,
  background_color: '#ffffff',
  text_color: '#000000',
  primary_color: '#3b82f6',
  follower_count: 7,
  groups: [],
  ...overrides,
});

const grupoDeLinks = (links) => ({
  id: 10,
  title: 'Mis Links',
  type: 'links',
  links,
});

const link = (overrides = {}) => ({
  id: 100,
  url: 'https://ejemplo.com',
  text: 'Un link',
  description: null,
  image_url: null,
  ...overrides,
});

/** La caja donde vive el contenido: es la que lleva el fondo de la página. */
const caja = (container) => container.querySelector(`[class*="${ANCHO_COLUMNA}"]`);

/**
 * La capa que pinta la imagen de fondo. Se reconoce por ser la única que lleva
 * la imagen en su style: el color y el borde van en la caja.
 */
const fondo = (container) => container.querySelector('[style*="background-image"]');

/** Busca un enlace por su destino, sin depender de cómo se maquete el texto. */
/**
 * El modal del detalle de un evento. La tarjeta también ofrece comprar o ir
 * al link, así que lo que es del detalle se busca adentro del modal.
 */
const enElDetalle = (titulo = 'Mi Evento') =>
  within(screen.getByRole('heading', { level: 2, name: titulo }).closest('.fixed'));

const porHref = (href) =>
  screen.getAllByRole('link').find((a) => a.getAttribute('href') === href);

const evento = (overrides = {}) => ({
  id: 200,
  text: 'Mi Evento',
  url: 'https://entradas.com',
  description: 'Descripción del evento',
  image_url: null,
  event_date: '2026-12-01',
  event_time: '20:00:00',
  event_address: 'Av. Corrientes 1234',
  event_maps_url: 'https://maps.google.com/x',
  collaborators: [],
  ...overrides,
});

describe.each(PLANTILLAS)('%s', (nombre, Plantilla) => {
  beforeEach(() => {
    window.gtag = vi.fn();
  });

  // Las páginas se ven siempre en formato mobile, también en una pantalla
  // grande: por el teléfono entra casi todo el mundo, y así una página no se
  // ve de dos maneras distintas.
  // Los productos digitales se ven en las cinco (#19) igual que los eventos de
  // cada una, con el precio en lugar de la fecha (#26). Se pasa de uno a otro
  // sólo en el detalle.
  describe('productos digitales', () => {
    const producto = (overrides = {}) => ({
      id: 400,
      text: 'Guía secreta',
      description: 'Todo lo que hay que saber',
      image_url: 'https://img/guia.jpg',
      precio: 2500,
      archivo_nombre: 'guia.pdf',
      archivo_bytes: 2 * 1024 * 1024,
      ...overrides,
    });

    const conProductos = (productos) => pagina({
      groups: [
        { id: 40, title: 'Tienda', type: 'productos', links: productos },
        grupoDeLinks([link()]),
      ],
    });

    const varios = () => [producto(), producto({ id: 401, text: 'Mapa' }), producto({ id: 402, text: 'Pack', precio: 0 })];

    /** Una página con un evento y un producto, para comparar cómo se ven. */
    const conEventoYProducto = (overrides = {}) => pagina({
      groups: [
        { id: 20, title: 'Agenda', type: 'eventos', links: [evento({ image_url: 'https://img/evento.jpg' })], collaborated_events: [] },
        { id: 40, title: 'Tienda', type: 'productos', links: [producto()] },
      ],
      ...overrides,
    });

    const tarjetaDe = (nombre) => screen.getByRole('button', { name: nombre });
    // En las plantillas de grilla la imagen va dentro del contenido, que crece
    // para dejar la acción abajo; en la de píldoras es hija de la fila.
    const tarjetaDelEvento = () => {
      const imagen = screen.getByAltText('Mi Evento');
      return imagen.closest('.h-full') ?? imagen.parentElement;
    };
    const elDetalle = () => screen.getAllByRole('dialog').find((d) => d.getAttribute('aria-label'));

    it('muestra el grupo con la imagen, el título y el precio de cada producto', () => {
      renderConProviders(<Plantilla page={conProductos(varios())} />);

      expect(screen.getByText('Tienda')).toBeInTheDocument();
      const tarjeta = tarjetaDe('Guía secreta');
      expect(within(tarjeta).getByAltText('Guía secreta')).toHaveAttribute('src', 'https://img/guia.jpg');
      expect(within(tarjeta).getByText('Guía secreta')).toBeInTheDocument();
      expect(within(tarjeta).getByText('$ 2.500')).toBeInTheDocument();
      expect(within(tarjetaDe('Pack')).getByText('Gratis')).toBeInTheDocument();
      expect(screen.getByText('Mis Links')).toBeInTheDocument();
    });

    it('no es un carrusel: se ven todos a la vez y sin flechas', () => {
      renderConProviders(<Plantilla page={conProductos(varios())} />);

      expect(tarjetaDe('Guía secreta')).toBeInTheDocument();
      expect(tarjetaDe('Mapa')).toBeInTheDocument();
      expect(tarjetaDe('Pack')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Producto siguiente' })).not.toBeInTheDocument();
      expect(screen.queryByRole('region')).not.toBeInTheDocument();
    });

    it('la grilla y la tarjeta son las de los eventos de la plantilla', () => {
      renderConProviders(<Plantilla page={conEventoYProducto()} />);

      const delEvento = tarjetaDelEvento();
      const delProducto = tarjetaDe('Guía secreta');

      expect(delProducto.className).toBe(delEvento.className);
      expect(delProducto.getAttribute('style')).toBe(delEvento.getAttribute('style'));
      expect(delProducto.parentElement.className).toBe(delEvento.parentElement.className);
      expect(within(delProducto).getByRole('img').className).toBe(screen.getByAltText('Mi Evento').className);
      expect(within(delProducto).getByText('Guía secreta').className).toBe(screen.getByText('Mi Evento').className);
    });

    it('la descripción queda para el detalle', () => {
      renderConProviders(<Plantilla page={conProductos([producto()])} />);

      expect(within(tarjetaDe('Guía secreta')).queryByText('Todo lo que hay que saber')).not.toBeInTheDocument();
    });

    // Eventos y productos se comparten igual (#51).
    describe('enlace directo', () => {
      const enlaceDe = (tarjeta) => within(tarjeta).getByRole('link', { name: 'Ver enlace directo' });

      it('todos lo llevan, a /producto/:id: digitales y físicos, pagos y gratis', () => {
        renderConProviders(
          <Plantilla
            page={conProductos([
              producto(),
              producto({ id: 401, text: 'Mapa', precio: 0 }),
              producto({ id: 402, text: 'Remera', tipo: 'fisico', archivo_nombre: null, costo_envio: 0 }),
              producto({ id: 403, text: 'Taza', tipo: 'fisico', archivo_nombre: null, precio: 0 }),
            ])}
          />
        );

        const origen = window.location.origin;
        expect(enlaceDe(tarjetaDe('Guía secreta'))).toHaveAttribute('href', `${origen}/producto/400`);
        expect(enlaceDe(tarjetaDe('Mapa'))).toHaveAttribute('href', `${origen}/producto/401`);
        expect(enlaceDe(tarjetaDe('Remera'))).toHaveAttribute('href', `${origen}/producto/402`);
        expect(enlaceDe(tarjetaDe('Taza'))).toHaveAttribute('href', `${origen}/producto/403`);
      });

      it('es el mismo botón que el de los eventos, en el mismo lugar', () => {
        renderConProviders(<Plantilla page={conEventoYProducto()} />);

        const delEvento = enlaceDe(tarjetaDelEvento());
        const delProducto = enlaceDe(tarjetaDe('Guía secreta'));

        expect(delProducto.className).toBe(delEvento.className);
        expect(delProducto.getAttribute('style')).toBe(delEvento.getAttribute('style'));
        expect(delProducto.innerHTML).toBe(delEvento.innerHTML);
      });

      it('tocarlo no abre el detalle', () => {
        renderConProviders(<Plantilla page={conProductos([producto()])} />);

        fireEvent.click(enlaceDe(tarjetaDe('Guía secreta')));

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      });

      it('Enter o Espacio sobre él no abren el detalle', () => {
        renderConProviders(<Plantilla page={conProductos([producto()])} />);
        const enlace = enlaceDe(tarjetaDe('Guía secreta'));

        fireEvent.keyDown(enlace, { key: 'Enter' });
        fireEvent.keyDown(enlace, { key: ' ' });

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      });
    });

    it('la tarjeta sale de la paleta de la página', () => {
      renderConProviders(<Plantilla page={{ ...conProductos([producto()]), card_color: '#00ff00' }} />);

      expect(tarjetaDe('Guía secreta').getAttribute('style')).toContain('rgb(0, 255, 0)');
    });

    it('tocar un producto abre su detalle, y desde ahí se pasa al siguiente', () => {
      renderConProviders(<Plantilla page={conProductos(varios())} />);

      fireEvent.click(tarjetaDe('Mapa'));

      expect(elDetalle()).toHaveAttribute('aria-label', 'Mapa');
      const segundo = within(elDetalle()).getByRole('group', { name: '2 de 3' });
      expect(within(segundo).getByText('Todo lo que hay que saber')).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Ver producto 2 de 3' })).toHaveAttribute('aria-current', 'true');

      fireEvent.click(screen.getByRole('button', { name: 'Producto siguiente' }));
      expect(elDetalle()).toHaveAttribute('aria-label', 'Pack');

      fireEvent.keyDown(document, { key: 'ArrowLeft' });
      fireEvent.keyDown(document, { key: 'ArrowLeft' });
      expect(elDetalle()).toHaveAttribute('aria-label', 'Guía secreta');

      fireEvent.keyDown(document, { key: 'Escape' });
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    it('la tarjeta se abre con el teclado', () => {
      renderConProviders(<Plantilla page={conProductos([producto()])} />);
      const tarjeta = tarjetaDe('Guía secreta');

      expect(tarjeta).toHaveAttribute('tabindex', '0');
      fireEvent.keyDown(tarjeta, { key: 'Enter' });

      expect(elDetalle()).toHaveAttribute('aria-label', 'Guía secreta');
    });

    it('el detalle tiene el marco del detalle de un evento', () => {
      const { unmount } = renderConProviders(<Plantilla page={conEventoYProducto()} />);
      fireEvent.click(tarjetaDelEvento());
      const cajaDelEvento = screen.getByRole('heading', { level: 2, name: 'Mi Evento' }).parentElement;
      const delEvento = {
        caja: cajaDelEvento.className,
        estilo: cajaDelEvento.getAttribute('style'),
        fondo: cajaDelEvento.parentElement.parentElement.className,
      };
      unmount();

      renderConProviders(<Plantilla page={conEventoYProducto()} />);
      fireEvent.click(tarjetaDe('Guía secreta'));
      const cajaDelProducto = elDetalle().firstElementChild;

      expect(cajaDelProducto.className).toBe(delEvento.caja);
      expect(cajaDelProducto.getAttribute('style')).toBe(delEvento.estilo);
      expect(elDetalle().parentElement.className).toBe(delEvento.fondo);
    });

    it('con un solo producto, el detalle no tiene flechas ni puntos', () => {
      renderConProviders(<Plantilla page={conProductos([producto()])} />);

      fireEvent.click(tarjetaDe('Guía secreta'));

      expect(elDetalle()).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Producto siguiente' })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /Ver producto/ })).not.toBeInTheDocument();
    });

    it('el botón de la tarjeta abre el formulario de compra sin pasar por el detalle', () => {
      renderConProviders(<Plantilla page={conProductos(varios())} />);

      fireEvent.click(within(tarjetaDe('Mapa')).getByRole('button', { name: 'Comprar' }));

      expect(screen.getAllByRole('dialog')).toHaveLength(1);
      expect(screen.getByText(/Mapa · \$ 2\.500/)).toBeInTheDocument();
      expect(screen.getByLabelText('NOMBRE Y APELLIDO')).toBeInTheDocument();
      expect(screen.getByLabelText('EMAIL')).toBeInTheDocument();
      expect(screen.getByLabelText('TELÉFONO (OPCIONAL)')).toBeInTheDocument();
    });

    it('uno gratis se descarga gratis, desde la tarjeta y desde el detalle', () => {
      renderConProviders(<Plantilla page={conProductos([producto({ precio: 0 })])} />);

      expect(within(tarjetaDe('Guía secreta')).getByRole('button', { name: 'Descargar gratis' })).toBeInTheDocument();

      fireEvent.click(tarjetaDe('Guía secreta'));
      fireEvent.click(within(elDetalle()).getByRole('button', { name: 'Descargar gratis' }));

      expect(screen.getByText('PEDIR EL LINK')).toBeInTheDocument();
    });

    it('un grupo de productos vacío no rompe', () => {
      expect(() => renderConProviders(<Plantilla page={conProductos([])} />)).not.toThrow();
    });
  });

  describe('formato mobile', () => {
    it('la columna no se ensancha en una pantalla grande', () => {
      const { container } = renderConProviders(<Plantilla page={pagina()} />);

      expect(container.querySelector(`[class*="${ANCHO_COLUMNA}"]`)).not.toBeNull();
    });

    // Los prefijos md: de Tailwind miran la ventana, no el contenedor: dentro
    // de una columna angosta seguirían partiendo el contenido en dos.
    it('no parte el contenido en columnas según el ancho de la ventana', () => {
      const { container } = renderConProviders(
        <Plantilla
          page={pagina({
            groups: [
              grupoDeLinks([link(), link({ id: 101 })]),
              { id: 30, title: 'Fotos', type: 'galeria', links: [{ id: 3, text: 'Foto', image_url: 'https://img/1.jpg' }] },
            ],
          })}
        />
      );

      const conMd = [...container.querySelectorAll('[class*="md:grid-cols"], [class*="md:col-span"]')];
      expect(conMd.map((n) => n.className)).toEqual([]);
    });
  });

  // El módulo de colores parte de que nada tiene color propio: todo sale del
  // fondo y la tipografía que eligió la página. Un blanco clavado en el código
  // dejó una página oscura ilegible —texto blanco sobre un velo blanco—, así
  // que esto se comprueba en las cuatro.
  /**
   * Los saltos de línea se escriben en una caja de texto, así que la persona
   * espera verlos. Se perdían: el navegador colapsa los saltos salvo que se le
   * pida lo contrario, y el texto salía todo de corrido.
   *
   * Sólo donde se lee entera. En una grilla de tarjetas la descripción es un
   * adelanto recortado, y respetar saltos arbitrarios ahí deja la grilla
   * despareja.
   */
  describe('los saltos de línea de las descripciones', () => {
    const conSaltos = 'Primera línea\nSegunda línea\nTercera';

    it('la descripción de la página los respeta', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({ description: conSaltos })} />
      );

      const parrafo = [...container.querySelectorAll('p')]
        .find((p) => p.textContent === conSaltos);
      expect(parrafo.className).toContain('whitespace-pre-line');
    });

    /**
     * Condensado queda afuera a propósito: ahí la bajada de un link es una
     * línea recortada, no una lectura.
     */
    it('la bajada de un link también, donde se muestra entera', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({
          groups: [grupoDeLinks([link({ description: conSaltos })])],
        })} />
      );

      const texto = [...container.querySelectorAll('div, p')]
        .filter((e) => e.textContent === conSaltos);

      if (nombre === 'CondensedTemplate') {
        expect(texto.every((e) => e.className.includes('truncate'))).toBe(true);
        return;
      }

      expect(texto.some((e) => e.className.includes('whitespace-pre-line'))).toBe(true);
    });
  });

  describe('imagen de fondo', () => {
    const oscura = () => pagina({
      background_image: 'https://img/fondo.png',
      background_color: '#070708',
      text_color: '#ffffff',
    });

    // La imagen va tal cual en las cuatro. Condensado le ponía encima un velo
    // del 95%: clavado en blanco volvía ilegible cualquier página de
    // tipografía clara, y atado a la paleta teñía la imagen del color de
    // fondo. Un gradiente acá adentro es cualquiera de esos dos errores.
    it('muestra la imagen de fondo sin velo encima', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      expect(fondo(container).style.backgroundImage).toBe('url("https://img/fondo.png")');
    });

    it('sin imagen no hay capa de fondo', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({ background_image: null })} />
      );

      expect(fondo(container)).toBeNull();
    });

    /**
     * Acá está el bug del iPhone.
     *
     * `background-attachment: fixed` no existe en iOS: WebKit lo pinta como si
     * fuera `scroll` y la imagen se va con el contenido. Y en iOS todos los
     * navegadores son WebKit, también Chrome, así que se veía igual de mal en
     * los dos. Quedarse quieto se pide con `sticky`, que sí anda.
     */
    it('la imagen se queda quieta sin usar background-attachment', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      const capa = fondo(container);
      expect(capa.style.backgroundAttachment).toBe('');
      expect(capa.className).toContain('sticky');
    });

    /** Detrás del contenido: es un fondo, no una tapa. */
    it('la capa del fondo queda detrás del contenido', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      expect(fondo(container).parentElement.style.zIndex).toBe('-1');
    });

    /**
     * La capa vive dentro de la caja, que es la que la recorta: si se colgara
     * del contenedor de afuera, la imagen se derramaría por la pantalla entera
     * en una computadora, que es justo lo que se había arreglado.
     */
    it('la capa del fondo vive dentro del recuadro', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      expect(caja(container).contains(fondo(container))).toBe(true);
    });

    /**
     * Y la caja la recorta con `clip`, no con `hidden`: `hidden` la convierte
     * en un contenedor de scroll y entonces el `sticky` de la capa se pega a
     * una caja que no scrollea, o sea que no se pega a nada.
     */
    it('el recuadro recorta con clip para no romper el sticky', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      expect(caja(container).className).toContain('overflow-clip');
      expect(caja(container).className).not.toContain('overflow-hidden');
    });

    // El fondo es de la caja, no de la pantalla: en una computadora, si no,
    // la imagen se derrama por todo el ancho y el recuadro deja de leerse
    // como tal.
    it('no pinta la pantalla con la imagen, sólo la caja', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      expect(container.firstElementChild.style.backgroundImage).toBe('');
    });

    // El alrededor lleva otro tono del mismo fondo, para que el recuadro se
    // vea apoyado sobre algo y no como un borde suelto en el aire. Sólo se ve
    // cuando sobra ancho: en un teléfono el recuadro ocupa toda la pantalla.
    it('alrededor del recuadro va otro tono del fondo', () => {
      const { container } = renderConProviders(<Plantilla page={oscura()} />);

      expect(container.firstElementChild)
        .toHaveStyle({ backgroundColor: alrededor('#070708', '#ffffff') });
    });

    it('el fondo de la página se conserva dentro del recuadro', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({ background_color: '#070708' })} />
      );

      expect(caja(container)).toHaveStyle({ backgroundColor: '#070708' });
    });

    it('el recuadro y lo que lo rodea no son el mismo color', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({ background_color: '#070708', text_color: '#ffffff' })} />
      );

      const fueraCaja = container.firstElementChild.style.backgroundColor;
      const dentroCaja = caja(container).style.backgroundColor;
      expect(fueraCaja).not.toBe(dentroCaja);
    });
  });

  // El mismo control tiene que pintar lo mismo en las cinco. Antes no: el
  // acento era el marco de cada ficha en una plantilla y no se veía nunca en
  // otra, así que cambiarlo daba resultados incomparables.
  describe('colores por rol', () => {
    const ACENTO = '#ff8800';
    const conGrupo = (extra = {}) => pagina({
      primary_color: ACENTO,
      groups: [grupoDeLinks([link()])],
      ...extra,
    });

    const pintadoCon = (container, rgb) =>
      [...container.querySelectorAll('[style]')]
        .filter((n) => (n.getAttribute('style') || '').includes(rgb));

    it('el acento se ve en el cuerpo de la página', () => {
      const { container } = renderConProviders(<Plantilla page={conGrupo()} />);

      expect(pintadoCon(container, 'rgb(255, 136, 0)').length).toBeGreaterThan(0);
    });

    // El color de tarjetas tiene que llegar a las cinco. En dos no llegaba:
    // Minimal y Modern dibujaban sus bloques sin relleno, así que elegirlo no
    // hacía nada ahí.
    it('el color de tarjetas pinta las tarjetas', () => {
      const { container } = renderConProviders(
        <Plantilla page={conGrupo({ card_color: '#00ff00' })} />
      );

      expect(pintadoCon(container, 'rgb(0, 255, 0)').length).toBeGreaterThan(0);
    });

    it('los títulos usan el color de títulos cuando se eligió', () => {
      const { container } = renderConProviders(
        <Plantilla page={conGrupo({ title_color: '#00ff00' })} />
      );

      expect(pintadoCon(container, 'rgb(0, 255, 0)').length).toBeGreaterThan(0);
    });

    // Vacío se comporta como antes de ser configurable: una página que nunca
    // lo tocó no cambia de aspecto.
    it('sin color de títulos elegido manda el color del texto', () => {
      const { container } = renderConProviders(
        <Plantilla page={conGrupo({ text_color: '#123456' })} />
      );

      expect(pintadoCon(container, 'rgb(18, 52, 86)').length).toBeGreaterThan(0);
    });
  });

  describe('cabecera', () => {
    it('muestra el título de la página', () => {
      renderConProviders(<Plantilla page={pagina()} />);

      expect(screen.getByText('Mi Página')).toBeInTheDocument();
    });

    it('muestra la descripción', () => {
      renderConProviders(<Plantilla page={pagina()} />);

      expect(screen.getByText('Una descripción')).toBeInTheDocument();
    });

    it('funciona sin descripción', () => {
      expect(() =>
        renderConProviders(<Plantilla page={pagina({ description: null })} />)
      ).not.toThrow();
    });

    it('muestra la imagen de perfil si la hay', () => {
      renderConProviders(
        <Plantilla page={pagina({ profile_image: 'https://img/perfil.png' })} />
      );

      const imagenes = screen.getAllByRole('img');
      expect(imagenes.some((i) => i.getAttribute('src') === 'https://img/perfil.png')).toBe(true);
    });

    it('muestra el contador de seguidores', () => {
      renderConProviders(<Plantilla page={pagina({ follower_count: 7 })} />);

      expect(screen.getByText(/7 seguidores/)).toBeInTheDocument();
    });

    it('muestra cero seguidores si no vienen', () => {
      renderConProviders(<Plantilla page={pagina({ follower_count: undefined })} />);

      expect(screen.getByText(/0 seguidores/)).toBeInTheDocument();
    });
  });

  describe('sin contenido', () => {
    it('no rompe con groups vacío', () => {
      expect(() => renderConProviders(<Plantilla page={pagina({ groups: [] })} />)).not.toThrow();
    });

    it('no rompe si groups viene sin definir', () => {
      expect(() => renderConProviders(<Plantilla page={pagina({ groups: undefined })} />)).not.toThrow();
    });

    it('no rompe con un grupo sin links', () => {
      expect(() =>
        renderConProviders(
          <Plantilla page={pagina({ groups: [{ id: 1, title: 'Vacío', type: 'links' }] })} />
        )
      ).not.toThrow();
    });
  });

  describe('grupos de links', () => {
    it('muestra el título del grupo', () => {
      renderConProviders(
        <Plantilla page={pagina({ groups: [grupoDeLinks([link()])] })} />
      );

      expect(screen.getByText('Mis Links')).toBeInTheDocument();
    });

    it('muestra cada link con su texto y su URL', () => {
      renderConProviders(
        <Plantilla
          page={pagina({
            groups: [grupoDeLinks([
              link({ id: 1, text: 'Instagram', url: 'https://instagram.com/yo' }),
              link({ id: 2, text: 'Spotify', url: 'https://spotify.com/yo' }),
            ])],
          })}
        />
      );

      // Cada plantilla maqueta el texto distinto (con flechas, iconos o spans
      // anidados), así que se busca por destino y se comprueba el contenido.
      expect(porHref('https://instagram.com/yo')).toHaveTextContent('Instagram');
      expect(porHref('https://spotify.com/yo')).toHaveTextContent('Spotify');
    });

    it('los links salen en una pestaña nueva y sin filtrar el referrer', () => {
      renderConProviders(
        <Plantilla page={pagina({ groups: [grupoDeLinks([link({ url: 'https://instagram.com/yo' })])] })} />
      );

      const enlace = porHref('https://instagram.com/yo');
      expect(enlace).toHaveAttribute('target', '_blank');
      expect(enlace).toHaveAttribute('rel', expect.stringContaining('noopener'));
    });
  });

  describe('grupos de eventos', () => {
    const conEventos = (links, colaborados = []) =>
      pagina({
        groups: [{ id: 20, title: 'Agenda', type: 'eventos', links, collaborated_events: colaborados }],
      });

    it('muestra el nombre del evento', () => {
      renderConProviders(<Plantilla page={conEventos([evento()])} />);

      expect(screen.getByText('Mi Evento')).toBeInTheDocument();
    });

    it('muestra varios eventos', () => {
      renderConProviders(
        <Plantilla
          page={conEventos([
            evento({ id: 1, text: 'Primero', event_date: '2026-01-01' }),
            evento({ id: 2, text: 'Segundo', event_date: '2026-02-01' }),
          ])}
        />
      );

      expect(screen.getByText('Primero')).toBeInTheDocument();
      expect(screen.getByText('Segundo')).toBeInTheDocument();
    });

    it('incluye los eventos colaborados junto a los propios', () => {
      renderConProviders(
        <Plantilla
          page={conEventos(
            [evento({ id: 1, text: 'Propio' })],
            [evento({ id: 2, text: 'Colaborado', is_collaborated: true, source_page_slug: 'otra', source_page_title: 'Otra' })]
          )}
        />
      );

      expect(screen.getByText('Propio')).toBeInTheDocument();
      expect(screen.getByText('Colaborado')).toBeInTheDocument();
    });

    // Los colaboradores ("Organiza:" y "Colabora:") son del detalle: en el
    // listado de todos los eventos, la tarjeta no los muestra.
    describe('colaboradores', () => {
      const conColaboradores = () =>
        conEventos(
          [evento({
            id: 1,
            text: 'Propio',
            collaborators: [{ page_id: 7, page_slug: 'socia', page_title: 'Página Socia', page_image: 'https://img/socia.jpg' }],
          })],
          [evento({
            id: 2,
            text: 'Colaborado',
            is_collaborated: true,
            source_page_slug: 'organizadora',
            source_page_title: 'La Organizadora',
            source_page_image: 'https://img/org.jpg',
          })]
        );

      it('la tarjeta del listado no los muestra', () => {
        renderConProviders(<Plantilla page={conColaboradores()} />);

        expect(screen.getByText('Propio')).toBeInTheDocument();
        expect(screen.getByText('Colaborado')).toBeInTheDocument();
        expect(screen.queryByText('Colabora:')).not.toBeInTheDocument();
        expect(screen.queryByText('Organiza:')).not.toBeInTheDocument();
        expect(screen.queryByText('Página Socia')).not.toBeInTheDocument();
        expect(screen.queryByText('La Organizadora')).not.toBeInTheDocument();
        expect(screen.queryByAltText('Página Socia')).not.toBeInTheDocument();
        expect(screen.queryByAltText('La Organizadora')).not.toBeInTheDocument();
      });

      it('el detalle del evento propio muestra con quién colabora', () => {
        renderConProviders(<Plantilla page={conColaboradores()} />);
        fireEvent.click(screen.getByText('Propio'));

        const detalle = within(screen.getByRole('heading', { level: 2, name: 'Propio' }).closest('.fixed'));
        expect(detalle.getByText('Colabora:')).toBeInTheDocument();
        expect(detalle.getByRole('link', { name: /Página Socia/ })).toHaveAttribute('href', '/socia');
      });

      it('el detalle del evento colaborado muestra quién organiza', () => {
        renderConProviders(<Plantilla page={conColaboradores()} />);
        fireEvent.click(screen.getByText('Colaborado'));

        const detalle = within(screen.getByRole('heading', { level: 2, name: 'Colaborado' }).closest('.fixed'));
        expect(detalle.getByText('Organiza:')).toBeInTheDocument();
        expect(detalle.getByRole('link', { name: /La Organizadora/ })).toHaveAttribute('href', '/organizadora');
      });
    });

    it('no rompe si no hay eventos colaborados', () => {
      expect(() =>
        renderConProviders(
          <Plantilla page={pagina({ groups: [{ id: 20, title: 'Agenda', type: 'eventos', links: [evento()] }] })} />
        )
      ).not.toThrow();
    });

    it('ofrece el enlace directo al evento', () => {
      renderConProviders(<Plantilla page={conEventos([evento({ id: 200 })])} />);

      const directos = screen.getAllByRole('link').filter(
        (a) => a.getAttribute('href') === '/evento/200'
      );
      expect(directos.length).toBeGreaterThan(0);
    });
  });

  describe('grupos de galería', () => {
    const conGaleria = (links) =>
      pagina({ groups: [{ id: 30, title: 'Fotos', type: 'galeria', links }] });

    it('muestra las imágenes', () => {
      renderConProviders(
        <Plantilla
          page={conGaleria([
            { id: 1, text: 'Foto uno', image_url: 'https://img/1.jpg' },
            { id: 2, text: 'Foto dos', image_url: 'https://img/2.jpg' },
          ])}
        />
      );

      expect(screen.getByAltText('Foto uno')).toHaveAttribute('src', 'https://img/1.jpg');
      expect(screen.getByAltText('Foto dos')).toHaveAttribute('src', 'https://img/2.jpg');
    });

    it('no rompe con una galería vacía', () => {
      expect(() => renderConProviders(<Plantilla page={conGaleria([])} />)).not.toThrow();
    });

    // Una galería también puede tener videos de YouTube y contenido de
    // Instagram. En la grilla van como imagen quieta: doce reproductores
    // cargando a la vez harían inusable la página.
    describe('videos y contenido de Instagram', () => {
      const VIDEO = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
      const POST = 'https://www.instagram.com/p/CxAbC123_-x/';

      it('un video usa su propia miniatura sin que haya que subirla', () => {
        renderConProviders(
          <Plantilla page={conGaleria([{ id: 1, text: 'Mi video', embed_url: VIDEO }])} />
        );

        expect(screen.getByAltText('Mi video'))
          .toHaveAttribute('src', 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg');
      });

      it('la portada que subió el usuario le gana a la del servicio', () => {
        renderConProviders(
          <Plantilla
            page={conGaleria([
              { id: 1, text: 'Mi video', embed_url: VIDEO, image_url: 'https://img/propia.jpg' },
            ])}
          />
        );

        expect(screen.getByAltText('Mi video')).toHaveAttribute('src', 'https://img/propia.jpg');
      });

      it('la grilla no carga ningún reproductor', () => {
        const { container } = renderConProviders(
          <Plantilla page={conGaleria([{ id: 1, text: 'Mi video', embed_url: VIDEO }])} />
        );

        expect(container.querySelector('iframe')).toBeNull();
      });

      it('al abrir el video se reproduce ahí mismo', () => {
        const { container } = renderConProviders(
          <Plantilla page={conGaleria([{ id: 1, text: 'Mi video', embed_url: VIDEO }])} />
        );

        fireEvent.click(screen.getByAltText('Mi video'));

        const marco = container.querySelector('iframe');
        expect(marco).toHaveAttribute('src', expect.stringContaining('youtube-nocookie.com/embed/dQw4w9WgXcQ'));
      });

      it('al abrir un contenido de Instagram se ve el post', () => {
        const { container } = renderConProviders(
          <Plantilla
            page={conGaleria([
              { id: 1, text: 'Mi post', embed_url: POST, image_url: 'https://img/portada.jpg' },
            ])}
          />
        );

        fireEvent.click(screen.getByAltText('Mi post'));

        expect(container.querySelector('iframe'))
          .toHaveAttribute('src', 'https://www.instagram.com/p/CxAbC123_-x/embed');
      });

      // Instagram no publica miniaturas sin API. En vez de dejar un recuadro
      // con el logo, que no dice nada de lo que hay adentro, lo dibuja el
      // propio Instagram.
      it('un contenido de Instagram sin portada se muestra en la grilla', () => {
        const { container } = renderConProviders(
          <Plantilla page={conGaleria([{ id: 1, text: 'Mi post', embed_url: POST }])} />
        );

        expect(container.querySelector('iframe'))
          .toHaveAttribute('src', 'https://www.instagram.com/p/CxAbC123_-x/embed');
      });

      // Doce celdas son doce iframes: sin esto, una galería larga cargaría
      // todos de golpe al abrir la página.
      it('el contenido de la grilla se carga recién cuando se va a ver', () => {
        const { container } = renderConProviders(
          <Plantilla page={conGaleria([{ id: 1, text: 'Mi post', embed_url: POST }])} />
        );

        expect(container.querySelector('iframe')).toHaveAttribute('loading', 'lazy');
      });

      // El iframe se come los clicks: si no se los dejara pasar, el item sería
      // el único de la galería que no se puede abrir.
      it('un contenido de Instagram sin portada igual se puede abrir', () => {
        const { container } = renderConProviders(
          <Plantilla page={conGaleria([{ id: 1, text: 'Mi post', embed_url: POST }])} />
        );

        expect(container.querySelector('iframe').style.pointerEvents).toBe('none');

        fireEvent.click(screen.getByText('Contenido de Instagram'));

        // Abierto, el mismo contenido pero ya sin recortar por la celda.
        expect(container.querySelectorAll('iframe').length).toBe(2);
      });

      it('con portada la grilla sigue sin cargar nada de Instagram', () => {
        const { container } = renderConProviders(
          <Plantilla
            page={conGaleria([
              { id: 1, text: 'Mi post', embed_url: POST, image_url: 'https://img/portada.jpg' },
            ])}
          />
        );

        expect(container.querySelector('iframe')).toBeNull();
      });
    });
  });

  // "Gratis" o "Desde $X" en la tarjeta de cada evento (#32), sin tener que
  // abrirlo, y en el detalle sin repetir el precio del botón de compra.
  describe('precio de referencia', () => {
    const conPrecio = (precio, entradas = null, otros = {}) =>
      pagina({
        groups: [{
          id: 20, title: 'Agenda', type: 'eventos', collaborated_events: [],
          links: [evento({ precio_referencia: precio, entradas, ...otros })],
        }],
      });

    const abrir = () => fireEvent.click(screen.getByText('Mi Evento'));

    const conVenta = {
      activo: true, es_gratis: false, precio: 1500, moneda: 'ARS',
      disponibles: 50, max_por_compra: 6, agotado: false,
    };

    /** El cero es la afirmación de que el evento es gratis, no falta de dato. */
    it('la tarjeta de un evento en cero dice gratis', () => {
      renderConProviders(<Plantilla page={conPrecio(0)} />);

      expect(screen.getByText('Gratis')).toBeInTheDocument();
    });

    it('la tarjeta dice desde cuánto sale', () => {
      renderConProviders(<Plantilla page={conPrecio(25000)} />);

      expect(screen.getByText(/Desde.*25\.000/)).toBeInTheDocument();
    });

    it('el detalle también lo dice', () => {
      renderConProviders(<Plantilla page={conPrecio(25000)} />);
      abrir();

      expect(screen.getAllByText(/Desde.*25\.000/)).toHaveLength(2);
    });

    /** Inventar "Gratis" cuando no se sabe el precio sería mentir. */
    it('sin dato no anuncia nada, ni en la tarjeta ni en el detalle', () => {
      renderConProviders(<Plantilla page={conPrecio(null, null, { precio_desde: null })} />);

      expect(screen.queryByText('Gratis')).not.toBeInTheDocument();
      abrir();

      expect(screen.queryByText('Gratis')).not.toBeInTheDocument();
      expect(screen.queryByText(/Desde/)).not.toBeInTheDocument();
    });

    /** En la tarjeta se ve siempre, también cuando el precio sale de la venta. */
    it('la tarjeta de un evento que vende por acá muestra el precio de la venta', () => {
      renderConProviders(<Plantilla page={conPrecio(1500, conVenta, { precio_desde: 25000 })} />);

      expect(screen.getByText(/Desde.*1\.500/)).toBeInTheDocument();
      expect(screen.queryByText(/25\.000/)).not.toBeInTheDocument();
    });

    /** Dos veces el mismo precio en el detalle, uno arriba del botón, sobra. */
    it('en el detalle no repite el precio que ya dice el botón de compra', () => {
      renderConProviders(<Plantilla page={conPrecio(1500, conVenta)} />);
      abrir();

      expect(screen.getAllByText(/Desde.*1\.500/)).toHaveLength(1);
      expect(enElDetalle().getByRole('button', { name: /COMPRAR ENTRADAS/ })).toBeInTheDocument();
    });

    /** "Desde $X" al lado de "Agotado" invita a pensar que todavía hay. */
    it('un evento agotado no muestra precio', () => {
      renderConProviders(<Plantilla page={conPrecio(1500, { ...conVenta, agotado: true, disponibles: 0 })} />);

      expect(screen.queryByText(/Desde/)).not.toBeInTheDocument();
      abrir();

      expect(screen.queryByText(/Desde/)).not.toBeInTheDocument();
      expect(screen.getByText('AGOTADO')).toBeInTheDocument();
    });

    /** Un evento que no vino de la API pública arma el precio igual que ella. */
    it('sin precio_referencia usa el precio cargado', () => {
      renderConProviders(<Plantilla page={pagina({
        groups: [{ id: 20, title: 'Agenda', type: 'eventos', collaborated_events: [], links: [evento({ precio_desde: '0.00' })] }],
      })} />);

      expect(screen.getByText('Gratis')).toBeInTheDocument();
    });
  });

  describe('venta de entradas', () => {
    const conVenta = {
      activo: true, es_gratis: false, precio: 1500, moneda: 'ARS',
      disponibles: 50, max_por_compra: 6, agotado: false,
    };

    /** Página con un solo evento que además tiene un link cargado a mano. */
    const conEntradas = (entradas) =>
      pagina({
        groups: [{
          id: 20,
          title: 'Agenda',
          type: 'eventos',
          links: [evento({
            url: 'https://entradas-externas.test',
            url_text: 'Comprar afuera',
            entradas,
          })],
          collaborated_events: [],
        }],
      });

    /** Cada plantilla maqueta la tarjeta distinto, pero todas abren al click. */
    const abrirElEvento = () => fireEvent.click(screen.getByText('Mi Evento'));

    it('un evento sin venta muestra el link cargado a mano', () => {
      renderConProviders(<Plantilla page={conEntradas(null)} />);
      abrirElEvento();

      expect(porHref('https://entradas-externas.test')).toBeTruthy();
    });

    it('con venta activa aparece el botón de compra', () => {
      renderConProviders(<Plantilla page={conEntradas(conVenta)} />);
      abrirElEvento();

      expect(enElDetalle().getByRole('button', { name: /COMPRAR ENTRADAS/ })).toBeInTheDocument();
    });

    /**
     * Es lo pedido explícitamente: la venta interna reemplaza al link, no
     * convive con él. Dos botones compitiendo confunden a quien va a comprar.
     */
    it('el botón de compra reemplaza al link, no se suma', () => {
      renderConProviders(<Plantilla page={conEntradas(conVenta)} />);
      abrirElEvento();

      expect(porHref('https://entradas-externas.test')).toBeUndefined();
      expect(screen.queryByText('Comprar afuera')).not.toBeInTheDocument();
    });

    it('una reserva sin costo invita a reservar', () => {
      renderConProviders(<Plantilla page={conEntradas({ ...conVenta, es_gratis: true, precio: 0 })} />);
      abrirElEvento();

      expect(enElDetalle().getByRole('button', { name: /RESERVAR LUGAR/ })).toBeInTheDocument();
    });

    it('agotado no deja comprar y tampoco devuelve el link', () => {
      renderConProviders(<Plantilla page={conEntradas({ ...conVenta, agotado: true, disponibles: 0 })} />);
      abrirElEvento();

      expect(screen.getByText('AGOTADO')).toBeInTheDocument();
      expect(porHref('https://entradas-externas.test')).toBeUndefined();
    });

    it('la venta desactivada devuelve el link', () => {
      renderConProviders(<Plantilla page={conEntradas({ ...conVenta, activo: false })} />);
      abrirElEvento();

      expect(porHref('https://entradas-externas.test')).toBeTruthy();
    });

    it('se abre el formulario de compra desde el detalle', () => {
      renderConProviders(<Plantilla page={conEntradas(conVenta)} />);
      abrirElEvento();

      fireEvent.click(enElDetalle().getByRole('button', { name: /COMPRAR ENTRADAS/ }));

      expect(screen.getByLabelText('NOMBRE Y APELLIDO')).toBeInTheDocument();
    });
  });

  describe('redes sociales', () => {
    it('no ocupa espacio si la página no cargó ninguna', () => {
      renderConProviders(<Plantilla page={pagina({ socials: [] })} />);

      expect(screen.queryByRole('link', { name: 'Instagram' })).not.toBeInTheDocument();
    });

    it('no rompe si la página ni siquiera trae el campo', () => {
      expect(() => renderConProviders(<Plantilla page={pagina()} />)).not.toThrow();
    });

    it('muestra un icono por cada red cargada', () => {
      renderConProviders(
        <Plantilla
          page={pagina({
            socials: [
              { red: 'instagram', url: 'https://instagram.com/yo' },
              { red: 'youtube', url: 'https://youtube.com/@yo' },
            ],
          })}
        />
      );

      expect(screen.getByRole('link', { name: 'Instagram' })).toHaveAttribute(
        'href',
        'https://instagram.com/yo'
      );
      expect(screen.getByRole('link', { name: 'YouTube' })).toBeInTheDocument();
    });

    it('sólo muestra las cargadas, no todo el catálogo', () => {
      renderConProviders(
        <Plantilla page={pagina({ socials: [{ red: 'instagram', url: 'https://instagram.com/yo' }] })} />
      );

      expect(screen.getByRole('link', { name: 'Instagram' })).toBeInTheDocument();
      expect(screen.queryByRole('link', { name: 'TikTok' })).not.toBeInTheDocument();
      expect(screen.queryByRole('link', { name: 'Facebook' })).not.toBeInTheDocument();
    });

    it('los iconos van arriba, antes del contenido', () => {
      renderConProviders(
        <Plantilla
          page={pagina({
            socials: [{ red: 'instagram', url: 'https://instagram.com/yo' }],
            groups: [grupoDeLinks([link({ url: 'https://un-link.test' })])],
          })}
        />
      );

      const iconoRed = screen.getByRole('link', { name: 'Instagram' });
      // Por destino, porque cada plantilla maqueta el texto del link distinto.
      const contenido = porHref('https://un-link.test');

      // compareDocumentPosition: 4 = el segundo va después del primero.
      expect(iconoRed.compareDocumentPosition(contenido) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });
  });

  describe('personalización', () => {
    it('aplica los colores de la página', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({ background_color: '#112233', text_color: '#ffeedd' })} />
      );

      // El fondo elegido vive en el recuadro; alrededor va otro tono.
      expect(caja(container).getAttribute('style')).toContain('rgb(17, 34, 51)');
    });

    it('aplica la imagen de fondo si la hay', () => {
      const { container } = renderConProviders(
        <Plantilla page={pagina({ background_image: 'https://img/fondo.jpg' })} />
      );

      expect(fondo(container).getAttribute('style')).toContain('https://img/fondo.jpg');
    });

    it('funciona sin colores definidos', () => {
      expect(() =>
        renderConProviders(
          <Plantilla page={pagina({ background_color: null, text_color: null, primary_color: null })} />
        )
      ).not.toThrow();
    });

    /**
     * Ninguna superficie se pinta de blanco: todas salen de la paleta.
     *
     * Antes se exigía menos —que la superficie blanca fijara su propio color de
     * texto— porque había varias clavadas y heredar el texto de una página
     * oscura las dejaba blanco sobre blanco. Ya no queda ninguna, así que se
     * puede pedir lo de fondo: que no aparezcan.
     *
     * Tailwind no corre en los tests, así que el fondo se reconoce por la
     * clase. Las traslúcidas (bg-opacity) quedan afuera: son capas sobre toda
     * la pantalla, no superficies de la página.
     */
    it('ninguna superficie se pinta de blanco', () => {
      const { container } = renderConProviders(
        <Plantilla
          page={pagina({
            background_color: '#030c1c',
            text_color: '#f7f7f7',
            socials: [{ red: 'instagram', url: 'https://instagram.com/yo' }],
            groups: [
              grupoDeLinks([link({ id: 1, text: 'Instagram', url: 'https://instagram.com/yo' })]),
              { id: 20, title: 'Agenda', type: 'eventos', links: [evento()], collaborated_events: [] },
              { id: 30, title: 'Fotos', type: 'galeria', links: [{ id: 3, text: 'Foto', image_url: 'https://img/1.jpg' }] },
            ],
          })}
        />
      );

      // El detalle del evento es una tarjeta blanca en las cuatro plantillas,
      // así que abrirlo garantiza que la comprobación no quede vacía.
      fireEvent.click(screen.getByText('Mi Evento'));

      const blancas = [...container.querySelectorAll('[class*="bg-white"]')].filter((el) => {
        const clases = el.getAttribute('class') || '';
        return /(^|\s)bg-white(\s|$)/.test(clases) && !clases.includes('bg-opacity');
      });

      expect(
        blancas.map((el) => el.getAttribute('class')),
        'quedó una superficie blanca clavada'
      ).toEqual([]);
    });
  });

  describe('el detalle del evento', () => {
    const conEvento = () =>
      pagina({
        background_color: '#000000',
        text_color: '#ffffff',
        primary_color: '#3b82f6',
        groups: [{ id: 20, title: 'Agenda', type: 'eventos', links: [evento()], collaborated_events: [] }],
      });

    const abrir = () => fireEvent.click(screen.getByText('Mi Evento'));

    /**
     * Estaba fijo en blanco con texto negro. Sobre una página oscura era un
     * recuadro ajeno, y el botón de compra —que se pinta con un color de la
     * paleta— podía quedar del mismo color que ese blanco y desaparecer.
     */
    it('sale de la paleta de la página y no de un blanco fijo', () => {
      const { container } = renderConProviders(<Plantilla page={conEvento()} />);
      abrir();

      // El modal es la capa fija que se superpone; adentro, el primer
      // elemento con estilo propio es el panel.
      const panel = container.querySelector('.fixed [style]');

      expect(panel.style.backgroundColor).not.toBe('rgb(255, 255, 255)');
      expect(panel.style.color).toBe('rgb(255, 255, 255)');
    });

    /**
     * El botón se pinta con el color de acento, no con el del texto: cuando
     * una plantilla le pasaba el color del texto, en una página de tipografía
     * blanca el botón quedaba blanco sobre blanco.
     */
    it('el botón de compra usa el color de acento', () => {
      const conVenta = {
        activo: true, es_gratis: false, precio: 1500, moneda: 'ARS',
        disponibles: 50, max_por_compra: 6, agotado: false,
      };

      renderConProviders(
        <Plantilla
          page={pagina({
            background_color: '#000000',
            text_color: '#ffffff',
            primary_color: '#3b82f6',
            groups: [{
              id: 20, title: 'Agenda', type: 'eventos', collaborated_events: [],
              links: [evento({ entradas: conVenta })],
            }],
          })}
        />
      );
      abrir();

      const boton = enElDetalle().getByRole('button', { name: /COMPRAR ENTRADAS/ });

      expect(boton.style.backgroundColor).toBe('rgb(59, 130, 246)');
      expect(boton.style.color).not.toBe(boton.style.backgroundColor);
    });

    // Como el detalle de un producto (#51).
    describe('compartir', () => {
      afterEach(() => {
        delete navigator.share;
        delete navigator.clipboard;
      });

      it('comparte el link propio del evento con su título', async () => {
        const share = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'share', { configurable: true, value: share });
        renderConProviders(<Plantilla page={conEvento()} />);
        abrir();

        fireEvent.click(screen.getByRole('button', { name: 'Compartir' }));

        await vi.waitFor(() => expect(share).toHaveBeenCalledWith({
          title: 'Mi Evento',
          url: `${window.location.origin}/evento/200`,
        }));
      });

      it('sin navigator.share copia el link y avisa "Link copiado"', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
        renderConProviders(<Plantilla page={conEvento()} />);
        abrir();

        fireEvent.click(screen.getByRole('button', { name: 'Compartir' }));

        expect(await screen.findByText('Link copiado')).toBeInTheDocument();
        expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/evento/200`);
      });
    });
  });

  describe('pie', () => {
    it('lleva la marca Rezonar al inicio', () => {
      renderConProviders(<Plantilla page={pagina()} />);

      const alInicio = screen.getAllByRole('link').filter((a) => a.getAttribute('href') === '/');
      expect(alInicio.length).toBeGreaterThan(0);
    });
  });
});
