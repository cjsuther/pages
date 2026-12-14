import React from 'react';
import { vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation, useNavigate } from 'react-router';
import App from '../src/App';
import { navegador } from '../src/auth/sesion';
import { conSesion, cuerpoDe, cursoDePrueba, reiniciar, simularApi } from './ayudantes';

beforeEach(reiniciar);

/** Dónde está la app (con el query) y un botón Atrás, como el del navegador. */
function Donde() {
  const location = useLocation();
  const navigate = useNavigate();

  return (
    <>
      <p data-testid="donde">{location.pathname + location.search}</p>
      <button type="button" onClick={() => navigate(-1)}>Atrás del navegador</button>
    </>
  );
}

function abrir(ruta) {
  return render(
    <MemoryRouter initialEntries={[ruta]}>
      <App />
      <Routes><Route path="*" element={<Donde />} /></Routes>
    </MemoryRouter>
  );
}

function ultimo(pedidos, clave) {
  return [...pedidos].reverse().find((p) => p.clave === clave);
}

/** Un YT.Player de mentira (la prueba del video en el editor). */
function simularYouTube() {
  const players = [];
  window.YT = {
    PlayerState: { PLAYING: 1 },
    Player: vi.fn(function Player(elemento, opciones) {
      this.eventos = opciones.events;
      this.getDuration = () => 212;
      players.push(this);
    }),
  };

  return players;
}

function simularVimeo() {
  const players = [];
  window.Vimeo = {
    Player: vi.fn(function Player() {
      this.eventos = {};
      this.on = (nombre, fn) => { this.eventos[nombre] = fn; };
      this.getDuration = () => Promise.resolve(754);
      this.ready = () => Promise.resolve();
      players.push(this);
    }),
  };

  return players;
}

// ================================================================== sesión

describe('entrar al editor', () => {
  it('sin sesión pide entrar con rezon.ar y vuelve al mismo lugar', async () => {
    const ir = vi.spyOn(navegador, 'ir').mockImplementation(() => {});

    abrir('/admin/cursos/3');
    fireEvent.click(screen.getByRole('button', { name: 'Entrar con Rezon.ar' }));

    await waitFor(() => expect(ir).toHaveBeenCalled());
    expect(JSON.parse(sessionStorage.getItem('cursos.pedido-de-entrada')).volverA).toBe('/admin/cursos/3');
  });

  it('la vuelta del SSO canjea el código y sigue al editor', async () => {
    sessionStorage.setItem('cursos.pedido-de-entrada', JSON.stringify({ verificador: 'v', estado: 'e1', volverA: '/admin' }));
    simularApi({ 'GET cursos/admin/paginas.php': { body: { paginas: [] } } });

    abrir('/auth/vuelta?code=abc&state=e1');

    expect(await screen.findByRole('heading', { name: 'Cursos que das' })).toBeInTheDocument();
    expect(screen.getByText(/necesitás una página/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Salir' })).toBeInTheDocument();
  });

  it('si la vuelta no sirve, lo dice y deja probar de nuevo', async () => {
    const ir = vi.spyOn(navegador, 'ir').mockImplementation(() => {});

    abrir('/auth/vuelta?code=abc&state=otro');

    expect(await screen.findByRole('heading', { name: 'No pudimos entrar' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Probar de nuevo' }));
    await waitFor(() => expect(ir).toHaveBeenCalled());
  });

  // Quien venía a comprar un curso vuelve a pedir entrar hacia el curso, no
  // al panel de administración.
  it('probar de nuevo vuelve a pedir entrar hacia donde se iba', async () => {
    const ir = vi.spyOn(navegador, 'ir').mockImplementation(() => {});
    sessionStorage.setItem('cursos.pedido-de-entrada', JSON.stringify({ verificador: 'v', estado: 'e1', volverA: '/c/guitarra' }));

    abrir('/auth/vuelta?error=access_denied&state=e1');

    expect(await screen.findByRole('heading', { name: 'No pudimos entrar' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Probar de nuevo' }));
    await waitFor(() => expect(ir).toHaveBeenCalled());
    expect(JSON.parse(sessionStorage.getItem('cursos.pedido-de-entrada')).volverA).toBe('/c/guitarra');
  });

  it('probar de nuevo no sigue un destino ajeno', async () => {
    vi.spyOn(navegador, 'ir').mockImplementation(() => {});
    sessionStorage.setItem('cursos.pedido-de-entrada', JSON.stringify({ verificador: 'v', estado: 'e1', volverA: '//evil.example' }));

    abrir('/auth/vuelta?code=abc&state=otro');

    fireEvent.click(await screen.findByRole('button', { name: 'Probar de nuevo' }));
    await waitFor(() => expect(sessionStorage.getItem('cursos.pedido-de-entrada')).not.toBeNull());
    expect(JSON.parse(sessionStorage.getItem('cursos.pedido-de-entrada')).volverA).toBe('/');
  });

  it('salir revoca la sesión y vuelve a pedir entrar', async () => {
    conSesion();
    const pedidos = simularApi({ 'GET cursos/admin/paginas.php': { body: { paginas: [] } } });

    abrir('/admin');
    fireEvent.click(await screen.findByRole('button', { name: 'Salir' }));

    expect(await screen.findByRole('button', { name: 'Entrar con Rezon.ar' })).toBeInTheDocument();
    expect(pedidos.some((p) => p.clave === 'POST oauth/revocar.php')).toBe(true);
  });

  it('el inicio lleva al editor', () => {
    abrir('/');

    expect(screen.getByRole('link', { name: 'Armá el tuyo' })).toHaveAttribute('href', '/admin');
  });
});

// ============================================================ mis cursos

describe('/admin', () => {
  const DOS_PAGINAS = { paginas: [{ id: 5, titulo: 'La Sala', url_slug: 'la-sala', cursos: 1 }, { id: 6, titulo: 'Otra', url_slug: 'otra', cursos: 0 }] };

  it('lista sólo las páginas con cursos, con el alta arriba del listado', async () => {
    conSesion();
    const pedidos = simularApi({
      'GET cursos/admin/paginas.php': { body: DOS_PAGINAS },
      'GET cursos/admin/cursos.php': { body: { cursos: [{ id: 3, slug: 'guitarra', titulo: 'Guitarra desde cero', estado: 'publicado', precio: 10000 }] } },
    });

    abrir('/admin');

    const curso = await screen.findByRole('link', { name: /^Guitarra desde cero/ });
    expect(curso).toHaveAttribute('href', '/admin/cursos/3');
    // La vista previa, en otra pestaña.
    const vista = screen.getByRole('link', { name: 'Vista previa de Guitarra desde cero (se abre en otra pestaña)' });
    expect(vista).toHaveAttribute('href', '/c/guitarra');
    expect(vista).toHaveAttribute('target', '_blank');
    expect(vista.getAttribute('rel')).toContain('noopener');
    expect(vista.className).toContain('min-h-[44px]');
    expect(curso).toHaveTextContent('Publicado · $ 10.000');
    expect(screen.getByRole('heading', { level: 2, name: 'La Sala' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'Otra' })).not.toBeInTheDocument();
    expect(screen.queryByText(/Todavía no/)).not.toBeInTheDocument();

    // La página sin cursos ni se consulta.
    const consultadas = pedidos.filter((p) => p.clave === 'GET cursos/admin/cursos.php').map((p) => p.url.searchParams.get('page_id'));
    expect(consultadas).toEqual(['5']);

    // El alta está cerrada y su botón va antes que el listado.
    expect(screen.queryByRole('form', { name: 'Nuevo curso' })).not.toBeInTheDocument();
    const boton = screen.getByRole('button', { name: 'Crear nuevo curso' });
    expect(boton.compareDocumentPosition(curso) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('una página que dice tener cursos pero vuelve vacía tampoco se lista', async () => {
    conSesion();
    simularApi({
      'GET cursos/admin/paginas.php': { body: { paginas: [{ id: 5, titulo: 'La Sala', url_slug: 'la-sala', cursos: 1 }] } },
      'GET cursos/admin/cursos.php': { body: { cursos: [] } },
    });

    abrir('/admin');

    expect(await screen.findByText('Todavía no creaste ningún curso.')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'La Sala' })).not.toBeInTheDocument();
  });

  it('crea el primer curso de una página sin cursos eligiéndola arriba', async () => {
    conSesion();
    const pedidos = simularApi({
      'GET cursos/admin/paginas.php': { body: DOS_PAGINAS },
      'GET cursos/admin/cursos.php': (url) => (url.searchParams.get('page_id') === '5'
        ? { body: { cursos: [{ id: 3, titulo: 'Guitarra desde cero', estado: 'borrador', precio: 0 }] } }
        : { body: cursoDePrueba({ curso: { id: 9, titulo: 'Canto' } }) }),
      'POST cursos/admin/cursos.php': { status: 201, body: cursoDePrueba({ curso: { id: 9, titulo: 'Canto' } }) },
    });

    abrir('/admin');
    expect(await screen.findByRole('link', { name: /^Guitarra desde cero/ })).toHaveTextContent('Borrador · Gratis');

    fireEvent.click(screen.getByRole('button', { name: 'Crear nuevo curso' }));
    const form = screen.getByRole('form', { name: 'Nuevo curso' });
    expect(screen.queryByRole('button', { name: 'Crear nuevo curso' })).not.toBeInTheDocument();

    // Se puede elegir cualquier página que administra, también la que no tiene cursos.
    const pagina = within(form).getByLabelText('Página');
    expect(within(pagina).getAllByRole('option').map((o) => o.textContent)).toEqual(['La Sala', 'Otra']);
    expect(pagina).toHaveValue('5');

    fireEvent.change(pagina, { target: { value: '6' } });
    fireEvent.change(within(form).getByLabelText('Título'), { target: { value: 'Canto' } });
    fireEvent.change(within(form).getByLabelText('Precio (vacío = gratis)'), { target: { value: '5000' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Crear curso' }));

    expect(await screen.findByRole('heading', { level: 1, name: 'Canto' })).toBeInTheDocument();
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/cursos.php'))).toEqual({ page_id: 6, titulo: 'Canto', precio: '5000' });
  });

  it('el alta se puede cancelar y volver a abrir', async () => {
    conSesion();
    simularApi({
      'GET cursos/admin/paginas.php': { body: DOS_PAGINAS },
      'GET cursos/admin/cursos.php': { body: { cursos: [{ id: 3, titulo: 'Guitarra desde cero', estado: 'raro', precio: 0 }] } },
    });

    abrir('/admin');
    expect(await screen.findByRole('link', { name: /^Guitarra desde cero/ })).toHaveTextContent('raro · Gratis');

    fireEvent.click(screen.getByRole('button', { name: 'Crear nuevo curso' }));
    fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));

    expect(screen.queryByRole('form', { name: 'Nuevo curso' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Crear nuevo curso' })).toBeInTheDocument();
  });

  it('sin ningún curso, el alta ya está abierta; con una sola página no pide elegirla', async () => {
    conSesion();
    const pedidos = simularApi({
      'GET cursos/admin/paginas.php': { body: { paginas: [{ id: 5, titulo: 'La Sala', url_slug: 'la-sala', cursos: 0 }] } },
      'POST cursos/admin/cursos.php': { status: 400, body: { error: 'El precio tiene que ser un número igual o mayor que 0.' } },
    });

    abrir('/admin');

    const form = await screen.findByRole('form', { name: 'Nuevo curso' });
    expect(screen.getByText('Todavía no creaste ningún curso.')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'La Sala' })).not.toBeInTheDocument();
    expect(within(form).queryByLabelText('Página')).not.toBeInTheDocument();
    expect(within(form).queryByRole('button', { name: 'Cancelar' })).not.toBeInTheDocument();
    expect(pedidos.some((p) => p.clave === 'GET cursos/admin/cursos.php')).toBe(false);

    fireEvent.change(within(form).getByLabelText('Título'), { target: { value: 'Canto' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Crear curso' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('El precio tiene que ser');
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/cursos.php'))).toEqual({ page_id: 5, titulo: 'Canto', precio: '' });
  });

  it('sin páginas no ofrece crear', async () => {
    conSesion();
    simularApi({ 'GET cursos/admin/paginas.php': { body: { paginas: [] } } });

    abrir('/admin');

    expect(await screen.findByText(/necesitás una página/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Crear nuevo curso' })).not.toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Nuevo curso' })).not.toBeInTheDocument();
  });

  it('si no puede cargar las páginas lo dice', async () => {
    conSesion();
    simularApi({ 'GET cursos/admin/paginas.php': { status: 500, body: { error: 'Error interno' } } });

    abrir('/admin');

    expect(await screen.findByRole('alert')).toHaveTextContent('Error interno');
  });
});

// ============================================================== el editor

function editor(rutas = {}, datos = cursoDePrueba(), ruta = '/admin/cursos/3') {
  conSesion();
  const pedidos = simularApi({
    'GET cursos/admin/cursos.php': { body: datos },
    'GET cursos/admin/materiales.php': { body: { materiales: [] } },
    'GET cursos/admin/alumnos.php': { body: { alumnos: [] } },
    'GET cursos/admin/cuestionarios.php': { body: { cuestionarios: [] } },
    ...rutas,
  });
  abrir(ruta);

  return pedidos;
}

const INFORMACION = '/admin/cursos/3?solapa=informacion';

describe('/admin/cursos/:id', () => {
  it('muestra el curso con su temario y el estado de cada video', async () => {
    editor();

    expect(await screen.findByRole('heading', { level: 1, name: 'Guitarra desde cero' })).toBeInTheDocument();
    expect(document.title).toBe('Editar Guitarra desde cero · Cursos de Rezon.ar');
    const modulo = screen.getByRole('region', { name: 'Módulo Primeros acordes' });
    expect(within(modulo).getByText('La mano izquierda')).toBeInTheDocument();
    expect(within(modulo).getByText('Se ve bien')).toBeInTheDocument();
    expect(within(modulo).getByText('12:34')).toBeInTheDocument();
    expect(within(modulo).getByText('Vista previa')).toBeInTheDocument();
  });

  it('tiene cuatro solapas; por defecto, Contenido', async () => {
    editor();

    const solapas = await screen.findAllByRole('tab');
    expect(solapas.map((t) => t.textContent)).toEqual(['Información', 'Contenido', 'Material', 'Alumnos']);
    expect(screen.getByRole('tab', { name: 'Contenido' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('tabpanel', { name: 'Contenido' })).toBeInTheDocument();
    solapas.forEach((t) => expect(t.className).toContain('min-h-[44px]'));
    // En el celular la fila se desliza de costado.
    expect(screen.getByRole('tablist').className).toContain('overflow-x-auto');
  });

  it('la solapa activa va en la dirección: se puede volver a ella', async () => {
    editor();

    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    expect(screen.getByTestId('donde')).toHaveTextContent('/admin/cursos/3?solapa=alumnos');
    expect(await screen.findByText('Todavía nadie tiene este curso.')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('tab', { name: 'Información' }));
    expect(screen.getByTestId('donde')).toHaveTextContent('/admin/cursos/3?solapa=informacion');
    expect(screen.getByRole('button', { name: 'Guardar datos' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Portada del curso' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Publicación' })).toBeInTheDocument();

    // Atrás vuelve a la solapa anterior.
    fireEvent.click(screen.getByRole('button', { name: 'Atrás del navegador' }));
    expect(await screen.findByRole('tab', { name: 'Alumnos' })).toHaveAttribute('aria-selected', 'true');
  });

  it('entra directo a la solapa de la dirección; una que no existe es Contenido', async () => {
    editor({}, cursoDePrueba(), '/admin/cursos/3?solapa=material');
    expect(await screen.findByRole('tab', { name: 'Material' })).toHaveAttribute('aria-selected', 'true');
    expect(await screen.findByRole('tabpanel', { name: 'Material' })).toBeInTheDocument();
  });

  it('una solapa desconocida abre Contenido', async () => {
    editor({}, cursoDePrueba(), '/admin/cursos/3?solapa=cualquiera');
    expect(await screen.findByRole('tab', { name: 'Contenido' })).toHaveAttribute('aria-selected', 'true');
  });

  it('con el teclado, las flechas pasan de solapa', async () => {
    const desplazar = vi.fn();
    Element.prototype.scrollIntoView = desplazar;
    editor();

    const contenido = await screen.findByRole('tab', { name: 'Contenido' });
    expect(contenido).toHaveAttribute('tabindex', '0');
    expect(screen.getByRole('tab', { name: 'Material' })).toHaveAttribute('tabindex', '-1');
    fireEvent.keyDown(contenido, { key: 'ArrowRight' });
    expect(screen.getByRole('tab', { name: 'Material' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('tab', { name: 'Material' })).toHaveFocus();
    fireEvent.keyDown(screen.getByRole('tab', { name: 'Material' }), { key: 'Home' });
    expect(screen.getByRole('tab', { name: 'Información' })).toHaveAttribute('aria-selected', 'true');
    fireEvent.keyDown(screen.getByRole('tab', { name: 'Información' }), { key: 'ArrowLeft' });
    expect(screen.getByRole('tab', { name: 'Alumnos' })).toHaveAttribute('aria-selected', 'true');
    fireEvent.keyDown(screen.getByRole('tab', { name: 'Alumnos' }), { key: 'End' });
    fireEvent.keyDown(screen.getByRole('tab', { name: 'Alumnos' }), { key: 'a' });
    expect(screen.getByRole('tab', { name: 'Alumnos' })).toHaveAttribute('aria-selected', 'true');
    // La solapa elegida queda a la vista (en el celular, la fila se desliza).
    expect(desplazar).toHaveBeenCalled();
    delete Element.prototype.scrollIntoView;

    // Tocar la solapa que ya está abierta no agrega otra entrada al historial.
    fireEvent.click(screen.getByRole('tab', { name: 'Alumnos' }));
    expect(screen.getByTestId('donde')).toHaveTextContent('/admin/cursos/3?solapa=alumnos');
  });

  it('tiene el botón de vista previa, que abre el curso en otra pestaña', async () => {
    editor();

    const vista = await screen.findByRole('link', { name: 'Vista previa (se abre en otra pestaña)' });
    expect(vista).toHaveAttribute('href', '/c/guitarra');
    expect(vista).toHaveAttribute('target', '_blank');
    expect(vista.getAttribute('rel')).toContain('noopener');
    expect(vista.className).toContain('min-h-[44px]');
  });

  it('un curso ajeno o inexistente', async () => {
    editor({ 'GET cursos/admin/cursos.php': { status: 404, body: { error: 'Curso no encontrado' } } });

    expect(await screen.findByRole('alert')).toHaveTextContent('Curso no encontrado');
    expect(screen.getByRole('link', { name: 'Volver a mis cursos' })).toHaveAttribute('href', '/admin');
  });

  it('guarda los datos del curso', async () => {
    const pedidos = editor({
      'PUT cursos/admin/cursos.php': { body: cursoDePrueba({ curso: { titulo: 'Guitarra para todos', acceso_dias: 365 } }) },
    }, cursoDePrueba(), INFORMACION);

    fireEvent.change(await screen.findByLabelText('Título'), { target: { value: 'Guitarra para todos' } });
    fireEvent.change(screen.getByLabelText('Días de acceso (vacío = para siempre)'), { target: { value: '365' } });
    fireEvent.click(screen.getByLabelText(/las paga quien compra/));
    fireEvent.click(screen.getByRole('button', { name: 'Guardar datos' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Guardado.');
    expect(screen.getByRole('heading', { level: 1, name: 'Guitarra para todos' })).toBeInTheDocument();
    const cuerpo = cuerpoDe(ultimo(pedidos, 'PUT cursos/admin/cursos.php'));
    expect(cuerpo).toMatchObject({ titulo: 'Guitarra para todos', acceso_dias: '365', cargos_al_comprador: true, precio: '10000' });
    expect(cuerpo.permitir_adelantar).toBe(false);
  });

  it('por defecto los alumnos no adelantan los videos; se puede permitir', async () => {
    const pedidos = editor({ 'PUT cursos/admin/cursos.php': { body: cursoDePrueba({ curso: { permitir_adelantar: true } }) } }, cursoDePrueba(), INFORMACION);

    const casilla = await screen.findByLabelText('Dejar que los alumnos adelanten los videos');
    expect(casilla).not.toBeChecked();
    fireEvent.click(casilla);
    fireEvent.click(screen.getByRole('button', { name: 'Guardar datos' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Guardado.');
    expect(cuerpoDe(ultimo(pedidos, 'PUT cursos/admin/cursos.php')).permitir_adelantar).toBe(true);
  });

  it('un error al guardar los datos se muestra', async () => {
    editor({ 'PUT cursos/admin/cursos.php': { status: 409, body: { error: 'Ya hay un curso con esa dirección.' } } }, cursoDePrueba(), INFORMACION);

    fireEvent.click(await screen.findByRole('button', { name: 'Guardar datos' }));

    expect(await screen.findByText('Ya hay un curso con esa dirección.')).toBeInTheDocument();
  });

  it('publica y despublica', async () => {
    const pedidos = editor({
      'POST cursos/admin/publicar.php': (url, opciones) => ({
        body: cursoDePrueba({ curso: { estado: JSON.parse(opciones.body).estado } }),
      }),
    }, cursoDePrueba(), INFORMACION);

    fireEvent.click(await screen.findByRole('button', { name: 'Publicar' }));
    expect(await screen.findByRole('button', { name: 'Despublicar' })).toBeInTheDocument();
    expect(screen.getByText('https://cursos.rezon.ar/c/guitarra')).toBeInTheDocument();
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/publicar.php'))).toEqual({ id: 3, estado: 'publicado' });

    fireEvent.click(screen.getByRole('button', { name: 'Despublicar' }));
    expect(await screen.findByRole('button', { name: 'Publicar' })).toBeInTheDocument();
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/publicar.php'))).toEqual({ id: 3, estado: 'borrador' });
  });

  it('si no se puede publicar, dice por qué', async () => {
    editor({ 'POST cursos/admin/publicar.php': { status: 409, body: { error: 'El curso tiene que tener al menos una lección para publicarse.' } } }, cursoDePrueba(), INFORMACION);

    fireEvent.click(await screen.findByRole('button', { name: 'Publicar' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('al menos una lección');
  });
});

describe('portada', () => {
  const PORTADA = 'https://rezon.ar/api/uploads/abc_1.png';

  function imagen(nombre, bytes, tipo = 'image/png') {
    const f = new File(['x'], nombre, { type: tipo });
    Object.defineProperty(f, 'size', { value: bytes });

    return f;
  }

  it('no hay campo para pegar el link de una imagen', async () => {
    editor({}, cursoDePrueba(), INFORMACION);

    await screen.findByRole('region', { name: 'Portada del curso' });
    expect(screen.queryByLabelText(/link de la portada/i)).not.toBeInTheDocument();
    expect(screen.queryByRole('textbox', { name: /portada/i })).not.toBeInTheDocument();
  });

  it('sube la portada a rezon.ar, la muestra y la saca', async () => {
    const pedidos = editor({
      'POST cursos/admin/portada.php': { body: cursoDePrueba({ curso: { portada_url: PORTADA } }) },
      'DELETE cursos/admin/portada.php': { body: cursoDePrueba() },
    }, cursoDePrueba(), INFORMACION);

    const portada = await screen.findByRole('region', { name: 'Portada del curso' });
    expect(within(portada).getByText('Todavía no tiene portada.')).toBeInTheDocument();
    fireEvent.change(within(portada).getByLabelText('Subir portada'), { target: { files: [imagen('tapa.png', 200 * 1024)] } });

    expect(await within(portada).findByRole('status')).toHaveTextContent('Portada guardada.');
    expect(within(portada).getByRole('img', { name: 'Portada actual' })).toHaveAttribute('src', PORTADA);
    const subida = ultimo(pedidos, 'POST cursos/admin/portada.php');
    expect(subida.url.searchParams.get('course_id')).toBe('3');
    expect(subida.opciones.body.get('imagen').name).toBe('tapa.png');

    fireEvent.click(within(portada).getByRole('button', { name: 'Sacar portada' }));
    expect(await within(portada).findByText('Portada quitada.')).toBeInTheDocument();
    expect(within(portada).queryByRole('img')).not.toBeInTheDocument();
    expect(ultimo(pedidos, 'DELETE cursos/admin/portada.php').url.searchParams.get('course_id')).toBe('3');
  });

  it.each([
    ['algo que no es imagen', imagen('tapa.pdf', 1000, 'application/pdf'), 'JPG, PNG, GIF o WebP'],
    ['un SVG', imagen('tapa.svg', 1000, 'image/svg+xml'), 'JPG, PNG, GIF o WebP'],
    ['más de 600 KB', imagen('tapa.jpg', 600 * 1024 + 1, 'image/jpeg'), '600 KB'],
    ['un archivo vacío', imagen('tapa.png', 0), 'vacía'],
  ])('no sube %s', async (_, elegido, mensaje) => {
    const pedidos = editor({}, cursoDePrueba(), INFORMACION);

    const portada = await screen.findByRole('region', { name: 'Portada del curso' });
    fireEvent.change(within(portada).getByLabelText('Subir portada'), { target: { files: [elegido] } });

    expect(await within(portada).findByRole('alert')).toHaveTextContent(mensaje);
    expect(pedidos.some((p) => p.clave === 'POST cursos/admin/portada.php')).toBe(false);
  });

  it('sin imagen elegida no hace nada más que pedirla, y muestra el error del servidor', async () => {
    editor({ 'POST cursos/admin/portada.php': { status: 400, body: { error: 'La imagen llegó incompleta o dañada.' } } }, cursoDePrueba(), INFORMACION);

    const portada = await screen.findByRole('region', { name: 'Portada del curso' });
    fireEvent.change(within(portada).getByLabelText('Subir portada'), { target: { files: [] } });
    expect(await within(portada).findByRole('alert')).toHaveTextContent('Elegí una imagen.');

    fireEvent.change(within(portada).getByLabelText('Subir portada'), { target: { files: [imagen('tapa.png', 1000)] } });
    expect(await within(portada).findByText('La imagen llegó incompleta o dañada.')).toBeInTheDocument();
  });

  it('con portada, el botón dice cambiar', async () => {
    editor({}, cursoDePrueba({ curso: { portada_url: PORTADA } }), INFORMACION);

    const portada = await screen.findByRole('region', { name: 'Portada del curso' });
    expect(within(portada).getByLabelText('Cambiar portada')).toBeInTheDocument();
  });
});

describe('módulos y lecciones', () => {
  const dosModulos = () => cursoDePrueba({
    modulos: [
      { id: 8, titulo: 'Uno', orden: 0, lecciones: [] },
      { id: 9, titulo: 'Dos', orden: 1, lecciones: [] },
    ],
  });

  it('agrega, renombra, mueve y borra módulos', async () => {
    const vacio = cursoDePrueba({ modulos: [] });
    const pedidos = editor({
      'POST cursos/admin/modulos.php': { status: 201, body: { id: 8, ...dosModulos() } },
      'PUT cursos/admin/modulos.php': { body: dosModulos() },
      'DELETE cursos/admin/modulos.php': { body: vacio },
    }, vacio);

    expect(await screen.findByText(/Empezá por un módulo/)).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Título del nuevo módulo'), { target: { value: 'Uno' } });
    fireEvent.click(screen.getByRole('button', { name: 'Agregar módulo' }));
    expect(await screen.findByRole('region', { name: 'Módulo Uno' })).toBeInTheDocument();
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/modulos.php'))).toEqual({ course_id: 3, titulo: 'Uno' });

    fireEvent.click(screen.getByRole('button', { name: 'Renombrar Dos' }));
    fireEvent.change(screen.getByLabelText('Nuevo nombre del módulo'), { target: { value: 'Segundo' } });
    fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(cuerpoDe(ultimo(pedidos, 'PUT cursos/admin/modulos.php'))).toEqual({ titulo: 'Segundo' }));
    expect(ultimo(pedidos, 'PUT cursos/admin/modulos.php').url.searchParams.get('id')).toBe('9');

    expect(screen.getByRole('button', { name: 'Subir Uno' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Bajar Dos' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Bajar Uno' }));
    await waitFor(() => {
      const ordenes = pedidos.filter((p) => p.clave === 'PUT cursos/admin/modulos.php' && cuerpoDe(p).orden !== undefined);
      expect(ordenes.map((p) => [p.url.searchParams.get('id'), cuerpoDe(p).orden])).toEqual([['9', 0], ['8', 1]]);
    });

    fireEvent.click(screen.getByRole('button', { name: 'Borrar Uno' }));
    fireEvent.click(screen.getByRole('button', { name: 'No' }));
    fireEvent.click(screen.getByRole('button', { name: 'Borrar Uno' }));
    fireEvent.click(screen.getByRole('button', { name: 'Sí, borrar' }));
    expect(await screen.findByText(/Empezá por un módulo/)).toBeInTheDocument();
    expect(ultimo(pedidos, 'DELETE cursos/admin/modulos.php').url.searchParams.get('id')).toBe('8');
  });

  it('un error de la API se muestra arriba del temario', async () => {
    editor({ 'DELETE cursos/admin/lecciones.php': { status: 404, body: { error: 'Lección no encontrada' } } });

    fireEvent.click(await screen.findByRole('button', { name: 'Borrar Lectura' }));
    fireEvent.click(screen.getByRole('button', { name: 'Sí, borrar' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Lección no encontrada');
  });

  it('mueve lecciones dentro del módulo', async () => {
    const pedidos = editor({ 'PUT cursos/admin/lecciones.php': { body: cursoDePrueba() } });

    fireEvent.click(await screen.findByRole('button', { name: 'Subir Lectura' }));

    await waitFor(() => {
      const ordenes = pedidos.filter((p) => p.clave === 'PUT cursos/admin/lecciones.php');
      expect(ordenes.map((p) => [p.url.searchParams.get('id'), cuerpoDe(p).orden])).toEqual([['22', 0], ['21', 1]]);
    });
  });

  it('agrega una lección de video: prueba el link, lo ve andar y lo guarda probado', async () => {
    const players = simularYouTube();
    const conNueva = cursoDePrueba();
    conNueva.modulos[0].lecciones.push({
      id: 30, titulo: 'Clase de muestra', tipo: 'video', orden: 2, vista_previa: false, duracion_seg: null, contenido: '',
      video: { proveedor: 'youtube', id: 'dQw4w9WgXcQ', hash: null, estado: 'sin_verificar', url: 'https://youtu.be/dQw4w9WgXcQ', error: 'sin_respuesta', mensaje: 'No pudimos comprobar' },
    });
    const pedidos = editor({
      'POST cursos/admin/verificar-video.php': {
        body: {
          video: { proveedor: 'youtube', id: 'dQw4w9WgXcQ', hash: null, url: 'https://youtu.be/dQw4w9WgXcQ' },
          verificacion: { estado: 'sin_verificar', error: 'sin_respuesta', mensaje: 'No pudimos comprobar el video: el servicio no respondió.' },
        },
      },
      'POST cursos/admin/lecciones.php': { status: 201, body: { id: 30, ...conNueva } },
      'POST cursos/admin/probar-video.php': { body: conNueva },
    });

    fireEvent.click(await screen.findByRole('button', { name: 'Agregar lección' }));
    const form = screen.getByRole('form', { name: 'Nueva lección' });
    fireEvent.change(within(form).getByLabelText('Título de la lección'), { target: { value: 'Clase de muestra' } });
    fireEvent.change(within(form).getByLabelText('Link del video (YouTube o Vimeo)'), { target: { value: 'youtu.be/dQw4w9WgXcQ' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Probar' }));

    expect(await within(form).findByText(/el servicio no respondió/)).toBeInTheDocument();
    expect(within(form).getByTitle('Vista previa del video')).toBeInTheDocument();
    // Curso pago con YouTube fuera de la vista previa: se advierte.
    expect(within(form).getByText(/YouTube no permite cobrar/)).toBeInTheDocument();
    expect(within(form).getByText('¿Dónde subo mis videos?')).toBeInTheDocument();

    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.onStateChange({ data: 1 }));
    expect(await within(form).findByText('El video se reproduce bien.')).toBeInTheDocument();

    fireEvent.click(within(form).getByRole('button', { name: 'Guardar lección' }));

    await waitFor(() => expect(ultimo(pedidos, 'POST cursos/admin/probar-video.php')).toBeDefined());
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/lecciones.php'))).toEqual({
      module_id: 8, titulo: 'Clase de muestra', tipo: 'video', contenido: '', vista_previa: false, video: 'youtu.be/dQw4w9WgXcQ',
    });
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/probar-video.php'))).toEqual({
      leccion_id: 30, video_id: 'dQw4w9WgXcQ', ok: true, duracion_seg: 212,
    });
    await waitFor(() => expect(screen.queryByRole('form', { name: 'Nueva lección' })).not.toBeInTheDocument());
  });

  it('un link inválido se explica y no deja vista previa', async () => {
    editor({ 'POST cursos/admin/verificar-video.php': { status: 400, body: { error: 'Pegá el link de un video, no de una lista de reproducción.' } } });

    fireEvent.click(await screen.findByRole('button', { name: 'Agregar lección' }));
    fireEvent.change(screen.getByLabelText('Link del video (YouTube o Vimeo)'), { target: { value: 'https://www.youtube.com/playlist?list=PL1' } });
    fireEvent.click(screen.getByRole('button', { name: 'Probar' }));

    expect(await screen.findByText(/no de una lista/)).toBeInTheDocument();
    expect(screen.queryByTitle('Vista previa del video')).not.toBeInTheDocument();
  });

  it('al probar el video ya guardado, la prueba se anota enseguida', async () => {
    const players = simularVimeo();
    const roto = cursoDePrueba();
    roto.modulos[0].lecciones[0].video = { ...roto.modulos[0].lecciones[0].video, estado: 'no_disponible', mensaje: 'El video no permite verse en cursos.rezon.ar.' };
    const pedidos = editor({ 'POST cursos/admin/probar-video.php': { body: roto } });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar La mano izquierda' }));
    const form = screen.getByRole('form', { name: 'Editar La mano izquierda' });
    expect(within(form).getByLabelText('Link del video (YouTube o Vimeo)')).toHaveValue('https://vimeo.com/123456789/abcdef1234');

    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.error({ name: 'PrivacyError' }));

    await waitFor(() => expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/probar-video.php'))).toEqual({
      leccion_id: 21, video_id: '123456789', ok: false, motivo: 'dominio',
    }));
    expect(await screen.findByText('No se ve')).toBeInTheDocument();
    // El editor sigue abierto para que lo arregle.
    expect(screen.getByRole('form', { name: 'Editar La mano izquierda' })).toBeInTheDocument();
  });

  it('cambia una lección a texto y la guarda sin video', async () => {
    const pedidos = editor({ 'PUT cursos/admin/lecciones.php': { body: cursoDePrueba() } });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar La mano izquierda' }));
    fireEvent.change(screen.getByLabelText('Tipo'), { target: { value: 'texto' } });
    fireEvent.change(screen.getByLabelText('Texto de la lección'), { target: { value: 'Todo en texto' } });
    fireEvent.click(screen.getByLabelText(/Vista previa gratuita/));
    fireEvent.click(screen.getByRole('button', { name: 'Guardar lección' }));

    await waitFor(() => expect(cuerpoDe(ultimo(pedidos, 'PUT cursos/admin/lecciones.php'))).toEqual({
      titulo: 'La mano izquierda', tipo: 'texto', contenido: 'Todo en texto', vista_previa: true, video: null,
    }));
  });

  it('un error al guardar la lección se muestra y se puede cancelar', async () => {
    editor({ 'PUT cursos/admin/lecciones.php': { status: 400, body: { error: 'Por ahora aceptamos videos de YouTube o de Vimeo.' } } });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar Lectura' }));
    fireEvent.click(screen.getByRole('button', { name: 'Guardar lección' }));
    expect(await screen.findByText('Por ahora aceptamos videos de YouTube o de Vimeo.')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
    expect(screen.queryByRole('form', { name: 'Editar Lectura' })).not.toBeInTheDocument();
  });
});

describe('materiales', () => {
  function archivo(nombre, bytes, tipo = 'application/pdf') {
    const f = new File(['x'], nombre, { type: tipo });
    Object.defineProperty(f, 'size', { value: bytes });

    return f;
  }

  it('lista, sube con su lección, baja y borra', async () => {
    const material = { id: 1, leccion_id: 21, nombre: 'Acordes.pdf', bytes: 2048, tipo: 'application/pdf', creado_en: '2026-12-09' };
    const pedidos = editor({
      'POST cursos/admin/materiales.php': { status: 201, body: { materiales: [material] } },
      'DELETE cursos/admin/materiales.php': { body: { materiales: [] } },
      'GET cursos/material.php': { archivo: 'pdf' },
    });
    URL.createObjectURL = vi.fn(() => 'blob:material');
    URL.revokeObjectURL = vi.fn();
    const clicks = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    fireEvent.click(await screen.findByRole('tab', { name: 'Material' }));
    expect(await screen.findByText('Todavía no hay materiales.')).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('¿De qué lección?'), { target: { value: '21' } });
    fireEvent.change(screen.getByLabelText('Archivo'), { target: { files: [archivo('Acordes.pdf', 2048)] } });
    fireEvent.click(screen.getByRole('button', { name: 'Subir material' }));

    expect(await screen.findByText('Acordes.pdf')).toBeInTheDocument();
    expect(screen.getByText('2 KB')).toBeInTheDocument();
    expect(screen.getByText('· La mano izquierda')).toBeInTheDocument();
    const subida = ultimo(pedidos, 'POST cursos/admin/materiales.php');
    expect(subida.url.searchParams.get('course_id')).toBe('3');
    expect(subida.url.searchParams.get('leccion_id')).toBe('21');
    expect(subida.opciones.body.get('archivo').name).toBe('Acordes.pdf');

    fireEvent.click(screen.getByRole('button', { name: 'Bajar Acordes.pdf' }));
    await waitFor(() => expect(clicks).toHaveBeenCalled());
    expect(ultimo(pedidos, 'GET cursos/material.php').url.searchParams.get('id')).toBe('1');

    fireEvent.click(screen.getByRole('button', { name: 'Borrar Acordes.pdf' }));
    expect(await screen.findByText('Todavía no hay materiales.')).toBeInTheDocument();
  });

  it.each([
    ['un video', archivo('Clase 1.mp4', 1000, 'video/mp4'), 'YouTube o Vimeo'],
    ['un video sin extensión', archivo('clase', 1000, 'video/quicktime'), 'YouTube o Vimeo'],
    ['algo de más de 20 MB', archivo('libro.pdf', 21 * 1024 * 1024), '20 MB'],
    ['un archivo vacío', archivo('vacio.pdf', 0), 'vacío'],
  ])('no sube %s', async (_, elegido, mensaje) => {
    const pedidos = editor();

    fireEvent.click(await screen.findByRole('tab', { name: 'Material' }));
    await screen.findByText('Todavía no hay materiales.');
    fireEvent.change(screen.getByLabelText('Archivo'), { target: { files: [elegido] } });
    fireEvent.click(screen.getByRole('button', { name: 'Subir material' }));

    expect(await screen.findByRole('alert')).toHaveTextContent(mensaje);
    expect(pedidos.some((p) => p.clave === 'POST cursos/admin/materiales.php')).toBe(false);
  });

  it('sin archivo elegido lo pide, y muestra los errores del servidor', async () => {
    editor({ 'POST cursos/admin/materiales.php': { status: 409, body: { error: 'Los materiales del curso no pueden pasar de 200 MB entre todos.' } } });

    fireEvent.click(await screen.findByRole('tab', { name: 'Material' }));
    await screen.findByText('Todavía no hay materiales.');
    fireEvent.click(screen.getByRole('button', { name: 'Subir material' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Elegí un archivo.');

    fireEvent.change(screen.getByLabelText('Archivo'), { target: { files: [archivo('a.pdf', 5 * 1024 * 1024)] } });
    fireEvent.click(screen.getByRole('button', { name: 'Subir material' }));
    expect(await screen.findByText(/200 MB entre todos/)).toBeInTheDocument();
  });
});

describe('alumnos', () => {
  it('lista a los alumnos con su avance y baja el Excel', async () => {
    const pedidos = editor({
      'GET cursos/admin/alumnos.php': (url) => (url.searchParams.get('formato') === 'excel'
        ? { archivo: 'xlsx' }
        : {
          body: {
            alumnos: [
              { id: 1, nombre: 'Alumno Uno', email: 'alumno@test.local', origen: 'compra', estado: 'vigente', otorgado_en: '2026-12-01 10:00:00', vence_en: null, completadas: 1, lecciones: 2 },
              { id: 2, nombre: null, email: 'otra@test.local', origen: 'manual', estado: 'revocado', otorgado_en: '2026-11-01 10:00:00', vence_en: '2027-11-01 10:00:00', completadas: 0, lecciones: 2 },
            ],
          },
        }),
    });
    URL.createObjectURL = vi.fn(() => 'blob:excel');
    URL.revokeObjectURL = vi.fn();
    const clicks = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));

    expect(await screen.findByText('Alumno Uno')).toBeInTheDocument();
    expect(screen.getByText('1 con acceso vigente de 2.')).toBeInTheDocument();
    expect(screen.getByText('Vigente · Compra')).toBeInTheDocument();
    expect(screen.getByText('Revocado · Manual')).toBeInTheDocument();
    expect(screen.getByText('De por vida')).toBeInTheDocument();
    expect(screen.getByText('01/11/2027')).toBeInTheDocument();
    expect(screen.getByText('1 de 2')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Bajar Excel' }));
    await waitFor(() => expect(clicks).toHaveBeenCalled());
    expect(ultimo(pedidos, 'GET cursos/admin/alumnos.php').url.searchParams.get('formato')).toBe('excel');
  });

  it('abre lo que contestó cada alumno: intento por intento y pregunta por pregunta', async () => {
    const alumno = {
      id: 1, user_id: 7, nombre: 'Alumno Uno', email: 'alumno@test.local', origen: 'compra', estado: 'vigente',
      otorgado_en: '2026-12-01 10:00:00', vence_en: null, completadas: 1, lecciones: 2,
      evaluaciones: [{ cuestionario_id: 60, titulo: 'Parcial 1', intentos: 2, permitidos: null, aprobado: true, bloqueado: false, mejor_puntaje: 100 }],
      preguntas: { total: 1, respondidas: 1, acertadas: 0 },
    };
    const pedidos = editor({
      'GET cursos/admin/alumnos.php': { body: { alumnos: [alumno] } },
      'GET cursos/admin/respuestas.php': {
        body: {
          cuestionarios: [
            {
              cuestionario_id: 50, tipo: 'pregunta', titulo: null, leccion_id: 21, leccion_titulo: 'La mano izquierda', segundo: 80,
              estado: { resuelto: true },
              intentos: [{
                numero: 1, fecha: '2026-12-10 14:05:33', correctas: 0, total: 1, puntaje: 0, aprobado: false,
                respuestas: [{ pregunta_id: 1, tipo: 'opcion_multiple', enunciado: '¿Qué nota es?', opciones: ['Do', 'Re', 'Mi'], respuesta: 2, respuesta_correcta: 1, acerto: false, modificada: false }],
              }],
            },
            {
              cuestionario_id: 60, tipo: 'evaluacion', titulo: 'Parcial 1', leccion_id: 22, leccion_titulo: 'Parcial', segundo: null,
              estado: { aprobado: true },
              intentos: [
                {
                  numero: 1, fecha: '2026-12-10 15:00:00', correctas: 1, total: 2, puntaje: 50, aprobado: false,
                  respuestas: [
                    { pregunta_id: 2, tipo: 'verdadero_falso', enunciado: '¿Es mayor?', opciones: null, respuesta: false, respuesta_correcta: true, acerto: false, modificada: false },
                    { pregunta_id: 9, tipo: null, enunciado: null, opciones: null, respuesta: 1, respuesta_correcta: null, acerto: true, modificada: true },
                  ],
                },
                {
                  numero: 2, fecha: '2026-12-11 09:30:00', correctas: 2, total: 2, puntaje: 100, aprobado: true,
                  respuestas: [{ pregunta_id: 2, tipo: 'verdadero_falso', enunciado: '¿Es mayor?', opciones: null, respuesta: true, respuesta_correcta: true, acerto: true, modificada: false }],
                },
              ],
            },
            { cuestionario_id: 70, tipo: 'evaluacion', titulo: 'Final', leccion_id: 23, leccion_titulo: 'Cierre', segundo: null, estado: {}, intentos: [] },
          ],
        },
      },
    });

    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Ver respuestas de Alumno Uno' }));

    expect(screen.getByTestId('donde')).toHaveTextContent('/admin/cursos/3?solapa=alumnos&alumno=7');
    const titulo = await screen.findByRole('heading', { level: 2, name: 'Respuestas de Alumno Uno' });
    expect(titulo).toHaveFocus();
    expect(ultimo(pedidos, 'GET cursos/admin/respuestas.php').url.searchParams.get('user_id')).toBe('7');

    // La placa del video: qué eligió, cuál era la correcta.
    const placa = await screen.findByRole('region', { name: 'La mano izquierda' });
    expect(within(placa).getByText('Pregunta del video, en 1:20 · La mano izquierda')).toBeInTheDocument();
    expect(within(placa).getByText('10/12/2026 14:05')).toBeInTheDocument();
    expect(within(placa).getByText(/¿Qué nota es\?/)).toBeInTheDocument();
    expect(within(placa).getByText('Mi')).toBeInTheDocument();
    expect(within(placa).getByText('Re')).toBeInTheDocument();
    expect(within(placa).getAllByText('No acertó').length).toBeGreaterThan(0);

    // La evaluación: cada intento con su puntaje; el último, abierto.
    const parcial = screen.getByRole('region', { name: 'Parcial 1' });
    expect(within(parcial).getByText('50 % · No aprobado')).toBeInTheDocument();
    expect(within(parcial).getByText('100 % · Aprobado')).toBeInTheDocument();
    const [primero, segundo] = parcial.querySelectorAll('details');
    expect(primero.open).toBe(false);
    expect(segundo.open).toBe(true);
    expect(within(primero).getByText('Falso')).toBeInTheDocument();
    expect(within(primero).getByText('Esta pregunta se cambió después: no tenemos su texto.', { exact: false })).toBeInTheDocument();

    expect(within(screen.getByRole('region', { name: 'Final' })).getByText('Todavía no la contestó.')).toBeInTheDocument();

    // Volver a la lista.
    fireEvent.click(screen.getByRole('button', { name: 'Volver a la lista' }));
    expect(await screen.findByText('Alumno Uno')).toBeInTheDocument();
    expect(screen.getByTestId('donde')).toHaveTextContent('/admin/cursos/3?solapa=alumnos');
  });

  it('el detalle de un alumno se abre desde la dirección, y si falla lo dice', async () => {
    editor({
      'GET cursos/admin/alumnos.php': { body: { alumnos: [{
        id: 1, user_id: 7, nombre: null, email: 'alumno@test.local', origen: 'compra', estado: 'vigente',
        otorgado_en: '2026-12-01 10:00:00', vence_en: null, completadas: 0, lecciones: 2, evaluaciones: [], preguntas: { total: 1, respondidas: 0, acertadas: 0 },
      }] } },
      'GET cursos/admin/respuestas.php': { status: 500, body: { error: 'Error interno' } },
    }, cursoDePrueba(), '/admin/cursos/3?solapa=alumnos&alumno=7');

    expect(await screen.findByRole('heading', { level: 2, name: 'Respuestas de alumno@test.local' })).toBeInTheDocument();
    expect(await screen.findByRole('alert')).toHaveTextContent('Error interno');
  });

  it('sin alumnos, o si falla, lo dice', async () => {
    editor();
    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    expect(await screen.findByText('Todavía nadie tiene este curso.')).toBeInTheDocument();
  });

  it('un error al cargar la lista se muestra', async () => {
    editor({ 'GET cursos/admin/alumnos.php': { status: 500, body: { error: 'Error interno' } } });
    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Error interno');
  });
});
