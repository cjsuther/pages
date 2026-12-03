import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { screen, fireEvent, waitFor } from '@testing-library/react';
import ItemEditor from '../../src/pages/ItemEditor';
import { renderConProviders, crearAuth, usuarioDePrueba } from '../helpers/render';
import { mockFetch, cuerpoDe, llamadaA } from '../helpers/api';
import { recorteFalso, responderRecorte } from '../helpers/recorte.jsx';
import { exportarRecorte } from '../../src/utils/recorte';

vi.mock('react-easy-crop', () => import('../helpers/recorte.jsx'));
vi.mock('../../src/utils/recorte', async (original) =>
  (await import('../helpers/recorte.jsx')).utilsDeRecorteFalsos(original));

/**
 * Edición de un item en pantalla completa: campos según el tipo de grupo,
 * imagen, dirección de Google Maps y colaboradores.
 *
 * Antes esto era un modal dentro de PageEditor; los tests venían de
 * PageEditor.modales.test.jsx y PageEditor.flujos.test.jsx.
 */

const autenticado = () => crearAuth({ token: 'tok-123', user: usuarioDePrueba() });

const link = (overrides = {}) => ({
  id: 100,
  url: 'https://ejemplo.com',
  url_text: null,
  text: 'Un link',
  description: null,
  image_url: null,
  position: 0,
  collaborations: [],
  ...overrides,
});

const grupo = (overrides = {}) => ({
  id: 10,
  title: 'Mis Links',
  type: 'links',
  position: 0,
  links: [],
  collaborated_events: [],
  ...overrides,
});

const pagina = (overrides = {}) => ({
  id: 5,
  user_id: 9,
  title: 'Mi Página',
  url_slug: 'mi-pagina',
  groups: [],
  ...overrides,
});

/** Página con un solo grupo y un solo item, que es el que se edita. */
const conItem = (overrides = {}, tipo = 'links', idGrupo = 10) =>
  pagina({ groups: [grupo({ id: idGrupo, type: tipo, links: [link({ id: 100, ...overrides })] })] });

function mockearApi({ page = conItem(), results = [], entradas = null, invitacion = { collaboration_id: 40 }, esPlataforma = false, invitados = null, duplicar = { link: link() } } = {}) {
  return mockFetch({
    'links/duplicar.php': duplicar,
    'pages/detail.php': { page, es_plataforma: esPlataforma },
    ...(invitados ? { 'entradas/invitados.php': invitados } : {}),
    'links/detail.php': { link: link() },
    'collaborations/index.php': invitacion,
    'collaborations/detail.php': { message: 'ok' },
    'public/search.php': { results },
    'upload/image.php': { url: 'https://img/subida.png' },
    'entradas/evento.php': { entradas, cobros: { configurado: false }, ocupadas: 0, comision: 0 },
  });
}

async function render(datos = {}, linkId = 100) {
  const mock = mockearApi(datos);
  const resultado = renderConProviders(<ItemEditor />, {
    auth: autenticado(),
    route: `/page/5/item/${linkId}`,
    path: '/page/:id/item/:linkId',
    rutasExtra: [editorDePrueba],
  });
  await screen.findByRole('button', { name: 'Guardar' });
  return { ...resultado, ...mock };
}

function archivo({ nombre = 'foto.jpg', tipo = 'image/jpeg', bytes = 1024 } = {}) {
  const f = new File(['x'], nombre, { type: tipo });
  Object.defineProperty(f, 'size', { value: bytes });
  return f;
}

/** Sustituto del editor de páginas, para ver a dónde vuelve el item. */
const editorDePrueba = { path: '/page/:id', element: <p>Editor de la página</p> };

const put = (llamadas, fragmento) =>
  llamadas.find((l) => l.url.includes(fragmento) && l.options.method === 'PUT');

describe('ItemEditor', () => {
  beforeEach(() => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    window.confirm = vi.fn(() => true);
    window.alert = vi.fn();
  });

  afterEach(() => {
    vi.restoreAllMocks();
    delete global.fetch;
  });

  // ========================================================== carga

  describe('carga del item', () => {
    it('muestra los datos del item y de dónde viene', async () => {
      await render({ page: conItem({ text: 'Instagram' }) });

      expect(screen.getByDisplayValue('Instagram')).toBeInTheDocument();
      expect(screen.getByRole('heading', { name: 'Editar link' })).toBeInTheDocument();
      expect(screen.getByText(/Mi Página · Mis Links/)).toBeInTheDocument();
    });

    it('el título dice qué se está editando según el tipo de grupo', async () => {
      await render({ page: conItem({ event_latitude: '-34.6', event_longitude: '-58.4' }, 'eventos') });

      expect(screen.getByRole('heading', { name: 'Editar evento' })).toBeInTheDocument();
    });

    it('ofrece volver al editor si el item no existe', async () => {
      mockearApi({ page: conItem() });
      renderConProviders(<ItemEditor />, {
        auth: autenticado(),
        route: '/page/5/item/999',
        path: '/page/:id/item/:linkId',
        rutasExtra: [editorDePrueba],
      });

      const volver = await screen.findByRole('link', { name: 'Volver al editor' });
      expect(volver).toHaveAttribute('href', '/page/5?s=contenido');
    });

    it('el link de volver apunta a la solapa de contenido', async () => {
      await render();

      expect(screen.getByRole('link', { name: '← Volver al editor' }))
        .toHaveAttribute('href', '/page/5?s=contenido');
    });
  });

  // ========================================================= guardar

  describe('guardar', () => {
    it('guarda los cambios del item', async () => {
      const { llamadas } = await render({ page: conItem({ text: 'Instagram' }) });

      fireEvent.change(screen.getByDisplayValue('Instagram'), {
        target: { value: 'Instagram editado' },
      });
      fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));

      await waitFor(() => {
        const editado = put(llamadas, 'links/detail.php');
        expect(editado.url).toContain('id=100');
        expect(cuerpoDe(editado)).toMatchObject({ text: 'Instagram editado' });
      });
      // Guardar devuelve al editor, sin dejar la pantalla del item abierta.
      expect(await screen.findByText('Editor de la página')).toBeInTheDocument();
    });

    it('sube una imagen nueva y la guarda', async () => {
      const { llamadas } = await render();

      fireEvent.change(document.querySelector('input[type="file"]'), {
        target: { files: [archivo()] },
      });
      const dialogo = await responderRecorte('Usar recorte');
      expect(dialogo).toHaveAccessibleName('Recortá la imagen del link');

      await waitFor(() => {
        expect(llamadaA(llamadas, 'upload/image.php')).not.toBeNull();
      });

      fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'links/detail.php')))
          .toMatchObject({ image_url: 'https://img/subida.png' });
      });
    });

    /**
     * WhatsApp no muestra vistas previas de más de ~600 KB: el afiche de un
     * evento se frena antes de subirlo (#6).
     */
    describe('imagen de un evento', () => {
      const evento = () => ({
        page: conItem({ text: 'Mi Evento', event_latitude: '-34.6', event_longitude: '-58.4' }, 'eventos'),
      });

      it('un afiche de 2,1 MB se recorta en 4:5 y se achica hasta entrar', async () => {
        const recortada = recorteFalso({ nombre: 'afiche.jpg', bytes: 450 * 1024 });
        exportarRecorte.mockResolvedValueOnce(recortada);
        const { llamadas } = await render(evento());

        fireEvent.change(document.querySelector('input[type="file"]'), {
          target: { files: [archivo({ nombre: 'afiche.png', tipo: 'image/png', bytes: 2202009 })] },
        });
        await screen.findByRole('dialog', { name: 'Recortá el afiche del evento' });
        expect(screen.getByTestId('recortador')).toHaveAttribute('data-aspecto', String(4 / 5));
        await responderRecorte('Usar recorte');

        await waitFor(() => {
          expect(llamadaA(llamadas, 'upload/image.php')).not.toBeNull();
        });
        expect(llamadaA(llamadas, 'upload/image.php').options.body.get('image')).toBe(recortada);
        expect(exportarRecorte).toHaveBeenCalledWith(
          expect.anything(),
          expect.anything(),
          expect.objectContaining({ maxBytes: 600 * 1024 })
        );
        expect(window.alert).not.toHaveBeenCalled();
      });

      it('avisa y no sube si aun así pasa los 600 KB', async () => {
        exportarRecorte.mockResolvedValueOnce(recorteFalso({ bytes: 2202009 }));
        const { llamadas } = await render(evento());

        fireEvent.change(document.querySelector('input[type="file"]'), {
          target: { files: [archivo({ nombre: 'afiche.png', tipo: 'image/png', bytes: 2202009 })] },
        });
        await responderRecorte('Usar sin recortar');

        await waitFor(() => {
          expect(window.alert).toHaveBeenCalledWith(
            'La imagen pesa 2,1 MB; para eventos el máximo es 600 KB'
          );
        });
        expect(llamadaA(llamadas, 'upload/image.php')).toBeNull();
      });

      it('sube una de 600 KB sin recortar avisándole a la API que es de un evento', async () => {
        const { llamadas } = await render(evento());

        fireEvent.change(document.querySelector('input[type="file"]'), {
          target: { files: [archivo({ bytes: 600 * 1024 })] },
        });
        await responderRecorte('Usar sin recortar');

        await waitFor(() => {
          expect(llamadaA(llamadas, 'upload/image.php')).not.toBeNull();
        });
        expect(llamadaA(llamadas, 'upload/image.php').options.body.get('destino')).toBe('evento');
        expect(window.alert).not.toHaveBeenCalled();
      });

      it('una imagen de 1 MB en un item que no es evento se sigue subiendo', async () => {
        const { llamadas } = await render();

        fireEvent.change(document.querySelector('input[type="file"]'), {
          target: { files: [archivo({ bytes: 1024 * 1024 })] },
        });
        await responderRecorte('Usar sin recortar');

        await waitFor(() => {
          expect(llamadaA(llamadas, 'upload/image.php')).not.toBeNull();
        });
        expect(llamadaA(llamadas, 'upload/image.php').options.body.get('destino')).toBeNull();
      });
    });

    /**
     * El link de un evento y su texto viven en la solapa ENTRADAS: en un evento
     * son cómo se consiguen las entradas, y esa decisión está entera ahí.
     */
    it('permite editar el link y su texto desde ENTRADAS', async () => {
      const { llamadas } = await render({
        page: conItem(
          { url: 'https://x.com', event_latitude: '-34.6', event_longitude: '-58.4' },
          'eventos'
        ),
      });

      fireEvent.click(screen.getByRole('button', { name: 'Entradas' }));

      fireEvent.change(await screen.findByLabelText('Texto del botón (opcional)'), {
        target: { value: 'Comprar' },
      });
      fireEvent.click(screen.getByRole('button', { name: 'Guardar entradas' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'links/detail.php'))).toMatchObject({ url_text: 'Comprar' });
      });
    });

    /** El link del evento ya no está en DATOS: estaba en dos lugares a la vez. */
    it('DATOS ya no pide el link de un evento', async () => {
      await render({
        page: conItem(
          { url: 'https://x.com', event_latitude: '-34.6', event_longitude: '-58.4' },
          'eventos'
        ),
      });

      expect(screen.queryByPlaceholderText('Más información')).not.toBeInTheDocument();
    });

    it('un evento sin coordenadas no se puede guardar', async () => {
      const { llamadas } = await render({
        page: conItem({ text: 'Mi Evento', event_latitude: null, event_longitude: null }, 'eventos'),
      });

      fireEvent.submit(screen.getByRole('button', { name: 'Guardar' }).closest('form'));

      await waitFor(() => {
        expect(window.alert).toHaveBeenCalledWith(
          'Debes seleccionar una dirección válida de Google Maps para el evento'
        );
      });
      expect(put(llamadas, 'links/detail.php')).toBeUndefined();
    });

    // "Gratis" o "Pago, desde $X" al editar un evento (#32).
    describe('precio de un evento', () => {
      const conPrecio = (precio_desde) => ({
        page: conItem({ text: 'Mi Evento', event_latitude: '-34.6', event_longitude: '-58.4', precio_desde }, 'eventos'),
      });

      const guardar = () => fireEvent.submit(screen.getByRole('button', { name: 'Guardar' }).closest('form'));

      it('un evento gratis aparece con gratis elegido', async () => {
        await render(conPrecio('0.00'));

        expect(await screen.findByRole('radio', { name: 'Gratis' })).toBeChecked();
      });

      it('un evento pago aparece con su monto', async () => {
        await render(conPrecio('15000.00'));

        expect(await screen.findByRole('radio', { name: /Pago, desde/ })).toBeChecked();
        expect(screen.getByLabelText('Precio de la entrada más barata')).toHaveValue(15000);
      });

      it('un evento viejo sin precio aparece sin marcar y con un aviso', async () => {
        await render(conPrecio(null));

        expect(await screen.findByText(/todavía no dice si es gratis o pago/)).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: 'Gratis' })).not.toBeChecked();
        expect(screen.getByRole('radio', { name: /Pago, desde/ })).not.toBeChecked();
      });

      it('sin elegir no se puede guardar', async () => {
        const { llamadas } = await render(conPrecio(null));
        await screen.findByRole('radio', { name: 'Gratis' });

        guardar();

        expect(await screen.findByRole('alert')).toHaveTextContent(/gratis o desde qué precio/);
        expect(put(llamadas, 'links/detail.php')).toBeUndefined();
      });

      it('elegido, guarda el precio', async () => {
        const { llamadas } = await render(conPrecio(null));

        fireEvent.click(await screen.findByRole('radio', { name: /Pago, desde/ }));
        fireEvent.change(screen.getByLabelText('Precio de la entrada más barata'), { target: { value: '22000' } });
        guardar();

        await waitFor(() => {
          expect(cuerpoDe(put(llamadas, 'links/detail.php'))).toMatchObject({ precio_desde: 22000 });
        });
      });

      it('pasar de pago a gratis guarda cero', async () => {
        const { llamadas } = await render(conPrecio('15000.00'));

        fireEvent.click(await screen.findByRole('radio', { name: 'Gratis' }));
        guardar();

        await waitFor(() => {
          expect(cuerpoDe(put(llamadas, 'links/detail.php'))).toMatchObject({ precio_desde: 0 });
        });
      });

      /** Si vende por Rezonar el precio sale de la venta: no se pide. */
      it('un evento que vende por Rezonar no pide el precio', async () => {
        const { llamadas } = await render({
          ...conPrecio(null),
          entradas: { activo: 1, capacidad: 100, precio: '5000.00', max_por_compra: 10, plano: null, tipos: null },
        });

        expect(await screen.findByText(/sale de la venta de entradas por Rezonar/)).toBeInTheDocument();
        expect(screen.queryByRole('radio', { name: 'Gratis' })).not.toBeInTheDocument();

        guardar();

        await waitFor(() => expect(put(llamadas, 'links/detail.php')).toBeDefined());
      });

      /** Guardar el link desde ENTRADAS no tiene por qué trabarse por el precio. */
      it('guardar el link desde ENTRADAS manda sólo el link', async () => {
        const { llamadas } = await render(conPrecio(null));

        fireEvent.click(screen.getByRole('button', { name: 'Entradas' }));
        fireEvent.change(await screen.findByLabelText('Texto del botón (opcional)'), { target: { value: 'Comprar' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar entradas' }));

        await waitFor(() => expect(put(llamadas, 'links/detail.php')).toBeDefined());
        expect(Object.keys(cuerpoDe(put(llamadas, 'links/detail.php'))).sort()).toEqual(['url', 'url_text']);
      });

      it('un link común no tiene precio que elegir', async () => {
        await render();

        expect(screen.queryByRole('radio', { name: 'Gratis' })).not.toBeInTheDocument();
      });
    });

    it('cancelar no guarda nada', async () => {
      const { llamadas } = await render({ page: conItem({ text: 'Instagram' }) });

      fireEvent.change(screen.getByDisplayValue('Instagram'), { target: { value: 'Otro' } });
      fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));

      expect(await screen.findByText('Editor de la página')).toBeInTheDocument();
      expect(put(llamadas, 'links/detail.php')).toBeUndefined();
    });
  });

  // ==================================================== colaboradores

  describe('colaboradores de un evento', () => {
    const conEvento = (collaborations = []) =>
      conItem(
        { text: 'Mi Evento', event_latitude: '-34.6', event_longitude: '-58.4', collaborations },
        'eventos',
        20
      );

    it('lista los colaboradores con su estado', async () => {
      await render({
        page: conEvento([
          { id: 1, status: 'accepted', page_title: 'Aceptó Página', collaborator_page_id: 7 },
          { id: 2, status: 'pending', page_title: 'Pendiente Página', collaborator_page_id: 8 },
          { id: 3, status: 'rejected', page_title: 'Rechazó Página', collaborator_page_id: 9 },
        ]),
      });

      expect(screen.getByText('Aceptó')).toBeInTheDocument();
      expect(screen.getByText('Pendiente')).toBeInTheDocument();
      expect(screen.getByText('Rechazó')).toBeInTheDocument();
    });

    it('quita un colaborador', async () => {
      const { llamadas } = await render({
        page: conEvento([{ id: 1, status: 'accepted', page_title: 'Otra', collaborator_page_id: 7 }]),
      });

      fireEvent.click(screen.getByRole('button', { name: 'Quitar' }));

      await waitFor(() => {
        const del = llamadas.find(
          (l) => l.url.includes('collaborations/detail.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=1');
      });
      expect(screen.queryByText('Otra')).not.toBeInTheDocument();
    });

    it('busca páginas e invita a colaborar', async () => {
      const { llamadas } = await render({
        page: conEvento(),
        results: [{ id: 7, type: 'page', title: 'Otra Página', slug: 'otra' }],
      });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: 'otra' },
      });

      fireEvent.click(await screen.findByRole('button', { name: /Otra Página/ }));

      await waitFor(() => {
        const post = llamadas.find(
          (l) => l.url.includes('collaborations/index.php') && l.options.method === 'POST'
        );
        expect(cuerpoDe(post)).toEqual({ link_id: 100, collaborator_page_id: 7 });
      });
    });

    /** Si la página invitada acepta siempre las de esta, la invitación vuelve aceptada. */
    it('muestra aceptada la invitación que se aceptó sola', async () => {
      await render({
        page: conEvento(),
        results: [{ id: 7, type: 'page', title: 'Otra Página', slug: 'otra' }],
        // Con forma detallada: el cuerpo trae su propio "status".
        invitacion: { status: 201, body: { collaboration_id: 41, status: 'accepted', aceptada_automaticamente: true } },
      });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: 'otra' },
      });
      fireEvent.click(await screen.findByRole('button', { name: /Otra Página/ }));

      expect(await screen.findByText('Aceptó')).toBeInTheDocument();
      expect(screen.queryByText('Pendiente')).not.toBeInTheDocument();
    });

    it('sin aceptación automática la invitación queda pendiente', async () => {
      await render({
        page: conEvento(),
        results: [{ id: 7, type: 'page', title: 'Otra Página', slug: 'otra' }],
      });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: 'otra' },
      });
      fireEvent.click(await screen.findByRole('button', { name: /Otra Página/ }));

      expect(await screen.findByText('Pendiente')).toBeInTheDocument();
    });

    it('no ofrece invitar a una página que ya es colaboradora', async () => {
      await render({
        page: conEvento([
          { id: 1, status: 'pending', page_title: 'Otra Página', collaborator_page_id: 7 },
        ]),
        results: [{ id: 7, type: 'page', title: 'Otra Página', slug: 'otra' }],
      });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: 'otra' },
      });

      await waitFor(() => {
        // Sólo queda la fila del colaborador ya invitado, sin botón para sumarlo.
        expect(screen.queryByRole('button', { name: /^Otra Página/ })).not.toBeInTheDocument();
      });
    });

    it('no busca si el campo queda en blanco', async () => {
      const { llamadas } = await render({ page: conEvento() });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: '   ' },
      });

      await waitFor(() => {
        expect(llamadaA(llamadas, 'public/search.php')).toBeNull();
      });
    });

    it('busca desde el primer caracter', async () => {
      const { llamadas } = await render({ page: conEvento() });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: 'a' },
      });

      await waitFor(() => {
        expect(llamadaA(llamadas, 'public/search.php')).not.toBeNull();
      });
    });

    it('descarta los resultados que no son páginas', async () => {
      await render({
        page: conEvento(),
        results: [
          { id: 7, type: 'page', title: 'Una Página', slug: 'una' },
          { id: 8, type: 'event', title: 'Un Evento', slug: 'una' },
        ],
      });

      fireEvent.change(screen.getByPlaceholderText('Buscar página para invitar...'), {
        target: { value: 'un' },
      });

      expect(await screen.findByRole('button', { name: /Una Página/ })).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /Un Evento/ })).not.toBeInTheDocument();
    });
  });

  // ======================================================== galería

  describe('galería: imagen, YouTube o Instagram', () => {
    const VIDEO = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    const galeria = (overrides = {}) => conItem(overrides, 'galeria', 30);

    it('una imagen de toda la vida se edita como antes', async () => {
      await render({ page: galeria({ image_url: 'https://img/1.jpg' }) });

      expect(screen.getByLabelText('Tipo de contenido')).toHaveValue('imagen');
      expect(screen.queryByLabelText('URL del video')).not.toBeInTheDocument();
    });

    // El tipo no se guarda: se deduce de la URL, así que al abrir el item el
    // formulario tiene que reconocerlo solo.
    it('un item con URL de YouTube se abre como video', async () => {
      await render({ page: galeria({ embed_url: VIDEO }) });

      expect(screen.getByLabelText('Tipo de contenido')).toHaveValue('youtube');
      expect(screen.getByLabelText('URL del video')).toHaveValue(VIDEO);
    });

    it('un item con URL de Instagram se abre como Instagram', async () => {
      await render({ page: galeria({ embed_url: 'https://www.instagram.com/p/CxAbC123_-x/' }) });

      expect(screen.getByLabelText('Tipo de contenido')).toHaveValue('instagram');
      expect(screen.getByLabelText('URL del contenido')).toBeInTheDocument();
    });

    it('convierte una imagen en un video', async () => {
      const { llamadas } = await render({ page: galeria({ image_url: 'https://img/1.jpg' }) });

      fireEvent.change(screen.getByLabelText('Tipo de contenido'), { target: { value: 'youtube' } });
      fireEvent.change(screen.getByLabelText('URL del video'), { target: { value: VIDEO } });
      fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'links/detail.php'))).toMatchObject({ embed_url: VIDEO });
      });
    });

    // Si al volver a "Imagen" quedara la URL, el item seguiría siendo un video
    // aunque el formulario mostrara otra cosa.
    it('volver a imagen borra la URL del video', async () => {
      const { llamadas } = await render({ page: galeria({ embed_url: VIDEO }) });

      fireEvent.change(screen.getByLabelText('Tipo de contenido'), { target: { value: 'imagen' } });
      fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'links/detail.php'))).toMatchObject({ embed_url: '' });
      });
    });

    it('avisa si el link no es de YouTube', async () => {
      const { llamadas } = await render({ page: galeria({ image_url: 'https://img/1.jpg' }) });

      fireEvent.change(screen.getByLabelText('Tipo de contenido'), { target: { value: 'youtube' } });
      fireEvent.change(screen.getByLabelText('URL del video'), {
        target: { value: 'https://vimeo.com/123456' },
      });
      fireEvent.submit(screen.getByRole('button', { name: 'Guardar' }).closest('form'));

      await waitFor(() => {
        expect(window.alert).toHaveBeenCalledWith('Ese link no parece un video de YouTube');
      });
      expect(put(llamadas, 'links/detail.php')).toBeUndefined();
    });

    // Pegar un post de Instagram habiendo elegido YouTube es el error fácil de
    // cometer, y guardarlo dejaría el item mostrando lo que no es.
    it('avisa si el link es del otro servicio', async () => {
      const { llamadas } = await render({ page: galeria({ image_url: 'https://img/1.jpg' }) });

      fireEvent.change(screen.getByLabelText('Tipo de contenido'), { target: { value: 'instagram' } });
      fireEvent.change(screen.getByLabelText('URL del contenido'), { target: { value: VIDEO } });
      fireEvent.submit(screen.getByRole('button', { name: 'Guardar' }).closest('form'));

      await waitFor(() => {
        expect(window.alert).toHaveBeenCalledWith(
          'Ese link no parece un post, reel o carrusel de Instagram'
        );
      });
      expect(put(llamadas, 'links/detail.php')).toBeUndefined();
    });

    // Sin portada la grilla muestra el propio contenido de Instagram, así que
    // subirla es una preferencia, no un requisito.
    it('en un embed la portada es opcional', async () => {
      await render({ page: galeria({ embed_url: 'https://www.instagram.com/p/CxAbC123_-x/' }) });

      expect(screen.getByText('PORTADA (OPCIONAL)')).toBeInTheDocument();
      expect(document.querySelector('input[type="file"]')).not.toBeRequired();
    });
  });

  // =========================================================== tabs

  describe('solapas del evento', () => {
    it('un link no tiene solapas', async () => {
      await render();

      expect(screen.queryByRole('button', { name: 'Entradas' })).not.toBeInTheDocument();
    });

    it('un evento ofrece datos, entradas y ventas', async () => {
      await render({
        page: conItem({ event_latitude: '-34.6', event_longitude: '-58.4' }, 'eventos'),
      });

      expect(screen.getByRole('button', { name: 'Datos' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Entradas' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Ventas' })).toBeInTheDocument();
    });

    /** El acceso "Ventas" de la lista de eventos pasados del editor. */
    it('con ?tab=ventas abre directo las ventas del evento', async () => {
      const { llamadas } = mockFetch({
        'pages/detail.php': { page: conItem({ text: 'Show viejo', event_due: '1' }, 'eventos') },
        'entradas/ventas.php': { status: 403, body: { error: 'sin permiso en el test' } },
        'entradas/evento.php': { entradas: null, cobros: { configurado: false }, ocupadas: 0, comision: 0 },
        'collaborations/index.php': { collaboration_id: 40 },
      });

      renderConProviders(<ItemEditor />, {
        auth: autenticado(),
        route: '/page/5/item/100?tab=ventas',
        path: '/page/:id/item/:linkId',
        rutasExtra: [editorDePrueba],
      });

      await waitFor(() => expect(llamadas.some((l) => l.url.includes('entradas/ventas.php?link_id=100'))).toBe(true));
    });

    it('un evento tiene la solapa de invitados', async () => {
      await render({
        page: conItem({ event_latitude: '-34.6', event_longitude: '-58.4' }, 'eventos'),
      });

      expect(screen.getByRole('button', { name: 'Invitados' })).toBeInTheDocument();
    });

    it('quien entra por soporte a un evento ajeno ve y usa la solapa de invitados', async () => {
      const { llamadas } = await render({
        page: { ...conItem({ event_latitude: '-34.6', event_longitude: '-58.4' }, 'eventos'), user_id: 999 },
        esPlataforma: true,
        invitados: {
          invitados: [{
            id: 1, codigo: 'ABC123DEF456', nombre: 'Invitada por Soporte', email: '', telefono: '',
            cantidad: 1, ingresadas: 0, estado: 'vigente', lugares: [], tipos: '', invitado_por: 'Plataforma',
            url: 'https://rezon.ar/entrada/ABC123DEF456',
          }],
          resumen: {
            configurado: true, lugares: 1, ingresaron: 0, capacidad: 100, disponibles: 99,
            max_invitados: null, quedan_del_limite: null, plano: null, ocupados: [], tipos: null,
          },
        },
      });

      fireEvent.click(screen.getByRole('button', { name: 'Invitados' }));

      expect(await screen.findByText('Invitada por Soporte')).toBeInTheDocument();
      expect(llamadaA(llamadas, 'entradas/invitados.php')).toBeTruthy();
    });
  });

  // ====================================================== duplicar

  describe('duplicar un evento', () => {
    const datosDelEvento = { event_latitude: '-34.6', event_longitude: '-58.4', event_time: '21:00:00', precio_desde: '5000.00' };

    /** El original (100) y la copia que devuelve la API (777), sin fecha. */
    const conCopia = () => pagina({
      groups: [grupo({ id: 10, type: 'eventos', links: [
        link({ id: 100, text: 'Noche de Tango', event_date: '2026-10-01', ...datosDelEvento }),
        link({ id: 777, text: 'Copia de Noche de Tango', event_date: null, ...datosDelEvento }),
      ] })],
    });

    it('duplica y abre la copia lista para ponerle la fecha', async () => {
      const { llamadas } = await render({
        page: conCopia(),
        duplicar: { status: 201, body: { link: { id: 777, text: 'Copia de Noche de Tango' } } },
      });
      expect(screen.queryByText(/no tiene fecha/)).not.toBeInTheDocument();

      fireEvent.click(screen.getByRole('button', { name: 'Duplicar' }));

      expect(await screen.findByDisplayValue('Copia de Noche de Tango')).toBeInTheDocument();
      const llamada = llamadaA(llamadas, 'links/duplicar.php');
      expect(llamada.url).toContain('links/duplicar.php?id=100');
      expect(llamada.options.method).toBe('POST');
      expect(screen.getByLabelText('Fecha')).toHaveValue('');
      expect(screen.getByLabelText('Fecha')).toHaveFocus();
      expect(screen.getByText(/Este evento no tiene fecha y no se muestra en tu página/)).toBeInTheDocument();
    });

    it('si la API no deja, avisa y sigue en el original', async () => {
      await render({ page: conCopia(), duplicar: { status: 404, body: { error: 'Link not found' } } });

      fireEvent.click(screen.getByRole('button', { name: 'Duplicar' }));

      await waitFor(() => expect(window.alert).toHaveBeenCalledWith('Link not found'));
      expect(screen.getByDisplayValue('Noche de Tango')).toBeInTheDocument();
    });

    it('lo que no es un evento no se duplica', async () => {
      await render({ page: conItem({ text: 'Mi web' }) });

      expect(screen.queryByRole('button', { name: 'Duplicar' })).not.toBeInTheDocument();
    });

    it('no se puede guardar la copia sin ponerle fecha', async () => {
      const { llamadas } = await render({ page: conCopia() }, 777);

      fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));

      expect(screen.getByLabelText('Fecha')).toBeRequired();
      expect(put(llamadas, 'links/detail.php')).toBeUndefined();
    });
  });
});
