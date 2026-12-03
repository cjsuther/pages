import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { screen, fireEvent, waitFor, within } from '@testing-library/react';
import PageEditor from '../../src/pages/PageEditor';
import { renderConProviders, crearAuth, usuarioDePrueba } from '../helpers/render';
import { mockFetch, cuerpoDe, llamadaA } from '../helpers/api';
import { recorteFalso, responderRecorte } from '../helpers/recorte.jsx';
import { exportarRecorte } from '../../src/utils/recorte';

vi.mock('react-easy-crop', () => import('../helpers/recorte.jsx'));
vi.mock('../../src/utils/recorte', async (original) =>
  (await import('../helpers/recorte.jsx')).utilsDeRecorteFalsos(original));

/**
 * Flujos de edición del editor: configuración de la página, grupos, links,
 * colaboraciones y administradores. La suite PageEditor.test.jsx cubre la
 * carga y las validaciones; acá van los caminos de escritura.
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
  description: 'Una descripción',
  url_slug: 'mi-pagina',
  profile_image: null,
  background_image: null,
  primary_color: '#3B82F6',
  secondary_color: '#1E40AF',
  background_color: '#FFFFFF',
  text_color: '#000000',
  template: 'minimal',
  groups: [],
  ...overrides,
});

function mockearEditor({ page = pagina(), admins = [], pending = [], results = [], automaticas = [], duplicar = { link: link() } } = {}) {
  return mockFetch({
    'links/duplicar.php': duplicar,
    'collaborations/automaticas.php': { automaticas, message: 'ok' },
    'pages/detail.php': { page },
    'admins/index.php': { admins },
    'admins/detail.php': { message: 'ok' },
    'collaborations/index.php': { pending, collaborations: [] },
    'collaborations/detail.php': { message: 'ok' },
    'groups/index.php': { group: grupo() },
    'groups/detail.php': { group: grupo() },
    'links/index.php': { link: link() },
    'links/detail.php': { link: link() },
    'public/search.php': { results },
    'upload/image.php': { url: 'https://img/subida.png' },
    'notifications/index.php': { notifications: [], unread_count: 0 },
    'users/location.php': { latitude: null, longitude: null },
  });
}

async function render(datos = {}, seccion = null) {
  const mock = mockearEditor(datos);
  const resultado = renderConProviders(<PageEditor />, {
    auth: autenticado(),
    route: '/page/5',
    path: '/page/:id',
  });
  // El encabezado del editor es el nombre de la página, no la palabra "editor".
  await screen.findByRole('heading', { name: 'Mi Página' });

  if (seccion) {
    // El nombre accesible puede incluir el badge de pendientes ("CONTENIDO 1").
    fireEvent.click(screen.getByRole('button', { name: new RegExp(`^${seccion}`) }));
    await screen.findByRole('heading', {
      name: seccion === 'Contenido' ? 'Grupos de links' : seccion,
    });
  }

  return { ...resultado, ...mock };
}

/** Archivo de imagen válido para los inputs de tipo file. */
function archivo({ nombre = 'foto.jpg', tipo = 'image/jpeg', bytes = 1024 } = {}) {
  const f = new File(['x'], nombre, { type: tipo });
  Object.defineProperty(f, 'size', { value: bytes });
  return f;
}

const put = (llamadas, fragmento) =>
  llamadas.find((l) => l.url.includes(fragmento) && l.options.method === 'PUT');

describe('PageEditor — flujos de edición', () => {
  beforeEach(() => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    window.confirm = vi.fn(() => true);
    window.alert = vi.fn();
    window.gtag = vi.fn();
  });

  afterEach(() => {
    window.google = undefined;
  });

  // ======================================================== configuración

  describe('datos de la página', () => {
    it('guarda el título al salir del campo', async () => {
      const { llamadas } = await render();

      const titulo = screen.getByDisplayValue('Mi Página');
      fireEvent.change(titulo, { target: { value: 'Nuevo Título' } });
      fireEvent.blur(titulo);

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ title: 'Nuevo Título' });
      });
    });

    it('guarda la descripción al salir del campo', async () => {
      const { llamadas } = await render();

      const desc = screen.getByDisplayValue('Una descripción');
      fireEvent.change(desc, { target: { value: 'Otra descripción' } });
      fireEvent.blur(desc);

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({
          description: 'Otra descripción',
        });
      });
    });

    it('el slug no se puede editar', async () => {
      await render();

      expect(screen.getByDisplayValue('mi-pagina')).toBeDisabled();
    });

    it('guarda los colores', async () => {
      const { container, llamadas } = await render();

      const colores = container.querySelectorAll('input[type="color"]');
      expect(colores.length).toBeGreaterThan(0);

      fireEvent.change(colores[0], { target: { value: '#ff0000' } });

      await waitFor(() => {
        expect(put(llamadas, 'pages/detail.php')).toBeDefined();
      });
    });

    // ------------------------------------------------------------- colores

    it('ofrece los seis colores', async () => {
      await render();

      ['texto', 'fondo', 'acento', 'títulos', 'botones', 'tarjetas'].forEach((etiqueta) => {
        expect(screen.getByLabelText(`Color de ${etiqueta}`)).toBeInTheDocument();
      });
    });

    /**
     * Un input de color deshabilitado no abre el selector del sistema: el
     * control queda muerto y no hay forma de cambiar el color. Estuvo así y
     * los tests no lo vieron, porque fireEvent.change funciona igual sobre un
     * input deshabilitado.
     */
    it.each(['títulos', 'botones', 'tarjetas'])(
      'el selector de %s se puede abrir',
      async (etiqueta) => {
        await render({ page: pagina({ secondary_color: null, title_color: null, card_color: null }) });

        expect(screen.getByLabelText(`Color de ${etiqueta}`)).not.toBeDisabled();
      }
    );

    it('guarda el color que se elige', async () => {
      const { llamadas } = await render({
        page: pagina({ secondary_color: '#123456', title_color: '#111111', card_color: '#222222' }),
      });

      fireEvent.change(screen.getByLabelText('Color de botones'), { target: { value: '#00ff00' } });

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ secondary_color: '#00ff00' });
      });
    });

    /**
     * Lo reportado: cambiabas uno y se movía otro.
     *
     * Pasaba porque tres colores se derivaban de los demás mientras estuvieran
     * vacíos. Al tocar cualquiera, los que sigan vacíos se fijan con lo que ya
     * se estaba viendo, así el cambio no arrastra nada.
     */
    it('cambiar el acento no mueve los botones', async () => {
      const { llamadas } = await render({
        page: pagina({ primary_color: '#abcdef', secondary_color: null }),
      });

      fireEvent.change(screen.getByLabelText('Color de acento'), { target: { value: '#222222' } });

      await waitFor(() => {
        const enviado = cuerpoDe(put(llamadas, 'pages/detail.php'));
        expect(enviado.primary_color).toBe('#222222');
        // El que se estaba viendo en los botones, no el nuevo acento.
        expect(enviado.secondary_color).toBe('#abcdef');
      });
    });

    it('cambiar el fondo no mueve las tarjetas', async () => {
      const { llamadas } = await render({
        page: pagina({ background_color: '#ffffff', text_color: '#000000', card_color: null }),
      });
      const tarjetaAntes = screen.getByLabelText('Color de tarjetas').value;

      fireEvent.change(screen.getByLabelText('Color de fondo'), { target: { value: '#101010' } });

      await waitFor(() => {
        const enviado = cuerpoDe(put(llamadas, 'pages/detail.php'));
        expect(enviado.background_color).toBe('#101010');
        expect(enviado.card_color).toBe(tarjetaAntes);
      });
    });

    /** Los que ya tenían valor propio no se vuelven a mandar. */
    it('no toca los que ya estaban elegidos', async () => {
      const { llamadas } = await render({
        page: pagina({ secondary_color: '#00ff00', title_color: '#0000ff', card_color: '#ff00ff' }),
      });

      fireEvent.change(screen.getByLabelText('Color de acento'), { target: { value: '#222222' } });

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ primary_color: '#222222' });
      });
    });

    /**
     * Ya no hay modo automático: era el que ataba unos colores a otros. Dejar
     * la puerta de vuelta sería volver a ofrecer justo lo confuso.
     */
    it('no ofrece volver a atar un color a otro', async () => {
      await render({ page: pagina({ secondary_color: '#00ff00' }) });

      expect(screen.queryByRole('button', { name: 'Volver al automático' })).not.toBeInTheDocument();
      expect(screen.queryByText(/Automático:/)).not.toBeInTheDocument();
    });

    // Un selector en negro mientras la página se ve azul mentiría sobre lo que
    // está pasando.
    it('una página que nunca los tocó muestra el color que rige', async () => {
      await render({ page: pagina({ primary_color: '#abcdef', secondary_color: null }) });

      expect(screen.getByLabelText('Color de botones')).toHaveValue('#abcdef');
    });

    it('cada color dice qué pinta', async () => {
      await render();

      expect(screen.getByText('Seguir, comprar entradas y demás acciones')).toBeInTheDocument();
      expect(screen.getByText('El fondo de las fichas y las píldoras')).toBeInTheDocument();
    });

    // ------------------------------------------------------ dominio propio

    /**
     * Se muestra lo normalizado que devuelve el servidor: si quedara lo que se
     * escribió —con https:// o con www— parecería guardado algo distinto de lo
     * que se va a comparar contra cada visita.
     */
    it('guarda el dominio propio y muestra lo que quedó guardado', async () => {
      const { llamadas } = await render({
        page: pagina({ dominio: null }),
      });

      const campo = screen.getByLabelText('Dominio propio (opcional)');
      fireEvent.change(campo, { target: { value: 'https://www.maxipeque.com/' } });
      fireEvent.blur(campo);

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php')))
          .toEqual({ dominio: 'https://www.maxipeque.com/' });
      });
    });

    it('vaciarlo es la forma de dejar de usar un dominio propio', async () => {
      const { llamadas } = await render({ page: pagina({ dominio: 'maxipeque.com' }) });

      const campo = screen.getByLabelText('Dominio propio (opcional)');
      fireEvent.change(campo, { target: { value: '' } });
      fireEvent.blur(campo);

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ dominio: '' });
      });
    });

    /**
     * updatePage descarta los errores en silencio. Si el dominio hiciera lo
     * mismo, cargar uno ya tomado no diría nada y quedaría escrito en pantalla
     * como si se hubiera guardado.
     */
    it('muestra por qué el servidor rechazó el dominio', async () => {
      const { llamadas } = await render({ page: pagina({ dominio: null }) });

      // El alta del dominio es un PUT a la misma dirección que la carga: se
      // responde según el método, no según la URL.
      const original = global.fetch;
      global.fetch = vi.fn((url, opciones = {}) => {
        llamadas.push({ url: String(url), options: opciones });

        if (String(url).includes('pages/detail.php') && opciones.method === 'PUT') {
          return Promise.resolve({
            ok: false,
            status: 400,
            json: () => Promise.resolve({ error: 'Ese dominio ya está asignado a otra página' }),
          });
        }

        return original(url, opciones);
      });

      const campo = screen.getByLabelText('Dominio propio (opcional)');
      fireEvent.change(campo, { target: { value: 'maxipeque.com' } });
      fireEvent.blur(campo);

      expect(await screen.findByText('Ese dominio ya está asignado a otra página'))
        .toBeInTheDocument();
    });

    it('cambia la plantilla', async () => {
      const { llamadas } = await render();

      fireEvent.click(screen.getByText('Cards').closest('button'));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ template: 'cards' });
      });
    });

    it.each([
      ['Minimal', 'minimal'],
      ['Cards', 'cards'],
      ['Modern', 'modern'],
      ['Condensado', 'condensed'],
      ['Afiches', 'afiches'],
    ])('la plantilla %s envía "%s"', async (etiqueta, valor) => {
      const { llamadas } = await render();

      fireEvent.click(screen.getByText(etiqueta).closest('button'));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ template: valor });
      });
    });

    // Elegir a ciegas entre cuatro nombres no dice nada: cada opción muestra
    // cómo se ve.
    it('cada plantilla se ofrece con una vista previa', async () => {
      const { container } = await render();

      ['minimal', 'cards', 'modern', 'condensed', 'afiches'].forEach((clave) => {
        expect(container.querySelector(`[data-plantilla="${clave}"]`)).not.toBeNull();
      });
    });

    it('la vista previa se pinta con los colores de la página', async () => {
      const { container } = await render({
        page: pagina({ background_color: '#102030' }),
      });

      expect(container.querySelector('[data-plantilla="minimal"]'))
        .toHaveStyle({ backgroundColor: '#102030' });
    });

    it('la plantilla en uso se ve elegida', async () => {
      await render({ page: pagina({ template: 'cards' }) });

      expect(screen.getByText('Cards').closest('button')).toHaveAttribute('aria-pressed', 'true');
      expect(screen.getByText('Minimal').closest('button')).toHaveAttribute('aria-pressed', 'false');
    });
  });

  // ====================================================== subida de imágenes

  describe('subida de imágenes', () => {
    it('recorta la imagen de perfil en círculo y sube el recorte', async () => {
      const recortada = recorteFalso();
      exportarRecorte.mockResolvedValueOnce(recortada);
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], { target: { files: [archivo()] } });

      const dialogo = await responderRecorte('Usar recorte');
      expect(dialogo).toHaveAccessibleName('Recortá la imagen de perfil');

      await waitFor(() => {
        const subida = llamadaA(llamadas, 'upload/image.php');
        expect(subida.options.method).toBe('POST');
        expect(subida.options.body).toBeInstanceOf(FormData);
        expect(subida.options.body.get('image')).toBe(recortada);
      });
      expect(exportarRecorte).toHaveBeenCalledWith(
        expect.anything(),
        expect.anything(),
        expect.objectContaining({ maxLado: 800 })
      );

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({
          profile_image: 'https://img/subida.png',
        });
      });
      expect(screen.queryByRole('dialog', { name: /^Recortá/ })).not.toBeInTheDocument();
    });

    it('recorta y sube la imagen de fondo', async () => {
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[1], { target: { files: [archivo()] } });

      const dialogo = await responderRecorte('Usar recorte');
      expect(dialogo).toHaveAccessibleName('Recortá la imagen de fondo');

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({
          background_image: 'https://img/subida.png',
        });
      });
    });

    it('si se cancela el recorte no sube nada', async () => {
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], { target: { files: [archivo()] } });
      await responderRecorte('Cancelar');

      await waitFor(() => {
        expect(screen.queryByRole('dialog', { name: /^Recortá/ })).not.toBeInTheDocument();
      });
      expect(llamadaA(llamadas, 'upload/image.php')).toBeNull();
      expect(window.alert).not.toHaveBeenCalled();
      // El campo queda vacío: elegir la misma foto vuelve a abrir el recorte.
      expect(inputs[0].value).toBe('');
    });

    /** El tope de 600 KB es sólo para afiches de eventos (#6). */
    it('una foto de perfil de 1 MB sin recortar se sube tal cual con el límite general', async () => {
      const { container, llamadas } = await render();
      const original = archivo({ bytes: 1024 * 1024 });

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], { target: { files: [original] } });
      await responderRecorte('Usar sin recortar');

      await waitFor(() => {
        expect(llamadaA(llamadas, 'upload/image.php')).not.toBeNull();
      });
      expect(llamadaA(llamadas, 'upload/image.php').options.body.get('image')).toBe(original);
      expect(llamadaA(llamadas, 'upload/image.php').options.body.get('destino')).toBeNull();
      expect(exportarRecorte).not.toHaveBeenCalled();
      expect(window.alert).not.toHaveBeenCalled();
    });

    it('una foto de 6 MB del celular entra después de recortarla', async () => {
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], {
        target: { files: [archivo({ bytes: 6 * 1024 * 1024 })] },
      });
      await responderRecorte('Usar recorte');

      await waitFor(() => {
        expect(llamadaA(llamadas, 'upload/image.php')).not.toBeNull();
      });
      expect(window.alert).not.toHaveBeenCalled();
    });

    it('si aun recortada pasa los 5MB avisa sin llamar a la API', async () => {
      exportarRecorte.mockResolvedValueOnce(recorteFalso({ bytes: 6 * 1024 * 1024 }));
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], {
        target: { files: [archivo({ bytes: 6 * 1024 * 1024 })] },
      });
      await responderRecorte('Usar recorte');

      await waitFor(() => {
        expect(window.alert).toHaveBeenCalledWith('La imagen es muy grande. Máximo 5MB');
      });
      expect(llamadaA(llamadas, 'upload/image.php')).toBeNull();
    });

    it('rechaza tipos de archivo no permitidos', async () => {
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], {
        target: { files: [archivo({ nombre: 'doc.pdf', tipo: 'application/pdf' })] },
      });

      await waitFor(() => {
        expect(window.alert).toHaveBeenCalledWith(
          'Tipo de archivo no válido. Solo JPG, PNG, GIF y WebP'
        );
      });
      expect(llamadaA(llamadas, 'upload/image.php')).toBeNull();
    });

    it('no hace nada si no se eligió archivo', async () => {
      const { container, llamadas } = await render();

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], { target: { files: [] } });

      await waitFor(() => {
        expect(llamadaA(llamadas, 'upload/image.php')).toBeNull();
      });
    });

    it('avisa si la API rechaza la subida', async () => {
      const { container } = await render();

      mockFetch({ 'upload/image.php': { status: 400, body: { error: 'Invalid file type' } } });

      const inputs = container.querySelectorAll('input[type="file"]');
      fireEvent.change(inputs[0], { target: { files: [archivo()] } });
      await responderRecorte('Usar recorte');

      await waitFor(() => {
        expect(window.alert).toHaveBeenCalledWith('Error al subir imagen: Invalid file type');
      });
    });

    it('quita la imagen de perfil', async () => {
      const { llamadas } = await render({
        page: pagina({ profile_image: 'https://img/perfil.png' }),
      });

      const quitar = screen.getByAltText('Perfil').closest('div').querySelector('button');
      fireEvent.click(quitar);

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'pages/detail.php'))).toEqual({ profile_image: null });
      });
    });
  });

  // =============================================================== grupos

  describe('grupos', () => {
    const unGrupo = (extra = {}) => pagina({ groups: [grupo({ id: 10, title: 'Mis Links', ...extra })] });

    const accionDeGrupo = (etiqueta) => screen.getAllByText(etiqueta)[0];

    /**
     * Antes las acciones vivían en un menú contextual en móvil, y un título
     * largo empujaba el botón que lo abría fuera de la pantalla: no había
     * forma de llegar a ellas. Ahora son los mismos botones siempre, que se
     * apilan debajo del título cuando no entran.
     */
    it('las acciones del grupo existen una sola vez y siempre visibles', async () => {
      await render({ page: unGrupo() }, 'Contenido');

      expect(screen.getAllByText('Editar Título')).toHaveLength(1);
      expect(screen.getAllByText('Eliminar')).toHaveLength(1);
    });

    /** El título se recorta en vez de estirar la fila y empujar los botones. */
    it('un título largo no desplaza las acciones', async () => {
      await render({
        page: unGrupo({ title: 'Un título larguísimo que en un teléfono no entra de ninguna manera' }),
      }, 'Contenido');

      const titulo = screen.getByRole('heading', { level: 3 });

      expect(titulo.className).toContain('truncate');
      expect(screen.getByText('Eliminar')).toBeInTheDocument();
    });

    it('edita el título del grupo', async () => {
      const { llamadas } = await render({ page: unGrupo() }, 'Contenido');

      fireEvent.click(accionDeGrupo('Editar Título'));

      await screen.findByRole('heading', { name: 'Editar grupo' });
      const input = document.querySelector('form input[type="text"]');
      fireEvent.change(input, { target: { value: 'Otro Título' } });
      fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'groups/detail.php'))).toEqual({ title: 'Otro Título' });
      });
    });

    it('elimina el grupo tras confirmar', async () => {
      const { llamadas } = await render({ page: unGrupo() }, 'Contenido');

      fireEvent.click(accionDeGrupo('Eliminar'));

      await waitFor(() => {
        expect(window.confirm).toHaveBeenCalled();
        const del = llamadas.find(
          (l) => l.url.includes('groups/detail.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=10');
      });
    });

    it('no elimina el grupo si se cancela', async () => {
      window.confirm = vi.fn(() => false);
      const { llamadas } = await render({ page: unGrupo() }, 'Contenido');

      fireEvent.click(accionDeGrupo('Eliminar'));

      await waitFor(() => {
        expect(window.confirm).toHaveBeenCalled();
      });
      expect(
        llamadas.find((l) => l.url.includes('groups/detail.php') && l.options.method === 'DELETE')
      ).toBeUndefined();
    });
  });

  // ================================================================ links

  describe('links', () => {
    const conLink = () =>
      pagina({ groups: [grupo({ id: 10, type: 'links', links: [link({ id: 100, text: 'Instagram' })] })] });

    it('crea un link con sus datos', async () => {
      const { llamadas } = await render({ page: pagina({ groups: [grupo({ id: 10 })] }) }, 'Contenido');

      fireEvent.click(screen.getByRole('button', { name: '+ Link' }));
      const crear = await screen.findByRole('button', { name: 'Crear' });
      const form = crear.closest('form');

      const campos = form.querySelectorAll('input[type="text"], input[type="url"], textarea');
      fireEvent.change(campos[0], { target: { value: 'Mi Link' } });
      fireEvent.submit(form);

      await waitFor(() => {
        const post = llamadas.find(
          (l) => l.url.includes('links/index.php') && l.options.method === 'POST'
        );
        expect(post).toBeDefined();
        expect(cuerpoDe(post)).toMatchObject({ group_id: 10 });
      });
    });

    // La edición vive en su propia pantalla (ver ItemEditor.test.jsx): acá se
    // comprueba que tanto el título como "Editar" llevan hasta ella.
    it('el título del link lleva a su edición', async () => {
      await render({ page: conLink() }, 'Contenido');

      expect(screen.getByRole('link', { name: 'Instagram' }))
        .toHaveAttribute('href', '/page/5/item/100');
    });

    it('el botón Editar lleva a la edición del link', async () => {
      await render({ page: conLink() }, 'Contenido');

      expect(screen.getByRole('link', { name: 'Editar' }))
        .toHaveAttribute('href', '/page/5/item/100');
    });

    it('elimina el link tras confirmar', async () => {
      const { llamadas } = await render({ page: conLink() }, 'Contenido');

      // [0] es el del grupo, [1] el del link.
      fireEvent.click(screen.getAllByRole('button', { name: 'Eliminar' })[1]);

      await waitFor(() => {
        expect(window.confirm).toHaveBeenCalledWith('¿Eliminar este link?');
        const del = llamadas.find(
          (l) => l.url.includes('links/detail.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=100');
      });
    });

    it('no elimina el link si se cancela', async () => {
      window.confirm = vi.fn(() => false);
      const { llamadas } = await render({ page: conLink() }, 'Contenido');

      fireEvent.click(screen.getAllByRole('button', { name: 'Eliminar' })[1]);

      await waitFor(() => expect(window.confirm).toHaveBeenCalled());
      expect(
        llamadas.find((l) => l.url.includes('links/detail.php') && l.options.method === 'DELETE')
      ).toBeUndefined();
    });

    it('reordena los links del grupo', async () => {
      const { llamadas } = await render({
        page: pagina({
          groups: [
            grupo({
              id: 10,
              type: 'links',
              links: [link({ id: 1, text: 'Uno' }), link({ id: 2, text: 'Dos', position: 1 })],
            }),
          ],
        }),
      }, 'Contenido');

      // [0] mueve el grupo; [1] es el primer link, el único que puede bajar.
      const bajar = screen.getAllByTitle('Mover abajo');
      fireEvent.click(bajar[1]);

      await waitFor(() => {
        const puts = llamadas.filter(
          (l) => l.url.includes('links/detail.php') && l.options.method === 'PUT'
        );
        expect(puts.length).toBeGreaterThan(0);
      });
    });

    it('avisa cuando un evento está vencido', async () => {
      await render({
        page: pagina({
          groups: [
            grupo({ id: 20, type: 'eventos', links: [link({ id: 200, text: 'Viejo', event_due: '1' })] }),
          ],
        }),
      }, 'Contenido');

      fireEvent.click(screen.getByRole('button', { name: /Eventos pasados \(1\)/ }));

      expect(screen.getByText('¡Evento vencido!')).toBeInTheDocument();
    });

    describe('eventos pasados', () => {
      /** n eventos vencidos, uno por día hacia atrás: el 0 es el más reciente. */
      const vencidos = (n) => Array.from({ length: n }, (_, i) => {
        const d = new Date(Date.UTC(2026, 10, 29) - i * 86400000).toISOString().slice(0, 10);
        return link({ id: 1000 + i, text: `Pasado ${i}`, event_date: d, event_time: '21:00', event_due: '1' });
      });

      const conPasados = (n, vigentes = []) => render({
        page: pagina({
          groups: [grupo({ id: 20, type: 'eventos', links: [...vencidos(n).reverse(), ...vigentes] })],
        }),
      }, 'Contenido');

      it('van aparte y plegados, sin tapar a los que vienen', async () => {
        await conPasados(3, [link({ id: 50, text: 'El de esta semana', event_date: '2026-12-02', event_due: '0' })]);

        expect(screen.getByText('El de esta semana')).toBeInTheDocument();
        expect(screen.queryByText('Pasado 0')).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Eventos pasados \(3\)/ }))
          .toHaveAttribute('aria-expanded', 'false');
      });

      it('al abrirlos van del más reciente al más viejo', async () => {
        await conPasados(3);

        fireEvent.click(screen.getByRole('button', { name: /Eventos pasados/ }));

        const nombres = screen.getAllByText(/^Pasado \d+$/).map((n) => n.textContent);
        expect(nombres).toEqual(['Pasado 0', 'Pasado 1', 'Pasado 2']);
      });

      it('con 150 pasados se llega al más viejo con "Ver más"', async () => {
        await conPasados(150);

        fireEvent.click(screen.getByRole('button', { name: /Eventos pasados \(150\)/ }));
        expect(screen.getAllByText(/^Pasado \d+$/)).toHaveLength(20);

        while (screen.queryByRole('button', { name: 'Ver más' })) {
          fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
        }

        expect(screen.getAllByText(/^Pasado \d+$/)).toHaveLength(150);
        expect(screen.getByText('Pasado 149')).toBeInTheDocument();
      });

      it('se buscan por nombre', async () => {
        await conPasados(150);

        fireEvent.click(screen.getByRole('button', { name: /Eventos pasados/ }));
        fireEvent.change(screen.getByLabelText('Buscar un evento pasado'), { target: { value: 'Pasado 148' } });

        expect(screen.getAllByText(/^Pasado \d+$/).map((n) => n.textContent)).toEqual(['Pasado 148']);
      });

      it('cada uno lleva directo a sus ventas', async () => {
        await conPasados(1);

        fireEvent.click(screen.getByRole('button', { name: /Eventos pasados/ }));

        expect(screen.getByRole('link', { name: 'Ventas de Pasado 0' }))
          .toHaveAttribute('href', '/page/5/item/1000?tab=ventas');
        expect(screen.getByRole('link', { name: 'Ver lo vendido en los pasados' }))
          .toHaveAttribute('href', '/page/5?s=ventas&v=entradas&estado=vencidos');
      });
    });

    describe('duplicar un evento', () => {
      /** Con la ruta del item, para ver que se abre el editor de la copia. */
      async function renderConCopia(page, duplicar = { status: 201, body: { link: { id: 777, text: 'Copia de Pasado' } } }) {
        const mock = mockearEditor({ page, duplicar });
        renderConProviders(<PageEditor />, {
          auth: autenticado(),
          route: '/page/5',
          path: '/page/:id',
          rutasExtra: [{ path: '/page/:id/item/:linkId', element: <p>Editando el item</p> }],
        });
        await screen.findByRole('heading', { name: 'Mi Página' });
        fireEvent.click(screen.getByRole('button', { name: /^Contenido/ }));
        await screen.findByRole('heading', { name: 'Grupos de links' });
        return mock;
      }

      it('un evento pasado se duplica y se abre el editor de la copia', async () => {
        const { llamadas } = await renderConCopia(pagina({
          groups: [grupo({ id: 20, type: 'eventos', links: [link({ id: 1000, text: 'Pasado', event_date: '2026-10-01', event_due: '1' })] })],
        }));

        fireEvent.click(screen.getByRole('button', { name: /Eventos pasados/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Duplicar Pasado' }));

        expect(await screen.findByText('Editando el item')).toBeInTheDocument();
        const llamada = llamadaA(llamadas, 'links/duplicar.php');
        expect(llamada.url).toContain('links/duplicar.php?id=1000');
        expect(llamada.options.method).toBe('POST');
        expect(llamada.options.headers.Authorization).toBe('Bearer tok-123');
      });

      it('si no se puede, avisa y se queda en el editor', async () => {
        await renderConCopia(pagina({
          groups: [grupo({ id: 20, type: 'eventos', links: [link({ id: 50, text: 'Próximo', event_date: '2026-12-20', event_due: '0' })] })],
        }), { status: 404, body: { error: 'Link not found' } });

        fireEvent.click(screen.getByRole('button', { name: 'Duplicar Próximo' }));

        await waitFor(() => expect(window.alert).toHaveBeenCalledWith('Link not found'));
        expect(screen.queryByText('Editando el item')).not.toBeInTheDocument();
      });

      it('sólo los eventos se duplican', async () => {
        await render({
          page: pagina({ groups: [grupo({ id: 10, type: 'links', links: [link({ id: 1, text: 'Web' })] })] }),
        }, 'Contenido');

        expect(screen.queryByRole('button', { name: /^Duplicar/ })).not.toBeInTheDocument();
      });

      it('un evento sin fecha avisa que no se muestra en la página', async () => {
        await render({
          page: pagina({
            groups: [grupo({ id: 20, type: 'eventos', links: [
              link({ id: 777, text: 'Copia de Pasado', event_date: null, event_due: null }),
              link({ id: 50, text: 'Con fecha', event_date: '2026-12-20', event_due: '0' }),
            ] })],
          }),
        }, 'Contenido');

        expect(screen.getAllByText('Sin fecha: no se muestra en tu página')).toHaveLength(1);
        expect(screen.getByText('Copia de Pasado')).toBeInTheDocument();
      });
    });

    it('los grupos de eventos no ofrecen reordenar', async () => {
      await render({
        page: pagina({
          groups: [grupo({ id: 20, type: 'eventos', links: [link({ id: 200 })] })],
        }),
      }, 'Contenido');

      // Sólo quedan las flechas del grupo, no las de los links.
      expect(screen.getAllByTitle('Mover arriba')).toHaveLength(1);
    });
  });

  // ======================================================= colaboraciones

  describe('colaboraciones de un evento', () => {
    const conEvento = (collaborations = []) =>
      pagina({
        groups: [
          grupo({
            id: 20,
            type: 'eventos',
            links: [link({ id: 200, text: 'Mi Evento', collaborations })],
          }),
        ],
      });

    it('muestra el estado de cada colaborador', async () => {
      await render({
        page: conEvento([
          { id: 1, status: 'accepted', page_title: 'Aceptada', collaborator_page_id: 7 },
          { id: 2, status: 'pending', page_title: 'Pendiente', collaborator_page_id: 8 },
          { id: 3, status: 'rejected', page_title: 'Rechazada', collaborator_page_id: 9 },
        ]),
      }, 'Contenido');

      expect(screen.getByText(/aceptó/)).toBeInTheDocument();
      expect(screen.getByText(/pendiente/)).toBeInTheDocument();
      expect(screen.getByText(/rechazó/)).toBeInTheDocument();
    });

    it('quita un colaborador', async () => {
      const { llamadas } = await render({
        page: conEvento([{ id: 1, status: 'accepted', page_title: 'Otra', collaborator_page_id: 7 }]),
      }, 'Contenido');

      fireEvent.click(screen.getByTitle('Quitar colaborador'));

      await waitFor(() => {
        const del = llamadas.find(
          (l) => l.url.includes('collaborations/detail.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=1');
      });
    });

  });

  describe('invitaciones a colaborar recibidas', () => {
    const conPendiente = () => ({
      page: pagina({ groups: [grupo({ id: 20, type: 'eventos' })] }),
      pending: [
        {
          id: 1,
          link_id: 100,
          event_title: 'Recital Compartido',
          requester_page_title: 'Otra Página',
          collaborator_page_id: 5,
          status: 'pending',
        },
      ],
    });

    /**
     * Se pregunta por esta página y no por "las mías". El editor puede estar
     * trabajando sobre una página ajena —administrada, o por acceso de
     * plataforma— y ahí la bandeja personal vuelve vacía: la invitación
     * existía y no aparecía en ninguna parte.
     */
    it('pide las pendientes de la página que se está editando', async () => {
      const { llamadas } = await render(conPendiente(), 'Contenido');

      const pedido = llamadas.find((l) => l.url.includes('collaborations/index.php'));
      expect(pedido.url).toContain('type=pending');
      expect(pedido.url).toContain('page_id=5');
    });

    /** Con un único grupo de eventos el modal lo asigna solo, sin preguntar. */
    it('con un solo grupo de eventos no pregunta y lo asigna', async () => {
      const { llamadas } = await render(conPendiente(), 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });

      expect(screen.queryByRole('combobox')).not.toBeInTheDocument();
      expect(screen.getByText(/El evento se agregará al grupo/)).toBeInTheDocument();

      fireEvent.click(screen.getByRole('button', { name: 'Aceptar colaboración' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'collaborations/detail.php'))).toEqual({
          status: 'accepted',
          group_id: 20,
        });
      });
    });

    /** Con dos o más, pide elegir el grupo destino. */
    it('con varios grupos de eventos pide elegir destino', async () => {
      const { llamadas } = await render({
        page: pagina({
          groups: [
            grupo({ id: 20, title: 'Agenda', type: 'eventos' }),
            grupo({ id: 21, title: 'Ciclo', type: 'eventos' }),
          ],
        }),
        pending: conPendiente().pending,
      }, 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });

      const select = screen.getByRole('combobox');
      expect(within(select).getAllByRole('option')).toHaveLength(3); // vacío + 2 grupos

      fireEvent.change(select, { target: { value: '21' } });
      fireEvent.click(screen.getByRole('button', { name: 'Aceptar colaboración' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'collaborations/detail.php'))).toEqual({
          status: 'accepted',
          group_id: 21,
        });
      });
    });

    it('rechaza la colaboración', async () => {
      const { llamadas } = await render(conPendiente(), 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Rechazar' }));

      await waitFor(() => {
        const respuesta = put(llamadas, 'collaborations/detail.php');
        expect(cuerpoDe(respuesta)).toMatchObject({ status: 'rejected' });
      });
    });

    it('se puede cancelar el modal de aceptación', async () => {
      const { llamadas } = await render(conPendiente(), 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });
      fireEvent.click(screen.getAllByRole('button', { name: 'Cancelar' })[0]);

      await waitFor(() => {
        expect(
          screen.queryByRole('heading', { name: 'Aceptar colaboración' })
        ).not.toBeInTheDocument();
      });
      expect(put(llamadas, 'collaborations/detail.php')).toBeUndefined();
    });

    // ------------------------------------------------- aceptar siempre

    it('ofrece aceptar siempre las de la página que invita, sin marcar', async () => {
      await render(conPendiente(), 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });

      const casilla = screen.getByRole('checkbox', { name: 'Aceptar siempre las de Otra Página' });
      expect(casilla).not.toBeChecked();
      expect(screen.getByText(/se van a aceptar solas, en este mismo grupo/)).toBeInTheDocument();
    });

    it('marcando "siempre" lo manda al aceptar y recarga la lista', async () => {
      const { llamadas } = await render(conPendiente(), 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });
      fireEvent.click(screen.getByRole('checkbox', { name: 'Aceptar siempre las de Otra Página' }));
      const antes = llamadas.filter((l) => l.url.includes('collaborations/automaticas.php')).length;
      fireEvent.click(screen.getByRole('button', { name: 'Aceptar colaboración' }));

      await waitFor(() => {
        expect(cuerpoDe(put(llamadas, 'collaborations/detail.php'))).toEqual({
          status: 'accepted',
          group_id: 20,
          aceptar_siempre: true,
        });
      });
      await waitFor(() => {
        expect(llamadas.filter((l) => l.url.includes('collaborations/automaticas.php')).length).toBeGreaterThan(antes);
      });
    });

    it('la casilla no queda marcada para la próxima invitación', async () => {
      await render(conPendiente(), 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });
      fireEvent.click(screen.getByRole('checkbox', { name: /Aceptar siempre/ }));
      fireEvent.click(screen.getAllByRole('button', { name: 'Cancelar' })[0]);

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      expect(await screen.findByRole('checkbox', { name: /Aceptar siempre/ })).not.toBeChecked();
    });

    it('sin grupos de eventos no ofrece aceptar siempre', async () => {
      await render({ ...conPendiente(), page: pagina({ groups: [] }) }, 'Contenido');

      fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }));
      await screen.findByRole('heading', { name: 'Aceptar colaboración' });

      expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    });
  });

  // ============================== colaboraciones que se aceptan solas

  describe('colaboraciones que acepto automáticamente', () => {
    const reglas = [
      { id: 4, requester_page_id: 30, requester_page_title: 'La Sala', group_title: 'Agenda' },
      { id: 6, requester_page_id: 31, requester_page_title: 'El Club', group_title: 'Agenda' },
    ];

    it('se piden para la página que se está editando', async () => {
      const { llamadas } = await render();

      await waitFor(() => {
        expect(llamadaA(llamadas, 'collaborations/automaticas.php').url).toContain('page_id=5');
      });
    });

    it('se listan en Configuración › Colaboraciones', async () => {
      await render({ automaticas: reglas });

      const sub = screen.getByRole('navigation', { name: 'Configuración' });
      fireEvent.click(within(sub).getByRole('button', { name: 'Colaboraciones' }));

      expect(await screen.findByRole('heading', { name: 'Colaboraciones que acepto automáticamente' })).toBeInTheDocument();
      expect(screen.getByText('La Sala')).toBeInTheDocument();
      expect(screen.getByText('El Club')).toBeInTheDocument();
    });

    it('dejar de aceptar borra la regla y la saca de la lista', async () => {
      const { llamadas } = await render({ automaticas: reglas });
      const sub = screen.getByRole('navigation', { name: 'Configuración' });
      fireEvent.click(within(sub).getByRole('button', { name: 'Colaboraciones' }));

      fireEvent.click(await screen.findByRole('button', { name: 'Dejar de aceptar automáticamente las de La Sala' }));

      await waitFor(() => {
        const del = llamadas.find(
          (l) => l.url.includes('collaborations/automaticas.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=4');
      });
      await waitFor(() => expect(screen.queryByText('La Sala')).not.toBeInTheDocument());
      expect(screen.getByText('El Club')).toBeInTheDocument();
      // No se toca ninguna colaboración ya aceptada.
      expect(llamadas.some((l) => l.url.includes('collaborations/detail.php'))).toBe(false);
    });

    it('si el servidor no deja, avisa y la regla sigue', async () => {
      await render({ automaticas: reglas });
      // Desde acá el DELETE contesta 403.
      const original = global.fetch;
      global.fetch = vi.fn((url, opciones = {}) => (
        opciones.method === 'DELETE'
          ? Promise.resolve({ ok: false, status: 403, json: () => Promise.resolve({ error: 'Forbidden' }) })
          : original(url, opciones)
      ));
      const sub = screen.getByRole('navigation', { name: 'Configuración' });
      fireEvent.click(within(sub).getByRole('button', { name: 'Colaboraciones' }));

      fireEvent.click(await screen.findByRole('button', { name: /La Sala/ }));

      await waitFor(() => expect(window.alert).toHaveBeenCalledWith('Forbidden'));
      expect(screen.getByText('La Sala')).toBeInTheDocument();
    });

    it('?c=colaboraciones abre la solapa', async () => {
      mockearEditor({ automaticas: reglas });
      renderConProviders(<PageEditor />, {
        auth: autenticado(),
        route: '/page/5?c=colaboraciones',
        path: '/page/:id',
      });

      expect(await screen.findByRole('heading', { name: 'Colaboraciones que acepto automáticamente' })).toBeInTheDocument();
    });

    it('en un evento colaborado ofrece dejar de aceptar las de esa página', async () => {
      const { llamadas } = await render({
        automaticas: reglas,
        page: pagina({
          groups: [grupo({
            id: 20,
            type: 'eventos',
            collaborated_events: [{
              id: 300, text: 'Fecha de La Sala', collaboration_id: 9,
              requester_page_id: 30, source_page_title: 'La Sala',
            }, {
              id: 301, text: 'Fecha sin regla', collaboration_id: 10,
              requester_page_id: 99, source_page_title: 'Otra',
            }],
          })],
        }),
      }, 'Contenido');

      expect(await screen.findByText(/Aceptás automáticamente las de La Sala/)).toBeInTheDocument();
      expect(screen.getAllByRole('button', { name: 'Dejar de aceptarlas automáticamente' })).toHaveLength(1);

      fireEvent.click(screen.getByRole('button', { name: 'Dejar de aceptarlas automáticamente' }));

      await waitFor(() => {
        const del = llamadas.find(
          (l) => l.url.includes('collaborations/automaticas.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=4');
      });
      await waitFor(() => expect(screen.queryByText(/Aceptás automáticamente/)).not.toBeInTheDocument());
      // El evento colaborado sigue ahí.
      expect(screen.getByText('Fecha de La Sala')).toBeInTheDocument();
    });
  });

  // ======================================================= administradores

  describe('administradores', () => {
    it('quita un administrador aceptado', async () => {
      const { llamadas } = await render({
        admins: [
          { id: 3, user_id: 11, user_name: 'Beto', user_email: 'beto@test.local', status: 'accepted' },
        ],
      }, 'Administradores');

      fireEvent.click(await screen.findByRole('button', { name: 'Quitar' }));

      await waitFor(() => {
        const del = llamadas.find(
          (l) => l.url.includes('admins/detail.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=3');
      });
    });

    it('cancela una invitación pendiente', async () => {
      const { llamadas } = await render({
        admins: [
          { id: 4, user_id: 12, user_name: null, user_email: 'pend@test.local', status: 'pending' },
        ],
      }, 'Administradores');

      fireEvent.click(await screen.findByRole('button', { name: 'Cancelar' }));

      await waitFor(() => {
        const del = llamadas.find(
          (l) => l.url.includes('admins/detail.php') && l.options.method === 'DELETE'
        );
        expect(del.url).toContain('id=4');
      });
    });
  });
});
