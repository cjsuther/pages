import React from 'react';
import { vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import App from '../src/App';
import { conSesion, cuerpoDe, reiniciar, simularApi, simularVimeo, simularYouTube } from './ayudantes';

beforeEach(reiniciar);
afterEach(() => {
  document.head.querySelectorAll('script').forEach((s) => s.remove());
});

function Donde() {
  const location = useLocation();

  return <p data-testid="donde">{location.pathname}</p>;
}

function abrir(ruta) {
  return render(
    <MemoryRouter initialEntries={[ruta]}>
      <App />
      <Routes><Route path="*" element={<Donde />} /></Routes>
    </MemoryRouter>
  );
}

const esperar = () => act(() => new Promise((r) => { setTimeout(r, 0); }));

/** Un curso como lo devuelve cursos/curso.php. */
function curso(cambios = {}) {
  return {
    curso: {
      id: 3, slug: 'guitarra', titulo: 'Guitarra desde cero', descripcion: 'Aprendé a tocar.\n\nDesde cero.',
      portada_url: null, estado: 'publicado', acceso_dias: null,
    },
    acceso: { vence_en: null, otorgado_en: '2026-12-01 10:00:00' },
    creador: false,
    materiales: [],
    compra: null,
    modulos: [
      {
        id: 8, titulo: 'Primeros acordes', orden: 0,
        lecciones: [
          { id: 21, titulo: 'La mano izquierda', tipo: 'video', orden: 0, vista_previa: false, duracion_seg: 600, segundos_vistos: 0, completada: true },
          { id: 22, titulo: 'Rasgueo', tipo: 'video', orden: 1, vista_previa: true, duracion_seg: 300, segundos_vistos: 120, completada: false },
          { id: 23, titulo: 'Lectura', tipo: 'texto', orden: 2, vista_previa: false, duracion_seg: null, segundos_vistos: 0, completada: false },
        ],
      },
    ],
    ...cambios,
  };
}

function leccion(cambios = {}) {
  return {
    id: 22, titulo: 'Rasgueo', tipo: 'video', orden: 1, vista_previa: true, duracion_seg: 300,
    contenido: 'Mirá la mano derecha.', segundos_vistos: 120, completada: false, materiales: [], curso_slug: 'guitarra',
    // Los tests saltan por el video para ir rápido; los de adelantar lo apagan.
    permitir_adelantar: true,
    video: { proveedor: 'youtube', id: 'dQw4w9WgXcQ', hash: null, estado: 'ok' },
    ...cambios,
  };
}

describe('mis cursos', () => {
  it('pide entrar con Rezon.ar', () => {
    abrir('/mis-cursos');

    expect(screen.getByRole('button', { name: 'Entrar con Rezon.ar' })).toBeInTheDocument();
  });

  it('lista los cursos con su avance y hasta cuándo se ven', async () => {
    conSesion();
    simularApi({
      'GET cursos/mis-cursos.php': {
        body: {
          cursos: [
            { id: 3, slug: 'guitarra', titulo: 'Guitarra desde cero', pagina: 'La Escuela', portada_url: 'https://rezon.ar/p.jpg', vence_en: null, lecciones: 4, completadas: 1 },
            { id: 4, slug: 'canto', titulo: 'Canto', pagina: null, portada_url: null, vence_en: '2027-01-15 10:00:00', lecciones: 0, completadas: 0 },
          ],
        },
      },
    });

    abrir('/mis-cursos');

    const guitarra = await screen.findByRole('link', { name: /Guitarra desde cero/ });
    expect(guitarra).toHaveAttribute('href', '/c/guitarra');
    expect(within(guitarra).getByText('1 de 4 lecciones · 25%')).toBeInTheDocument();
    expect(within(guitarra).getByText('Acceso para siempre.')).toBeInTheDocument();
    expect(screen.getByText('Tu acceso vence el 15/01/2027.')).toBeInTheDocument();
    expect(document.title).toBe('Mis cursos · Cursos de Rezon.ar');
    // El marco lleva a los cursos del alumno y a los que da.
    expect(screen.getByRole('link', { name: 'Mis cursos' })).toHaveAttribute('href', '/mis-cursos');
    expect(screen.getByRole('link', { name: 'Administrar cursos' })).toHaveAttribute('href', '/admin');
  });

  it('sin cursos lo explica', async () => {
    conSesion();
    simularApi({ 'GET cursos/mis-cursos.php': { body: { cursos: [] } } });

    abrir('/mis-cursos');

    expect(await screen.findByText('Todavía no tenés cursos.')).toBeInTheDocument();
  });

  it('si la API falla, lo dice', async () => {
    conSesion();
    simularApi({ 'GET cursos/mis-cursos.php': { status: 500, body: { error: 'Se cayó.' } } });

    abrir('/mis-cursos');

    expect(await screen.findByRole('alert')).toHaveTextContent('Se cayó.');
  });
});

describe('el curso', () => {
  it('con acceso: temario con lo completado, seguir donde quedó y los materiales', async () => {
    conSesion();
    simularApi({
      'GET cursos/curso.php': { body: curso({ materiales: [{ id: 5, leccion_id: null, nombre: 'programa.pdf', bytes: 2048, tipo: 'application/pdf' }] }) },
    });

    abrir('/c/guitarra');

    expect(await screen.findByRole('heading', { level: 1, name: 'Guitarra desde cero' })).toBeInTheDocument();
    expect(screen.getByText('Desde cero.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Seguir el curso' })).toHaveAttribute('href', '/c/guitarra/leccion/22');
    expect(screen.getByText('1 de 3 lecciones · 33%')).toBeInTheDocument();
    expect(screen.getByLabelText('Completada')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Bajar programa.pdf' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Comprar/ })).not.toBeInTheDocument();
    expect(document.title).toBe('Guitarra desde cero · Cursos de Rezon.ar');
  });

  it('sin comprarlo: la vista previa y dónde comprarlo; el resto bloqueado', async () => {
    conSesion();
    const datos = curso({ acceso: null, compra: { precio: 10000, url: 'https://rezon.ar/producto/40' } });
    datos.modulos[0].lecciones.forEach((l) => { l.completada = false; l.segundos_vistos = 0; });
    simularApi({ 'GET cursos/curso.php': { body: datos } });

    abrir('/c/guitarra');

    const comprar = await screen.findByRole('link', { name: 'Comprar el curso · $ 10.000' });
    expect(comprar).toHaveAttribute('href', 'https://rezon.ar/producto/40');
    expect(screen.getByRole('link', { name: 'Ver la vista previa' })).toHaveAttribute('href', '/c/guitarra/leccion/22');
    expect(screen.getByText('Vista previa gratis')).toBeInTheDocument();
    expect(screen.getAllByLabelText('Bloqueada')).toHaveLength(2);
    expect(screen.queryByRole('link', { name: /La mano izquierda/ })).not.toBeInTheDocument();
  });

  it('un curso gratis sin acceso ofrece conseguirlo', async () => {
    conSesion();
    simularApi({ 'GET cursos/curso.php': { body: curso({ acceso: null, compra: { precio: 0, url: 'https://rezon.ar/producto/40' } }) } });

    abrir('/c/guitarra');

    expect(await screen.findByRole('link', { name: 'Conseguir el curso gratis' })).toBeInTheDocument();
  });

  it('fuera de venta y sin acceso, lo dice', async () => {
    conSesion();
    simularApi({ 'GET cursos/curso.php': { body: curso({ acceso: null, compra: null }) } });

    abrir('/c/guitarra');

    expect(await screen.findByText('Este curso no está a la venta en este momento.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ver la vista previa' })).toBeInTheDocument();
  });

  it('el creador lo ve entero aunque no lo haya comprado', async () => {
    conSesion();
    const datos = curso({ acceso: null, creador: true });
    datos.curso.estado = 'borrador';
    simularApi({ 'GET cursos/curso.php': { body: datos } });

    abrir('/c/guitarra');

    const franja = await screen.findByRole('status');
    expect(franja).toHaveTextContent('Vista previa: este curso todavía no está publicado.');
    expect(franja).toHaveTextContent('En vista previa tu avance no se guarda');
    expect(within(franja).getByRole('link', { name: 'Volver a editar' })).toHaveAttribute('href', '/admin/cursos/3');
    expect(screen.getByRole('link', { name: /La mano izquierda/ })).toBeInTheDocument();
  });

  it('publicado y sin tenerlo, el creador ve que su avance no se guarda (no es vista previa)', async () => {
    conSesion();
    simularApi({ 'GET cursos/curso.php': { body: curso({ acceso: null, creador: true }) } });

    abrir('/c/guitarra');

    const franja = await screen.findByRole('status');
    expect(franja).toHaveTextContent('Lo ves como creador');
    expect(franja).toHaveTextContent('tu avance no se guarda porque no tenés el curso como alumno');
    expect(screen.queryByText(/Vista previa:/)).not.toBeInTheDocument();
  });

  it('publicado y con el curso, el creador cursa como un alumno: sin franja', async () => {
    conSesion();
    simularApi({ 'GET cursos/curso.php': { body: curso({ creador: true }) } });

    abrir('/c/guitarra');

    expect(await screen.findByRole('progressbar', { name: 'Avance del curso' })).toBeInTheDocument();
    expect(screen.queryByText(/no se guarda/)).not.toBeInTheDocument();
  });

  it('un alumno con acceso a un curso despublicado no ve la franja', async () => {
    conSesion();
    const datos = curso();
    datos.curso.estado = 'borrador';
    simularApi({ 'GET cursos/curso.php': { body: datos } });

    abrir('/c/guitarra');

    expect(await screen.findByRole('link', { name: /Seguir el curso/ })).toBeInTheDocument();
    expect(screen.queryByText(/Vista previa:/)).not.toBeInTheDocument();
  });

  it('un curso que no existe es un 404', async () => {
    conSesion();
    simularApi({ 'GET cursos/curso.php': { status: 404, body: { error: 'Curso no encontrado' } } });

    abrir('/c/nada');

    expect(await screen.findByRole('heading', { name: 'No encontramos esta página' })).toBeInTheDocument();
  });

  it('otro error se muestra', async () => {
    conSesion();
    simularApi({ 'GET cursos/curso.php': { status: 500, body: { error: 'Falló.' } } });

    abrir('/c/guitarra');

    expect(await screen.findByRole('alert')).toHaveTextContent('Falló.');
  });
});

describe('la lección', () => {
  function apiDeLeccion(cambiosCurso = {}, cambiosLeccion = {}, extra = {}) {
    return simularApi({
      'GET cursos/curso.php': { body: curso(cambiosCurso) },
      'GET cursos/leccion.php': { body: { leccion: leccion(cambiosLeccion) } },
      // Como la API sin preguntas pendientes: completa si se lo piden.
      'POST cursos/progreso.php': (u, o) => ({
        body: { completada: JSON.parse(o.body).completada, pendientes: 0, avance: { lecciones: 3, completadas: 1 } },
      }),
      'POST cursos/video-roto.php': { body: { avisado: true } },
      ...extra,
    });
  }

  it('reanuda el video donde quedó y guarda el avance al pausar', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const pedidos = apiDeLeccion();

    abrir('/c/guitarra/leccion/22');

    const iframe = await screen.findByTitle('Video: Rasgueo');
    expect(new URL(iframe.src).searchParams.get('start')).toBe('120');
    await waitFor(() => expect(players).toHaveLength(1));

    players[0].tiempo = 150;
    act(() => players[0].eventos.onStateChange({ data: 1 }));
    act(() => players[0].eventos.onStateChange({ data: 2 }));

    await waitFor(() => expect(pedidos.filter((p) => p.clave === 'POST cursos/progreso.php')).toHaveLength(1));
    const progreso = pedidos.find((p) => p.clave === 'POST cursos/progreso.php');
    expect(cuerpoDe(progreso)).toEqual({ leccion_id: 22, segundos: 150, completada: false });
    act(() => players[0].eventos.onStateChange({ data: 0 }));
  });

  it('al 95 % la marca completada en la lección y en el temario', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const pedidos = apiDeLeccion();

    abrir('/c/guitarra/leccion/22');

    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 285;
    act(() => players[0].eventos.onStateChange({ data: 1 }));

    expect(await screen.findByText('Completada')).toBeInTheDocument();
    expect(screen.getAllByLabelText('Completada')).toHaveLength(2);
    const progreso = pedidos.find((p) => p.clave === 'POST cursos/progreso.php');
    expect(cuerpoDe(progreso)).toEqual({ leccion_id: 22, segundos: 285, completada: true });
    act(() => players[0].eventos.onStateChange({ data: 2 }));
  });

  it('Vimeo: el avance llega por timeupdate', async () => {
    conSesion();
    const players = simularVimeo({ duracion: 300 });
    const pedidos = apiDeLeccion({}, { segundos_vistos: 0, video: { proveedor: 'vimeo', id: '123456', hash: 'abc', estado: 'ok' } });

    abrir('/c/guitarra/leccion/22');

    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.timeupdate({ seconds: 290, duration: 300 }));

    await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/progreso.php')).toBe(true));
  });

  it('sin permiso del curso no deja adelantar el video (YouTube): vuelve a lo visto, deja volver atrás y avisa', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const pedidos = apiDeLeccion({}, { permitir_adelantar: false, segundos_vistos: 120 });

    abrir('/c/guitarra/leccion/22');

    const iframe = await screen.findByTitle('Video: Rasgueo');
    expect(new URL(iframe.src).searchParams.get('disablekb')).toBe('1');
    await waitFor(() => expect(players).toHaveLength(1));
    const p = players[0];

    // Reproduce desde donde quedó.
    p.tiempo = 120.5;
    act(() => p.eventos.onStateChange({ data: 1 }));
    expect(p.seekTo).not.toHaveBeenCalled();

    // Arrastra la barra hasta casi el final: YouTube pasa por "cargando" y vuelve.
    p.tiempo = 290;
    act(() => p.eventos.onStateChange({ data: 3 }));
    expect(p.seekTo).toHaveBeenLastCalledWith(120.5, true);
    expect(await screen.findByText(/no se puede adelantar el video/)).toBeInTheDocument();

    // El fin, llegado así, no completa la lección: vuelve y sigue.
    p.tiempo = 300;
    act(() => p.eventos.onStateChange({ data: 0 }));
    expect(p.seekTo).toHaveBeenLastCalledWith(120.5, true);
    expect(p.playVideo).toHaveBeenCalled();

    // Volver atrás sí se puede.
    p.seekTo.mockClear();
    p.tiempo = 30;
    act(() => p.eventos.onStateChange({ data: 3 }));
    act(() => p.eventos.onStateChange({ data: 1 }));
    expect(p.seekTo).not.toHaveBeenCalled();

    // Lo que se guarda es lo visto de verdad, no el salto.
    act(() => p.eventos.onStateChange({ data: 2 }));
    await esperar();
    const enviados = pedidos.filter((x) => x.clave === 'POST cursos/progreso.php').map(cuerpoDe);
    expect(enviados.every((b) => b.segundos <= 121 && b.completada === false)).toBe(true);
    expect(screen.queryByText('Completada')).not.toBeInTheDocument();
  });

  it('sin permiso, Vimeo: un salto adelante (seeked) vuelve a lo visto', async () => {
    conSesion();
    const players = simularVimeo({ duracion: 300 });
    apiDeLeccion({}, { permitir_adelantar: false, segundos_vistos: 0, video: { proveedor: 'vimeo', id: '123456', hash: 'abc', estado: 'ok' } });

    abrir('/c/guitarra/leccion/22');

    const iframe = await screen.findByTitle('Video: Rasgueo');
    expect(new URL(iframe.src).searchParams.get('keyboard')).toBe('0');
    await waitFor(() => expect(players).toHaveLength(1));
    const p = players[0];

    act(() => p.eventos.timeupdate({ seconds: 1, duration: 300 }));
    act(() => p.eventos.seeked({ seconds: 250, duration: 300 }));
    expect(p.setCurrentTime).toHaveBeenLastCalledWith(1);

    act(() => p.eventos.seeked({ seconds: 0.5, duration: 300 }));
    expect(p.setCurrentTime).toHaveBeenCalledTimes(1);
  });

  it('una lección ya completada se puede adelantar', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    apiDeLeccion({}, { permitir_adelantar: false, completada: true, segundos_vistos: 300 });

    abrir('/c/guitarra/leccion/22');

    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 200;
    act(() => players[0].eventos.onStateChange({ data: 3 }));
    act(() => players[0].eventos.onStateChange({ data: 1 }));
    expect(players[0].seekTo).not.toHaveBeenCalled();
    act(() => players[0].eventos.onStateChange({ data: 2 }));
  });

  it('si el video no carga, lo dice y avisa una sola vez a video-roto', async () => {
    conSesion();
    const players = simularYouTube();
    const pedidos = apiDeLeccion();

    abrir('/c/guitarra/leccion/22');

    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.onError({ data: 100 }));

    expect(await screen.findByText('Este video no está disponible por ahora; ya le avisamos al creador.')).toBeInTheDocument();
    await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/video-roto.php')).toBe(true));
    const aviso = pedidos.find((p) => p.clave === 'POST cursos/video-roto.php');
    expect(cuerpoDe(aviso)).toEqual({ leccion_id: 22, video_id: 'dQw4w9WgXcQ', motivo: 'no_encontrado' });

    act(() => players[0].eventos.onError({ data: 100 }));
    await esperar();
    expect(pedidos.filter((p) => p.clave === 'POST cursos/video-roto.php')).toHaveLength(1);
  });

  it('un video con forma inválida no arma el iframe y avisa', async () => {
    conSesion();
    const pedidos = apiDeLeccion({}, { video: { proveedor: 'youtube', id: '"><x', hash: null, estado: 'ok' } });

    abrir('/c/guitarra/leccion/22');

    expect(await screen.findByText(/Este video no está disponible/)).toBeInTheDocument();
    expect(document.querySelector('iframe')).toBeNull();
    await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/video-roto.php')).toBe(true));
  });

  it('si el script del reproductor no carga, el video se ve pero no se mide', async () => {
    conSesion();
    apiDeLeccion();
    // Sin window.YT: se intenta cargar el script, y falla.
    const agregar = document.head.appendChild.bind(document.head);
    vi.spyOn(document.head, 'appendChild').mockImplementation((nodo) => {
      const r = agregar(nodo);
      if (nodo.tagName === 'SCRIPT') setTimeout(() => nodo.onerror(), 0);
      return r;
    });

    abrir('/c/guitarra/leccion/22');

    expect(await screen.findByText(/no vamos a guardar por dónde vas/)).toBeInTheDocument();
    expect(screen.getByTitle('Video: Rasgueo')).toBeInTheDocument();
  });

  it('una lección de texto se marca completada a mano, con sus materiales', async () => {
    conSesion();
    const pedidos = apiDeLeccion({}, {
      id: 23, titulo: 'Lectura', tipo: 'texto', video: null, duracion_seg: null, segundos_vistos: 0,
      contenido: 'Primer párrafo.\n\nSegundo <b>párrafo</b>.',
      materiales: [{ id: 9, leccion_id: 23, nombre: 'acordes.pdf', bytes: 3 * 1024 * 1024, tipo: 'application/pdf' }],
    }, { 'GET cursos/material.php': { archivo: 'pdf' } });
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    abrir('/c/guitarra/leccion/23');

    expect(await screen.findByText('Segundo <b>párrafo</b>.')).toBeInTheDocument();
    expect(screen.getByText(/3 MB/)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Bajar acordes.pdf' }));
    await waitFor(() => expect(click).toHaveBeenCalled());
    expect(pedidos.find((p) => p.clave === 'GET cursos/material.php').url.search).toBe('?id=9');

    fireEvent.click(screen.getByRole('button', { name: 'Marcar como completada' }));
    expect(await screen.findByText('Completada')).toBeInTheDocument();
    const progreso = pedidos.find((p) => p.clave === 'POST cursos/progreso.php');
    expect(cuerpoDe(progreso)).toEqual({ leccion_id: 23, segundos: 0, completada: true });
    expect(screen.queryByRole('button', { name: 'Marcar como completada' })).not.toBeInTheDocument();
  });

  it('si un material no baja, lo dice', async () => {
    conSesion();
    apiDeLeccion({}, {
      id: 23, tipo: 'texto', video: null,
      materiales: [{ id: 9, leccion_id: 23, nombre: 'acordes.pdf', bytes: 100, tipo: null }],
    }, { 'GET cursos/material.php': { status: 403, body: { error: 'Para bajar este material tenés que tener el curso.' } } });

    abrir('/c/guitarra/leccion/23');

    fireEvent.click(await screen.findByRole('button', { name: 'Bajar acordes.pdf' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('tenés que tener el curso');
  });

  it('navega a la anterior y a la siguiente', async () => {
    conSesion();
    simularYouTube();
    apiDeLeccion();

    abrir('/c/guitarra/leccion/22');

    expect(await screen.findByRole('link', { name: 'Anterior' })).toHaveAttribute('href', '/c/guitarra/leccion/21');
    expect(screen.getByRole('link', { name: 'Siguiente' })).toHaveAttribute('href', '/c/guitarra/leccion/23');
    expect(screen.getByRole('link', { name: /Rasgueo/ })).toHaveAttribute('aria-current', 'page');
  });

  it('la vista previa sin comprar: no mide, ofrece comprar y no deja pasar a las bloqueadas', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const pedidos = apiDeLeccion({ acceso: null, compra: { precio: 5000, url: 'https://rezon.ar/producto/40' } }, { segundos_vistos: 0 });

    abrir('/c/guitarra/leccion/22');

    expect(await screen.findByText('Esta es una clase de muestra. Para ver el curso completo:')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Comprar el curso · $ 5.000' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Anterior' })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Siguiente' })).not.toBeInTheDocument();

    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 299;
    act(() => players[0].eventos.onStateChange({ data: 2 }));
    act(() => players[0].eventos.onStateChange({ data: 0 }));
    await esperar();
    expect(pedidos.some((p) => p.clave === 'POST cursos/progreso.php')).toBe(false);
  });

  it('el creador en borrador: franja arriba, recorre las lecciones y no deja progreso aunque tenga acceso', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const datos = curso({ creador: true });
    datos.curso.estado = 'borrador';
    const pedidos = apiDeLeccion(datos, { vista_previa: false, segundos_vistos: 0 });

    abrir('/c/guitarra/leccion/22');

    const franja = await screen.findByRole('status');
    expect(franja).toHaveTextContent('Vista previa: este curso todavía no está publicado.');
    expect(within(franja).getByRole('link', { name: 'Volver a editar' })).toHaveAttribute('href', '/admin/cursos/3');
    expect(screen.getByRole('link', { name: 'Anterior' })).toHaveAttribute('href', '/c/guitarra/leccion/21');
    expect(screen.getByRole('link', { name: 'Siguiente' })).toHaveAttribute('href', '/c/guitarra/leccion/23');

    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 299;
    act(() => players[0].eventos.onStateChange({ data: 2 }));
    act(() => players[0].eventos.onStateChange({ data: 0 }));
    await esperar();
    expect(pedidos.some((p) => p.clave === 'POST cursos/progreso.php')).toBe(false);
  });

  it('el creador de un curso publicado que no lo tiene: la lección avisa que no guarda su avance', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const pedidos = apiDeLeccion({ acceso: null, creador: true }, { vista_previa: false, segundos_vistos: 0 });

    abrir('/c/guitarra/leccion/22');

    const franja = await screen.findByRole('status');
    expect(franja).toHaveTextContent('tu avance no se guarda porque no tenés el curso como alumno');
    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 299;
    act(() => players[0].eventos.onStateChange({ data: 0 }));
    await esperar();
    expect(pedidos.some((p) => p.clave === 'POST cursos/progreso.php')).toBe(false);
  });

  it('un alumno con acceso: completar una lección se ve en el temario y en el avance del curso', async () => {
    conSesion();
    let completadas = 1;
    const datos = () => {
      const d = curso();
      d.modulos[0].lecciones[2].completada = completadas > 1;

      return d;
    };
    const pedidos = simularApi({
      'GET cursos/curso.php': () => ({ body: datos() }),
      'GET cursos/leccion.php': { body: { leccion: leccion({ id: 23, titulo: 'Lectura', tipo: 'texto', video: null, vista_previa: false, duracion_seg: null, segundos_vistos: 0 }) } },
      'POST cursos/progreso.php': (u, o) => {
        completadas = 2;

        return { body: { guardado: true, completada: JSON.parse(o.body).completada, pendientes: 0, avance: { lecciones: 3, completadas } } };
      },
    });

    abrir('/c/guitarra/leccion/23');

    fireEvent.click(await screen.findByRole('button', { name: /Marcar como completada/ }));
    expect(await screen.findByText('Completada')).toBeInTheDocument();
    const temario = screen.getByRole('navigation', { name: 'Temario' });
    expect(within(temario).getAllByLabelText('Completada')).toHaveLength(2);
    expect(cuerpoDe(pedidos.find((p) => p.clave === 'POST cursos/progreso.php'))).toEqual({ leccion_id: 23, segundos: 0, completada: true });

    // Al volver al curso, el avance lo trae la API.
    fireEvent.click(screen.getByRole('link', { name: /Guitarra desde cero/ }));
    expect(await screen.findByText('2 de 3 lecciones · 67%')).toBeInTheDocument();
  });

  it('sin el curso, una lección paga muestra el candado y dónde comprarlo', async () => {
    conSesion();
    apiDeLeccion({ acceso: null, compra: { precio: 5000, url: 'https://rezon.ar/producto/40' } }, {}, {
      'GET cursos/leccion.php': { status: 403, body: { error: 'Para ver esta lección tenés que tener el curso.' } },
    });

    abrir('/c/guitarra/leccion/21');

    expect(await screen.findByText('Para ver esta lección tenés que tener el curso.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Comprar el curso · $ 5.000' })).toBeInTheDocument();
    expect(document.querySelector('iframe')).toBeNull();
  });

  it('una lección que no existe es un 404', async () => {
    conSesion();
    apiDeLeccion({}, {}, { 'GET cursos/leccion.php': { status: 404, body: { error: 'Lección no encontrada' } } });

    abrir('/c/guitarra/leccion/99');

    expect(await screen.findByRole('heading', { name: 'No encontramos esta página' })).toBeInTheDocument();
  });

  it('otro error de la lección se muestra', async () => {
    conSesion();
    apiDeLeccion({}, {}, { 'GET cursos/leccion.php': { status: 500, body: { error: 'Se rompió.' } } });

    abrir('/c/guitarra/leccion/22');

    expect(await screen.findByRole('alert')).toHaveTextContent('Se rompió.');
  });

  it('una lección de otro curso corrige la dirección', async () => {
    conSesion();
    simularYouTube();
    apiDeLeccion({}, { curso_slug: 'canto' });

    abrir('/c/guitarra/leccion/22');

    await waitFor(() => expect(screen.getByTestId('donde')).toHaveTextContent('/c/canto/leccion/22'));
  });

  it('guarda lo pendiente al pasar la pestaña a segundo plano', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 300 });
    const pedidos = apiDeLeccion();

    abrir('/c/guitarra/leccion/22');

    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 140;
    act(() => players[0].eventos.onStateChange({ data: 1 }));
    expect(pedidos.some((p) => p.clave === 'POST cursos/progreso.php')).toBe(false);

    Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });

    try {
      act(() => { document.dispatchEvent(new Event('visibilitychange')); });
      await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/progreso.php')).toBe(true));
      expect(cuerpoDe(pedidos.find((p) => p.clave === 'POST cursos/progreso.php')).segundos).toBe(140);
    } finally {
      delete document.visibilityState;
      act(() => players[0].eventos.onStateChange({ data: 0 }));
    }
  });
});
