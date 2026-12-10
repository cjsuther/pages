import React from 'react';
import { vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import App from '../src/App';
import { aSegundos, crearVigilante, MARGEN_DE_SALTO, momento, resuelta } from '../src/video/placas';
import { crearSeguimiento } from '../src/video/seguimiento';
import { reproductorVimeo, reproductorYouTube } from '../src/video/reproductor';
import { cuerpoDelFormulario } from '../src/pages/admin/EditorDePreguntas';
import {
  conSesion, cuerpoDe, cursoDePrueba, reiniciar, simularApi, simularVimeo, simularYouTube,
} from './ayudantes';

beforeEach(reiniciar);
afterEach(() => {
  document.head.querySelectorAll('script').forEach((s) => s.remove());
});

const esperar = () => act(() => new Promise((r) => { setTimeout(r, 0); }));

function Donde() {
  return <p data-testid="donde">{useLocation().pathname}</p>;
}

function abrir(ruta) {
  return render(
    <MemoryRouter initialEntries={[ruta]}>
      <App />
      <Routes><Route path="*" element={<Donde />} /></Routes>
    </MemoryRouter>
  );
}

const SIN_HACER = {
  intentos: 0, permitidos: 1, restantes: 1, aprobado: false, resuelto: false, bloqueado: false, mejor_puntaje: null, ultimo_puntaje: null,
};

function placa(cambios = {}) {
  return {
    id: 50, tipo: 'pregunta', segundo: 30, titulo: null, minimo_aprobacion: 70, reintentos: 3,
    preguntas: [{ id: 501, tipo: 'opcion_multiple', enunciado: '¿Qué nota es?', opciones: ['Do', 'Re', 'Mi'] }],
    estado: SIN_HACER,
    ...cambios,
  };
}

function parcial(cambios = {}) {
  return {
    id: 60, tipo: 'evaluacion', segundo: null, titulo: 'Parcial 1', minimo_aprobacion: 70, reintentos: 1,
    preguntas: [
      { id: 601, tipo: 'verdadero_falso', enunciado: 'La guitarra tiene seis cuerdas', opciones: null },
      { id: 602, tipo: 'opcion_multiple', enunciado: '¿Cuál es la más grave?', opciones: ['Mi', 'La'] },
    ],
    estado: { ...SIN_HACER, permitidos: 2, restantes: 2 },
    ...cambios,
  };
}

function curso(cambios = {}) {
  return {
    curso: { id: 3, slug: 'guitarra', titulo: 'Guitarra', descripcion: null, portada_url: null, estado: 'publicado', acceso_dias: null },
    acceso: { vence_en: null, otorgado_en: '2026-12-01 10:00:00' },
    creador: false,
    materiales: [],
    compra: null,
    bloqueo: null,
    modulos: [{
      id: 8, titulo: 'Uno', orden: 0,
      lecciones: [
        { id: 21, titulo: 'La mano izquierda', tipo: 'video', orden: 0, vista_previa: false, duracion_seg: 600, segundos_vistos: 0, completada: false, bloqueada: false },
        { id: 24, titulo: 'Parcial', tipo: 'evaluacion', orden: 1, vista_previa: false, duracion_seg: null, segundos_vistos: 0, completada: false, bloqueada: false },
        { id: 23, titulo: 'Lectura', tipo: 'texto', orden: 2, vista_previa: false, duracion_seg: null, segundos_vistos: 0, completada: false, bloqueada: true },
      ],
    }],
    ...cambios,
  };
}

function leccionDeVideo(cambios = {}) {
  return {
    id: 21, titulo: 'La mano izquierda', tipo: 'video', orden: 0, vista_previa: false, duracion_seg: 600, contenido: null,
    segundos_vistos: 0, completada: false, materiales: [], curso_slug: 'guitarra', es_tope: false,
    // Estos tests saltan por el video a propósito: el bloqueo de adelantar se prueba en alumno.test.jsx.
    permitir_adelantar: true,
    video: { proveedor: 'youtube', id: 'dQw4w9WgXcQ', hash: null, estado: 'ok' },
    cuestionarios: [placa()],
    ...cambios,
  };
}

// =========================================================== el vigilante

describe('placas: momentos', () => {
  it.each([[null, 'Al final'], [0, '0:00'], [80, '1:20'], [3725, '1:02:05']])('%s → %s', (s, texto) => {
    expect(momento(s)).toBe(texto);
  });

  it.each([['1:20', 80], ['95', 95], [' 1:02:05 ', 3725], ['0:00', 0], ['1:75', null], ['a', null], ['', null], [null, null]])(
    '"%s" → %s', (texto, s) => {
      expect(aSegundos(texto)).toBe(s);
    },
  );

  it('una placa resuelta es la que dice la API', () => {
    expect(resuelta(placa())).toBe(false);
    expect(resuelta(placa({ estado: { ...SIN_HACER, resuelto: true } }))).toBe(true);
    expect(resuelta({})).toBe(false);
  });
});

describe('placas: el vigilante', () => {
  function armar(placas) {
    const r = { pausar: vi.fn(), irA: vi.fn(), reanudar: vi.fn(), mostrar: vi.fn() };

    return { v: crearVigilante({ placas, ...r }), ...r };
  }

  it('al llegar al segundo pausa y muestra la placa; mientras está abierta no deja seguir', () => {
    const { v, pausar, irA, mostrar } = armar([placa()]);

    expect(v.posicion(29.6)).toBe(false);
    expect(v.posicion(30.2)).toBe(true);
    expect(pausar).toHaveBeenCalledTimes(1);
    expect(irA).not.toHaveBeenCalled();
    expect(mostrar).toHaveBeenLastCalledWith(expect.objectContaining({ id: 50 }));

    expect(v.posicion(31)).toBe(true);
    expect(pausar).toHaveBeenCalledTimes(2);
    expect(v.abierta.id).toBe(50);
  });

  it('si adelanta más allá de una placa pendiente, vuelve a ella (a la primera)', () => {
    const { v, irA, mostrar } = armar([placa({ id: 2, segundo: 200 }), placa({ id: 1, segundo: 100 })]);

    v.posicion(100 + MARGEN_DE_SALTO + 300);

    expect(irA).toHaveBeenCalledWith(100);
    expect(mostrar).toHaveBeenLastCalledWith(expect.objectContaining({ id: 1 }));
  });

  it('una placa ya resuelta no se muestra', () => {
    const { v, pausar } = armar([placa({ estado: { ...SIN_HACER, intentos: 1, resuelto: true } })]);

    expect(v.posicion(500)).toBe(false);
    expect(v.fin()).toBe(false);
    expect(pausar).not.toHaveBeenCalled();
  });

  it('al resolverla, sigue el video; al final, las del final una tras otra', () => {
    const { v, reanudar, mostrar } = armar([placa(), placa({ id: 51, segundo: null }), placa({ id: 52, segundo: null })]);

    v.posicion(30);
    v.resolver(50);
    expect(mostrar).toHaveBeenLastCalledWith(null);
    expect(reanudar).toHaveBeenCalledTimes(1);
    expect(v.posicion(400)).toBe(false);

    expect(v.fin()).toBe(true);
    expect(mostrar).toHaveBeenLastCalledWith(expect.objectContaining({ id: 51 }));
    expect(v.fin()).toBe(true);

    v.resolver(51);
    expect(mostrar).toHaveBeenLastCalledWith(expect.objectContaining({ id: 52 }));
    v.resolver(52);
    expect(mostrar).toHaveBeenLastCalledWith(null);
    expect(reanudar).toHaveBeenCalledTimes(1);
    expect(v.pendientes).toEqual([]);
  });

  it('al terminar con una placa salteada, vuelve a ese punto', () => {
    const { v, irA, mostrar } = armar([placa({ segundo: 30 })]);

    expect(v.fin()).toBe(true);

    expect(irA).toHaveBeenCalledWith(30);
    expect(mostrar).toHaveBeenLastCalledWith(expect.objectContaining({ id: 50 }));
  });

  it('repasar cierra la placa y vuelve al principio', () => {
    const { v, irA, reanudar, mostrar } = armar([placa()]);

    v.posicion(30);
    v.repasar();

    expect(mostrar).toHaveBeenLastCalledWith(null);
    expect(irA).toHaveBeenCalledWith(0);
    expect(reanudar).toHaveBeenCalled();
    expect(v.abierta).toBeNull();
    expect(v.posicion(31)).toBe(true);
  });
});

describe('adaptadores: reanudar', () => {
  it('YouTube con playVideo y Vimeo con play', async () => {
    const yt = simularYouTube();
    (await reproductorYouTube(document.createElement('iframe'))).reanudar();
    expect(yt[0].playVideo).toHaveBeenCalled();

    const vimeo = simularVimeo();
    await (await reproductorVimeo(document.createElement('iframe'))).reanudar();
    expect(vimeo[0].play).toHaveBeenCalled();
  });
});

describe('seguimiento con preguntas pendientes', () => {
  it('si la API no la completa, no avisa ni la vuelve a pedir con cada avance; reintentar sí', async () => {
    const envios = [];
    let completar = false;
    const alCompletar = vi.fn();
    const s = crearSeguimiento({
      enviar: (datos) => { envios.push(datos); return Promise.resolve({ completada: completar && datos.completada }); },
      duracion: 100,
      alCompletar,
    });

    await s.posicion(95, 100);
    await s.posicion(96, 100);
    await s.posicion(97, 100);

    expect(envios).toEqual([{ segundos: 95, completada: true }]);
    expect(alCompletar).not.toHaveBeenCalled();
    expect(s.completada).toBe(false);

    completar = true;
    await s.reintentar();
    expect(envios[envios.length - 1]).toEqual({ segundos: 97, completada: true });
    expect(alCompletar).toHaveBeenCalledTimes(1);
    expect(s.completada).toBe(true);
    await s.reintentar();
    expect(alCompletar).toHaveBeenCalledTimes(1);
  });

  it('reintentar sin haber llegado al final no manda nada; y si la completó la API, no la manda', async () => {
    const envios = [];
    const s = crearSeguimiento({ enviar: (d) => { envios.push(d); return Promise.resolve(); }, duracion: 100 });

    await s.posicion(10);
    await s.reintentar();
    expect(envios).toEqual([]);

    // Completada por la API: no hace falta volver a avisar; sólo se guarda hasta dónde vio.
    const alCompletar = vi.fn();
    const t = crearSeguimiento({ enviar: (d) => { envios.push(d); return Promise.resolve({ completada: true }); }, duracion: 100, alCompletar });
    t.completadaPorLaApi();
    await t.pausa(40);
    expect(envios).toEqual([{ segundos: 40, completada: true }]);
    expect(alCompletar).not.toHaveBeenCalled();
    expect(t.completada).toBe(true);
  });
});

// ============================================================= el alumno

function apiDelAlumno({ datos = curso(), leccion = leccionDeVideo(), responder, extra = {} } = {}) {
  return simularApi({
    'GET cursos/curso.php': { body: datos },
    'GET cursos/leccion.php': { body: { leccion } },
    'POST cursos/progreso.php': (u, o) => ({ body: { completada: JSON.parse(o.body).completada, pendientes: 0, avance: {} } }),
    'POST cursos/responder.php': responder,
    ...extra,
  });
}

describe('placas sobre el video', () => {
  it('YouTube: al adelantar más allá, vuelve, pausa y pregunta; corrige la API y sigue', async () => {
    conSesion();
    const scrollIntoView = vi.fn();
    Element.prototype.scrollIntoView = scrollIntoView;
    const players = simularYouTube({ duracion: 600 });
    const pedidos = apiDelAlumno({
      responder: {
        body: {
          correctas: 0, total: 1, puntaje: 0, aprobado: false, minimo: null, guardado: true, leccion_completada: false,
          detalle: [{ pregunta_id: 501, correcta: false, respuesta_correcta: 1, explicacion: 'Segundo traste.' }],
          estado: { ...SIN_HACER, intentos: 1, restantes: 0, resuelto: true },
        },
      },
    });

    abrir('/c/guitarra/leccion/21');

    await waitFor(() => expect(players).toHaveLength(1));
    const p = players[0];
    expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();

    p.tiempo = 10;
    act(() => p.eventos.onStateChange({ data: 1 }));
    expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();

    // Adelanta a 5:00: vuelve a 0:30 y aparece la pregunta encima del video.
    p.tiempo = 300;
    act(() => p.eventos.onStateChange({ data: 1 }));
    expect(p.seekTo).toHaveBeenCalledWith(30, true);
    expect(p.pauseVideo).toHaveBeenCalled();
    const dialogo = await screen.findByRole('complementary', { name: 'Pregunta sobre el video' });
    expect(within(dialogo).getByText('¿Qué nota es?')).toBeInTheDocument();
    // Al lado o debajo del video, nunca encima: el contenedor del iframe no lo tiene adentro.
    const marcoDelVideo = screen.getByTitle('Video: La mano izquierda').parentElement;
    expect(marcoDelVideo.contains(dialogo)).toBe(false);
    expect(dialogo.compareDocumentPosition(marcoDelVideo) & Node.DOCUMENT_POSITION_PRECEDING).toBeTruthy();
    expect(scrollIntoView).toHaveBeenCalledWith({ behavior: 'smooth', block: 'nearest' });
    expect(document.activeElement).toBe(dialogo);
    expect(within(dialogo).getByRole('button', { name: 'Responder' })).toBeDisabled();

    fireEvent.click(within(dialogo).getByLabelText('Mi'));
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Responder' }));

    expect(await within(dialogo).findByText('No. La respuesta correcta es: Re')).toBeInTheDocument();
    expect(within(dialogo).getByText('Segundo traste.')).toBeInTheDocument();
    expect(cuerpoDe(pedidos.find((x) => x.clave === 'POST cursos/responder.php'))).toEqual({ cuestionario_id: 50, respuestas: { 501: 2 } });

    fireEvent.click(within(dialogo).getByRole('button', { name: 'Seguir viendo' }));
    expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();
    expect(p.playVideo).toHaveBeenCalled();

    // Lo de 5:00 no contó como visto: el avance que se guarda es el de antes de la placa.
    act(() => p.eventos.onStateChange({ data: 2 }));
    await waitFor(() => expect(pedidos.some((x) => x.clave === 'POST cursos/progreso.php')).toBe(true));
    expect(cuerpoDe(pedidos.find((x) => x.clave === 'POST cursos/progreso.php')).segundos).toBeLessThan(31);
    act(() => p.eventos.onStateChange({ data: 0 }));
    delete Element.prototype.scrollIntoView;
  });

  it('Vimeo: la evaluación del final, sin aprobar, deja reintentar y sale de pantalla completa', async () => {
    conSesion();
    const players = simularVimeo({ duracion: 600 });
    let vuelta = 0;
    const final = parcial({ id: 61, segundo: null });
    const salir = vi.fn(() => Promise.resolve());
    document.exitFullscreen = salir;
    Object.defineProperty(document, 'fullscreenElement', { value: document.body, configurable: true });

    try {
      apiDelAlumno({
        leccion: leccionDeVideo({ video: { proveedor: 'vimeo', id: '123', hash: 'ab', estado: 'ok' }, cuestionarios: [final] }),
        responder: () => {
          vuelta += 1;

          return vuelta === 1
            ? { body: { correctas: 1, total: 2, puntaje: 50, aprobado: false, minimo: 70, guardado: true,
              // Sólo la 601 muestra la correcta; la 602 cuenta para el puntaje.
              detalle: [{ pregunta_id: 601, correcta: false, respuesta_correcta: true, explicacion: 'Son seis.' }],
              leccion_completada: false, estado: { ...final.estado, intentos: 1, restantes: 1, mejor_puntaje: 50 } } }
            : { body: { correctas: 2, total: 2, puntaje: 100, aprobado: true, minimo: 70, guardado: true, leccion_completada: true,
              detalle: [
                { pregunta_id: 601, correcta: true, respuesta_correcta: true, explicacion: null },
                { pregunta_id: 602, correcta: true, respuesta_correcta: 0, explicacion: 'Mi grave.' },
              ],
              estado: { ...final.estado, intentos: 2, restantes: 0, aprobado: true, resuelto: true, mejor_puntaje: 100 } } };
        },
      });

      abrir('/c/guitarra/leccion/21');
      await waitFor(() => expect(players).toHaveLength(1));
      await esperar();

      act(() => players[0].eventos.timeupdate({ seconds: 590, duration: 600 }));
      expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();
      act(() => players[0].eventos.ended());

      const dialogo = await screen.findByRole('complementary', { name: 'Evaluación sobre el video' });
      expect(salir).toHaveBeenCalled();
      expect(within(dialogo).getByText('Para aprobar necesitás 70% de respuestas correctas. Te quedan 2 intentos.')).toBeInTheDocument();

      fireEvent.click(within(dialogo).getByLabelText('Falso'));
      fireEvent.click(within(dialogo).getByLabelText('Mi'));
      fireEvent.click(within(dialogo).getByRole('button', { name: 'Entregar' }));

      expect(await within(dialogo).findByText(/Esta vez no alcanzó/)).toHaveTextContent('Acertaste 1 de 2 (50%).');
      expect(within(dialogo).getByText('No. La respuesta correcta es: Verdadero')).toBeInTheDocument();
      expect(within(dialogo).getByText('Son seis.')).toBeInTheDocument();
      expect(within(dialogo).getAllByText(/respuesta correcta es/)).toHaveLength(1);
      expect(within(dialogo).queryByRole('button', { name: 'Seguir viendo' })).not.toBeInTheDocument();

      fireEvent.click(within(dialogo).getByRole('button', { name: 'Intentar de nuevo' }));
      fireEvent.click(within(dialogo).getByLabelText('Verdadero'));
      fireEvent.click(within(dialogo).getByLabelText('Mi'));
      fireEvent.click(within(dialogo).getByRole('button', { name: 'Entregar' }));

      expect(await within(dialogo).findByText(/¡Aprobaste!/)).toBeInTheDocument();
      expect(within(dialogo).getByText('Mi grave.')).toBeInTheDocument();
      // Aprobó: la lección queda completada y el temario se vuelve a pedir (se desbloquea lo que sigue).
      expect(await screen.findByText('Completada', { selector: 'p' })).toBeInTheDocument();
      fireEvent.click(within(dialogo).getByRole('button', { name: 'Seguir viendo' }));
      expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();
    } finally {
      delete document.fullscreenElement;
      delete document.exitFullscreen;
    }
  });

  it('sin intentos queda bloqueado y puede volver a ver el video', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 600 });
    const agotada = parcial({ id: 62, segundo: 30, estado: { ...SIN_HACER, intentos: 2, permitidos: 2, restantes: 0, bloqueado: true, mejor_puntaje: 50 } });
    apiDelAlumno({ leccion: leccionDeVideo({ cuestionarios: [agotada] }) });

    abrir('/c/guitarra/leccion/21');
    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 31;
    act(() => players[0].eventos.onStateChange({ data: 1 }));

    const dialogo = await screen.findByRole('complementary', { name: /sobre el video/ });
    expect(within(dialogo).getByRole('alert')).toHaveTextContent('Usaste todos tus intentos');
    expect(within(dialogo).queryByRole('button', { name: 'Entregar' })).not.toBeInTheDocument();

    fireEvent.click(within(dialogo).getByRole('button', { name: 'Volver a ver el video' }));
    expect(players[0].seekTo).toHaveBeenLastCalledWith(0, true);
    expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();
    act(() => players[0].eventos.onStateChange({ data: 0 }));
  });

  it('contestar la última pregunta de un video ya visto vuelve a pedir completarlo', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 600 });
    let pendientes = 1;
    const pedidos = apiDelAlumno({
      leccion: leccionDeVideo({ cuestionarios: [placa({ segundo: null })] }),
      responder: () => {
        pendientes = 0;

        return { body: { correctas: 1, total: 1, puntaje: 100, aprobado: true, guardado: true, leccion_completada: false,
          detalle: [{ pregunta_id: 501, correcta: true, respuesta_correcta: 1, explicacion: null }],
          estado: { ...SIN_HACER, intentos: 1, resuelto: true, aprobado: true } } };
      },
      extra: {
        'POST cursos/progreso.php': (u, o) => ({ body: { completada: JSON.parse(o.body).completada && pendientes === 0, pendientes, avance: {} } }),
      },
    });

    abrir('/c/guitarra/leccion/21');
    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 590;
    act(() => players[0].eventos.onStateChange({ data: 1 }));
    act(() => players[0].eventos.onStateChange({ data: 0 }));

    const dialogo = await screen.findByRole('complementary', { name: /sobre el video/ });
    const progresos = () => pedidos.filter((x) => x.clave === 'POST cursos/progreso.php');
    await waitFor(() => expect(progresos().length).toBeGreaterThan(0));
    await esperar();
    const antes = progresos().length;
    expect(screen.queryByText('Completada', { selector: 'p' })).not.toBeInTheDocument();

    fireEvent.click(within(dialogo).getByLabelText('Re'));
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Responder' }));
    expect(await within(dialogo).findByText('¡Correcto!')).toBeInTheDocument();

    expect(await screen.findByText('Completada', { selector: 'p' })).toBeInTheDocument();
    expect(progresos()).toHaveLength(antes + 1);
    expect(cuerpoDe(progresos()[antes]).completada).toBe(true);
  });

  it('una pregunta que no muestra la correcta sólo dice si acertó', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 600 });
    apiDelAlumno({
      responder: { body: { correctas: 0, total: 1, puntaje: 0, aprobado: false, guardado: true, leccion_completada: false, detalle: [],
        estado: { ...SIN_HACER, intentos: 1, resuelto: true } } },
    });

    abrir('/c/guitarra/leccion/21');
    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 30;
    act(() => players[0].eventos.onStateChange({ data: 1 }));

    const dialogo = await screen.findByRole('complementary', { name: /sobre el video/ });
    fireEvent.click(within(dialogo).getByLabelText('Do'));
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Responder' }));

    expect(await within(dialogo).findByText('No es la respuesta correcta.')).toBeInTheDocument();
    expect(within(dialogo).queryByText(/La respuesta correcta es/)).not.toBeInTheDocument();
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Seguir viendo' }));
    act(() => players[0].eventos.onStateChange({ data: 0 }));
  });

  it('el creador prueba sus preguntas sin guardar y sigue', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 600 });
    apiDelAlumno({
      datos: curso({ acceso: null, creador: true }),
      responder: { body: { correctas: 0, total: 1, puntaje: 0, aprobado: false, guardado: false, leccion_completada: false,
        detalle: [{ pregunta_id: 501, correcta: false, respuesta_correcta: 1, explicacion: null }], estado: SIN_HACER } },
    });

    abrir('/c/guitarra/leccion/21');
    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 30;
    act(() => players[0].eventos.onStateChange({ data: 1 }));

    const dialogo = await screen.findByRole('complementary', { name: /sobre el video/ });
    fireEvent.click(within(dialogo).getByLabelText('Do'));
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Responder' }));

    expect(await within(dialogo).findByText('Estás probando tu curso: esta respuesta no se guarda.')).toBeInTheDocument();
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Seguir viendo' }));
    expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();
    act(() => players[0].eventos.onStateChange({ data: 0 }));
  });

  it('si otra pestaña ya la contestó, la da por resuelta', async () => {
    conSesion();
    const players = simularYouTube({ duracion: 600 });
    apiDelAlumno({
      responder: { status: 409, body: { error: 'Ya contestaste esta pregunta.', estado: { ...SIN_HACER, intentos: 1, resuelto: true } } },
    });

    abrir('/c/guitarra/leccion/21');
    await waitFor(() => expect(players).toHaveLength(1));
    players[0].tiempo = 30;
    act(() => players[0].eventos.onStateChange({ data: 1 }));

    const dialogo = await screen.findByRole('complementary', { name: /sobre el video/ });
    fireEvent.click(within(dialogo).getByLabelText('Do'));
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Responder' }));

    expect(await within(dialogo).findByText('Ya contestaste esta pregunta.', { selector: '[role="alert"]' })).toBeInTheDocument();
    fireEvent.click(within(dialogo).getByRole('button', { name: 'Seguir viendo' }));
    expect(screen.queryByRole('complementary', { name: /sobre el video/ })).not.toBeInTheDocument();
    act(() => players[0].eventos.onStateChange({ data: 0 }));
  });
});

describe('si el video no anda', () => {
  it('con el video roto, las preguntas pendientes se contestan debajo', async () => {
    conSesion();
    const players = simularYouTube();
    const pedidos = apiDelAlumno({
      leccion: leccionDeVideo({ cuestionarios: [parcial({ id: 63, segundo: 30 }), placa({ estado: { ...SIN_HACER, intentos: 1, resuelto: true } })] }),
      extra: { 'POST cursos/video-roto.php': { body: { avisado: true } } },
      responder: { body: { correctas: 2, total: 2, puntaje: 100, aprobado: true, guardado: true, leccion_completada: false, detalle: [],
        estado: { ...SIN_HACER, intentos: 1, aprobado: true, resuelto: true } } },
    });

    abrir('/c/guitarra/leccion/21');
    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.onError({ data: 100 }));

    expect(await screen.findByText('Este video no está disponible por ahora; ya le avisamos al creador.')).toBeInTheDocument();
    expect(screen.queryByText('¿Qué nota es?')).not.toBeInTheDocument();
    fireEvent.click(screen.getByLabelText('Verdadero'));
    fireEvent.click(screen.getByLabelText('Mi'));
    fireEvent.click(screen.getByRole('button', { name: 'Entregar' }));

    expect(await screen.findByText(/¡Aprobaste!/)).toBeInTheDocument();
    expect(cuerpoDe(pedidos.find((x) => x.clave === 'POST cursos/responder.php')).cuestionario_id).toBe(63);
  });

  it('una lección de video sin video muestra sus preguntas', async () => {
    conSesion();
    apiDelAlumno({ leccion: leccionDeVideo({ video: null }) });

    abrir('/c/guitarra/leccion/21');

    expect(await screen.findByText('¿Qué nota es?')).toBeInTheDocument();
    expect(document.querySelector('iframe')).toBeNull();
  });

  it('sin la API del reproductor, también', async () => {
    conSesion();
    apiDelAlumno({ leccion: leccionDeVideo() });
    const agregar = document.head.appendChild.bind(document.head);
    vi.spyOn(document.head, 'appendChild').mockImplementation((nodo) => {
      const r = agregar(nodo);
      if (nodo.tagName === 'SCRIPT') setTimeout(() => nodo.onerror(), 0);
      return r;
    });

    abrir('/c/guitarra/leccion/21');

    expect(await screen.findByText(/no vamos a guardar por dónde vas/)).toBeInTheDocument();
    expect(screen.getByText('¿Qué nota es?')).toBeInTheDocument();
    vi.restoreAllMocks();
  });
});

describe('lección de evaluación y bloqueo', () => {
  function leccionDeEvaluacion(cambios = {}) {
    return {
      id: 24, titulo: 'Parcial', tipo: 'evaluacion', orden: 1, vista_previa: false, duracion_seg: null,
      contenido: 'Tenés dos intentos.', segundos_vistos: 0, completada: false, materiales: [], curso_slug: 'guitarra',
      video: null, es_tope: true, cuestionarios: [parcial({ titulo: null })],
      ...cambios,
    };
  }

  it('al aprobar se completa, se desbloquea lo que sigue y se puede seguir', async () => {
    conSesion();
    let aprobado = false;
    const pedidos = apiDelAlumno({
      leccion: leccionDeEvaluacion(),
      extra: {
        'GET cursos/curso.php': () => {
          const datos = curso({ bloqueo: aprobado ? null : { leccion_id: 24, titulo: 'Parcial' } });
          datos.modulos[0].lecciones[2].bloqueada = !aprobado;

          return { body: datos };
        },
      },
      responder: () => {
        aprobado = true;

        return { body: { correctas: 2, total: 2, puntaje: 100, aprobado: true, minimo: 70, guardado: true, leccion_completada: true,
          detalle: [
            { pregunta_id: 601, correcta: true, respuesta_correcta: true, explicacion: null },
            { pregunta_id: 602, correcta: true, respuesta_correcta: 0, explicacion: null },
          ],
          estado: { ...SIN_HACER, intentos: 1, permitidos: 2, restantes: 1, aprobado: true, resuelto: true, mejor_puntaje: 100 } } };
      },
    });

    abrir('/c/guitarra/leccion/24');

    expect(await screen.findByRole('heading', { level: 2, name: 'Parcial' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Marcar como completada' })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Siguiente' })).not.toBeInTheDocument();
    expect(screen.getByText('Se habilita al aprobar la evaluación anterior')).toBeInTheDocument();

    fireEvent.click(screen.getByLabelText('Verdadero'));
    fireEvent.click(screen.getByLabelText('Mi'));
    fireEvent.click(screen.getByRole('button', { name: 'Entregar' }));

    expect(await screen.findByText(/¡Aprobaste!/)).toBeInTheDocument();
    await waitFor(() => expect(pedidos.filter((x) => x.clave === 'GET cursos/curso.php')).toHaveLength(2));
    expect(await screen.findByRole('link', { name: 'Siguiente' })).toHaveAttribute('href', '/c/guitarra/leccion/23');

    fireEvent.click(screen.getByRole('button', { name: 'Seguir con la próxima lección' }));
    await waitFor(() => expect(screen.getByTestId('donde')).toHaveTextContent('/c/guitarra/leccion/23'));
  });

  it('una evaluación ya aprobada lo dice', async () => {
    conSesion();
    apiDelAlumno({
      leccion: leccionDeEvaluacion({
        completada: true,
        cuestionarios: [parcial({ estado: { ...SIN_HACER, intentos: 1, aprobado: true, resuelto: true, mejor_puntaje: 90 } })],
      }),
    });

    abrir('/c/guitarra/leccion/24');

    expect(await screen.findByText('Ya aprobaste esta evaluación (90%).')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Entregar' })).not.toBeInTheDocument();
  });

  it('con reintentos ilimitados lo dice; un error de la API se muestra', async () => {
    conSesion();
    apiDelAlumno({
      leccion: leccionDeEvaluacion({ cuestionarios: [parcial({ reintentos: null, estado: { ...SIN_HACER, permitidos: null, restantes: null } })] }),
      responder: { status: 400, body: { error: 'Contestá todas las preguntas.' } },
    });

    abrir('/c/guitarra/leccion/24');

    expect(await screen.findByText(/Podés intentarlo las veces que quieras/)).toBeInTheDocument();
    fireEvent.click(screen.getByLabelText('Verdadero'));
    fireEvent.click(screen.getByLabelText('La'));
    fireEvent.click(screen.getByRole('button', { name: 'Entregar' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Contestá todas las preguntas.');
  });

  it('una lección bloqueada lleva a la evaluación que falta', async () => {
    conSesion();
    apiDelAlumno({
      extra: {
        'GET cursos/leccion.php': { status: 403, body: { error: 'Para seguir, primero aprobá «Parcial».', bloqueo: { leccion_id: 24, titulo: 'Parcial' } } },
      },
    });

    abrir('/c/guitarra/leccion/23');

    expect(await screen.findByText('Para seguir, primero aprobá «Parcial».')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ir a la evaluación' })).toHaveAttribute('href', '/c/guitarra/leccion/24');
  });

  it('el curso avisa qué hay que aprobar y el temario no abre lo bloqueado', async () => {
    conSesion();
    apiDelAlumno({ datos: curso({ bloqueo: { leccion_id: 24, titulo: 'Parcial 1' } }) });

    abrir('/c/guitarra');

    expect(await screen.findByRole('link', { name: '«Parcial 1»' })).toHaveAttribute('href', '/c/guitarra/leccion/24');
    expect(screen.queryByRole('link', { name: /Lectura/ })).not.toBeInTheDocument();
    expect(screen.getByLabelText('Bloqueada')).toBeInTheDocument();
    expect(screen.getByLabelText('Evaluación')).toBeInTheDocument();
  });
});

// ============================================================ el creador

function editor(rutas = {}, datos = cursoDePrueba()) {
  conSesion();
  const pedidos = simularApi({
    'GET cursos/admin/cursos.php': { body: datos },
    'GET cursos/admin/materiales.php': { body: { materiales: [] } },
    'GET cursos/admin/alumnos.php': { body: { alumnos: [] } },
    'GET cursos/admin/cuestionarios.php': { body: { cuestionarios: [] } },
    ...rutas,
  });
  abrir('/admin/cursos/3');

  return pedidos;
}

function guardada(cambios = {}) {
  return {
    id: 70, lesson_id: 21, tipo: 'pregunta', segundo: 80, titulo: null, minimo_aprobacion: 70, reintentos: 3,
    preguntas: [{ tipo: 'opcion_multiple', enunciado: '¿Qué nota es?', opciones: ['Do', 'Re'], correcta: 1, explicacion: 'Porque sí' }],
    ...cambios,
  };
}

describe('el editor de placas', () => {
  it('arma una placa de pregunta en un minuto del video', async () => {
    const pedidos = editor({ 'POST cursos/admin/cuestionarios.php': { status: 201, body: { id: 70, cuestionarios: [guardada()] } } });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar La mano izquierda' }));
    const seccion = await screen.findByRole('region', { name: 'Placas sobre el video' });
    fireEvent.click(within(seccion).getByRole('button', { name: 'Agregar placa' }));

    const form = within(seccion).getByRole('form', { name: 'Nueva placa' });
    fireEvent.change(within(form).getByLabelText('¿En qué momento del video?'), { target: { value: 'uno' } });
    fireEvent.change(within(form).getByLabelText('Pregunta'), { target: { value: '¿Qué nota es?' } });
    fireEvent.change(within(form).getByLabelText('Opción 1 de la pregunta 1'), { target: { value: 'Do' } });
    fireEvent.change(within(form).getByLabelText('Opción 2 de la pregunta 1'), { target: { value: 'Re' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Agregar opción' }));
    fireEvent.change(within(form).getByLabelText('Opción 3 de la pregunta 1'), { target: { value: 'Mi' } });
    fireEvent.click(within(form).getByLabelText('La opción 2 es la correcta'));
    fireEvent.click(within(form).getByRole('button', { name: 'Quitar la opción 3' }));
    fireEvent.change(within(form).getByLabelText(/Explicación/), { target: { value: 'Porque sí' } });

    // Un momento mal escrito se explica sin ir a la API.
    fireEvent.click(within(form).getByRole('button', { name: 'Guardar placa' }));
    expect(await within(form).findByRole('alert')).toHaveTextContent('minutos:segundos');

    fireEvent.change(within(form).getByLabelText('¿En qué momento del video?'), { target: { value: '1:20' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Guardar placa' }));

    await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/admin/cuestionarios.php')).toBe(true));
    expect(cuerpoDe(pedidos.find((p) => p.clave === 'POST cursos/admin/cuestionarios.php'))).toEqual({
      leccion_id: 21, tipo: 'pregunta', segundo: 80, titulo: '',
      preguntas: [{ tipo: 'opcion_multiple', enunciado: '¿Qué nota es?', opciones: ['Do', 'Re'], correcta: 1, explicacion: 'Porque sí', mostrar_correcta: true }],
    });
    expect(await within(seccion).findByText('1:20')).toBeInTheDocument();
    expect(within(seccion).queryByRole('form')).not.toBeInTheDocument();
  });

  it('una evaluación obligatoria al final, con reintentos ilimitados y verdadero o falso', async () => {
    const pedidos = editor({
      'POST cursos/admin/cuestionarios.php': { status: 201, body: { id: 71, cuestionarios: [] } },
    });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar La mano izquierda' }));
    const seccion = await screen.findByRole('region', { name: 'Placas sobre el video' });
    fireEvent.click(within(seccion).getByRole('button', { name: 'Agregar placa' }));
    const form = within(seccion).getByRole('form', { name: 'Nueva placa' });

    fireEvent.change(within(form).getByLabelText('Tipo de placa'), { target: { value: 'evaluacion' } });
    fireEvent.click(within(form).getByLabelText('Al final del video'));
    expect(within(form).getByLabelText('¿En qué momento del video?')).toBeDisabled();
    expect(within(form).getByLabelText('Mínimo para aprobar (%)')).toHaveValue(70);
    // Sin cantidad, los intentos son ilimitados (es el valor por defecto).
    expect(within(form).getByLabelText('Cantidad de intentos')).toHaveValue(null);
    expect(within(form).getByLabelText('Cantidad de intentos')).toHaveAccessibleDescription(/intentar hasta aprobar/);
    fireEvent.change(within(form).getByLabelText('Mínimo para aprobar (%)'), { target: { value: '80' } });
    fireEvent.change(within(form).getByLabelText('Título (opcional)'), { target: { value: 'Control' } });

    fireEvent.change(within(form).getByLabelText('Pregunta'), { target: { value: 'Uno' } });
    fireEvent.change(within(form).getByLabelText('Opción 1 de la pregunta 1'), { target: { value: 'A' } });
    fireEvent.change(within(form).getByLabelText('Opción 2 de la pregunta 1'), { target: { value: 'B' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Agregar pregunta' }));
    const segunda = within(form).getAllByRole('group').find((g) => g.textContent.startsWith('Pregunta 2'));
    // Esta pregunta sólo cuenta para el puntaje: no muestra la correcta. Cambiar el tipo no pierde la opción.
    fireEvent.click(within(segunda).getByLabelText(/mostrarle al alumno si acertó/));
    fireEvent.change(within(segunda).getByLabelText('Tipo'), { target: { value: 'verdadero_falso' } });
    expect(within(segunda).getByLabelText(/mostrarle al alumno si acertó/)).not.toBeChecked();
    fireEvent.change(within(segunda).getByLabelText('Pregunta'), { target: { value: 'Dos' } });
    fireEvent.click(within(segunda).getByLabelText('Falso es la correcta'));
    fireEvent.click(within(form).getByRole('button', { name: 'Agregar pregunta' }));
    fireEvent.click(within(form).getByRole('button', { name: 'Quitar la pregunta 3' }));

    fireEvent.click(within(form).getByRole('button', { name: 'Guardar placa' }));

    await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/admin/cuestionarios.php')).toBe(true));
    expect(cuerpoDe(pedidos.find((p) => p.clave === 'POST cursos/admin/cuestionarios.php'))).toEqual({
      leccion_id: 21, tipo: 'evaluacion', segundo: null, titulo: 'Control', minimo_aprobacion: '80', intentos: null,
      preguntas: [
        { tipo: 'opcion_multiple', enunciado: 'Uno', opciones: ['A', 'B'], correcta: 0, explicacion: '', mostrar_correcta: true },
        { tipo: 'verdadero_falso', enunciado: 'Dos', correcta: false, explicacion: '', mostrar_correcta: false },
      ],
    });
  });

  it('edita, muestra el error de la API y borra', async () => {
    const pedidos = editor({
      'GET cursos/admin/cuestionarios.php': { body: { cuestionarios: [guardada(), guardada({ id: 72, tipo: 'evaluacion', segundo: null, titulo: 'Final', reintentos: null }), guardada({ id: 73, tipo: 'evaluacion', segundo: 200, titulo: 'Control', reintentos: 2 })] } },
      'PUT cursos/admin/cuestionarios.php': { status: 400, body: { error: 'Ese momento está después del final del video.' } },
      'DELETE cursos/admin/cuestionarios.php': { body: { cuestionarios: [guardada()] } },
    });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar La mano izquierda' }));
    const seccion = await screen.findByRole('region', { name: 'Placas sobre el video' });
    expect(await within(seccion).findByText('Final · 1 pregunta · 70% · intentos ilimitados')).toBeInTheDocument();
    // Se guarda en reintentos (además del primero); el creador ve el total de intentos.
    expect(within(seccion).getByText('Control · 1 pregunta · 70% · 3 intentos')).toBeInTheDocument();
    fireEvent.click(within(seccion).getByRole('button', { name: 'Editar la placa de 3:20' }));
    expect(within(seccion).getByLabelText('Cantidad de intentos')).toHaveValue(3);
    fireEvent.click(within(seccion).getByRole('button', { name: 'Cancelar' }));


    fireEvent.click(within(seccion).getByRole('button', { name: 'Editar la placa de 1:20' }));
    const form = within(seccion).getByRole('form', { name: 'Editar placa' });
    expect(within(form).getByLabelText('¿En qué momento del video?')).toHaveValue('1:20');
    expect(within(form).getByLabelText('La opción 2 es la correcta')).toBeChecked();
    fireEvent.change(within(form).getByLabelText('¿En qué momento del video?'), { target: { value: '99:00' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Guardar placa' }));
    expect(await within(form).findByRole('alert')).toHaveTextContent('después del final');
    expect(ultimo(pedidos, 'PUT cursos/admin/cuestionarios.php').url.searchParams.get('id')).toBe('70');
    fireEvent.click(within(form).getByRole('button', { name: 'Cancelar' }));

    fireEvent.click(within(seccion).getByRole('button', { name: 'Borrar la placa de Al final' }));
    fireEvent.click(within(seccion).getByRole('button', { name: 'No' }));
    fireEvent.click(within(seccion).getByRole('button', { name: 'Borrar la placa de Al final' }));
    fireEvent.click(within(seccion).getByRole('button', { name: 'Sí, borrar' }));
    await waitFor(() => expect(within(seccion).queryByText(/Final ·/)).not.toBeInTheDocument());
    expect(ultimo(pedidos, 'DELETE cursos/admin/cuestionarios.php').url.searchParams.get('id')).toBe('72');
  });

  it('una lección nueva de evaluación queda abierta para armar sus preguntas', async () => {
    const datos = cursoDePrueba();
    const conEvaluacion = cursoDePrueba();
    conEvaluacion.modulos[0].lecciones.push({
      id: 25, titulo: 'Parcial', tipo: 'evaluacion', orden: 2, vista_previa: false, duracion_seg: null, contenido: null, video: null,
    });
    const pedidos = editor({
      'POST cursos/admin/lecciones.php': { status: 201, body: { id: 25, ...conEvaluacion } },
      'POST cursos/admin/cuestionarios.php': { status: 201, body: { id: 80, cuestionarios: [guardada({ id: 80, lesson_id: 25, tipo: 'evaluacion', segundo: null })] } },
    }, datos);

    fireEvent.click(await screen.findByRole('button', { name: 'Agregar lección' }));
    const nueva = screen.getByRole('form', { name: 'Nueva lección' });
    fireEvent.change(within(nueva).getByLabelText('Título de la lección'), { target: { value: 'Parcial' } });
    fireEvent.change(within(nueva).getByLabelText('Tipo'), { target: { value: 'evaluacion' } });
    expect(within(nueva).queryByLabelText('Link del video (YouTube o Vimeo)')).not.toBeInTheDocument();
    expect(within(nueva).getByText('Al guardar la lección vas a poder armar las preguntas de la evaluación.')).toBeInTheDocument();
    fireEvent.change(within(nueva).getByLabelText('Instrucciones antes de las preguntas (opcional)'), { target: { value: 'Suerte' } });
    fireEvent.click(within(nueva).getByRole('button', { name: 'Guardar lección' }));

    const seccion = await screen.findByRole('region', { name: 'Preguntas de la evaluación' });
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/lecciones.php'))).toMatchObject({ tipo: 'evaluacion', video: null, contenido: 'Suerte' });
    expect(screen.getByLabelText('Evaluación')).toBeInTheDocument();

    fireEvent.click(await within(seccion).findByRole('button', { name: 'Armar la evaluación' }));
    const form = within(seccion).getByRole('form', { name: 'Nueva evaluación' });
    expect(within(form).queryByLabelText('Tipo de placa')).not.toBeInTheDocument();
    fireEvent.change(within(form).getByLabelText('Pregunta'), { target: { value: 'Uno' } });
    fireEvent.change(within(form).getByLabelText('Opción 1 de la pregunta 1'), { target: { value: 'A' } });
    fireEvent.change(within(form).getByLabelText('Opción 2 de la pregunta 1'), { target: { value: 'B' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Guardar evaluación' }));

    await waitFor(() => expect(pedidos.some((p) => p.clave === 'POST cursos/admin/cuestionarios.php')).toBe(true));
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/cuestionarios.php'))).toMatchObject({
      leccion_id: 25, tipo: 'evaluacion', segundo: null, minimo_aprobacion: '70', intentos: null,
    });
    expect(await within(seccion).findByRole('button', { name: 'Editar la evaluación' })).toBeInTheDocument();
    expect(within(seccion).queryByRole('button', { name: 'Armar la evaluación' })).not.toBeInTheDocument();
  });

  it('si no puede cargar las placas lo dice', async () => {
    editor({ 'GET cursos/admin/cuestionarios.php': { status: 500, body: { error: 'Se cayó.' } } });

    fireEvent.click(await screen.findByRole('button', { name: 'Editar La mano izquierda' }));
    const seccion = await screen.findByRole('region', { name: 'Placas sobre el video' });

    expect(await within(seccion).findByRole('alert')).toHaveTextContent('Se cayó.');
  });

  it('el cuerpo del formulario', () => {
    const base = {
      tipo: 'pregunta', alFinal: false, momento: '0:45', titulo: '', minimo: '70', intentos: '3',
      preguntas: [{ tipo: 'verdadero_falso', enunciado: 'x', correcta: true, explicacion: '' }, { tipo: 'verdadero_falso', enunciado: 'y', correcta: false, explicacion: '' }],
    };

    expect(cuerpoDelFormulario(base, false)[0]).toEqual({
      tipo: 'pregunta', segundo: 45, titulo: '', preguntas: [{ tipo: 'verdadero_falso', enunciado: 'x', correcta: true, explicacion: '', mostrar_correcta: true }],
    });
    expect(cuerpoDelFormulario({ ...base, momento: 'x' }, true)[0]).toMatchObject({ tipo: 'evaluacion', segundo: null, intentos: '3' });
    expect(cuerpoDelFormulario({ ...base, intentos: ' ' }, true)[0]).toMatchObject({ intentos: null });
    expect(cuerpoDelFormulario({ ...base, momento: 'x' }, false)[0]).toBeNull();
  });
});

function ultimo(pedidos, clave) {
  return [...pedidos].reverse().find((p) => p.clave === clave);
}

describe('resultados en la lista de alumnos', () => {
  const alumno = (cambios = {}) => ({
    id: 1, user_id: 9, nombre: 'Ana', email: 'ana@test.local', origen: 'compra', orden: 'X', otorgado_en: '2026-12-01 10:00:00',
    vence_en: null, revocado_en: null, motivo: null, estado: 'vigente', completadas: 1, lecciones: 3,
    evaluaciones: [
      { cuestionario_id: 60, titulo: 'Parcial 1', intentos: 2, permitidos: 2, restantes: 0, aprobado: false, resuelto: false, bloqueado: true, mejor_puntaje: 50, ultimo_puntaje: 50 },
      { cuestionario_id: 61, titulo: 'Final', intentos: 0, permitidos: null, restantes: null, aprobado: false, resuelto: false, bloqueado: false, mejor_puntaje: null, ultimo_puntaje: null },
    ],
    preguntas: { total: 4, respondidas: 3, acertadas: 2 },
    ...cambios,
  });

  it('muestra aprobado o no, intentos y puntaje, y habilita un intento más', async () => {
    const pedidos = editor({
      'GET cursos/admin/alumnos.php': {
        body: {
          alumnos: [
            alumno(),
            alumno({ id: 2, user_id: 10, nombre: 'Beto', email: 'b@test.local', preguntas: { total: 0, respondidas: 0, acertadas: 0 },
              evaluaciones: [
                { cuestionario_id: 60, titulo: 'Parcial 1', intentos: 1, permitidos: 2, restantes: 1, aprobado: true, resuelto: true, bloqueado: false, mejor_puntaje: 90, ultimo_puntaje: 90 },
                { cuestionario_id: 61, titulo: 'Final', intentos: 3, permitidos: null, restantes: null, aprobado: false, resuelto: false, bloqueado: false, mejor_puntaje: 40, ultimo_puntaje: 40 },
              ] }),
          ],
        },
      },
      'POST cursos/admin/intentos.php': { body: { estado: { intentos: 2, permitidos: 3, restantes: 1, aprobado: false, resuelto: false, bloqueado: false, mejor_puntaje: 50, ultimo_puntaje: 50 } } },
    });

    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    const ana = (await screen.findByText('Ana')).closest('tr');

    expect(within(ana).getByText('Sin intentos · 50%')).toBeInTheDocument();
    expect(within(ana).getByText('2 de 2 intentos')).toBeInTheDocument();
    expect(within(ana).getByText('Sin hacer')).toBeInTheDocument();
    expect(within(ana).getByText('Preguntas del video: 3 de 4 contestadas, 2 bien')).toBeInTheDocument();
    const beto = screen.getByText('Beto').closest('tr');
    expect(within(beto).getByText('Aprobada · 90%')).toBeInTheDocument();
    expect(within(beto).getByText('No aprobada · 40%')).toBeInTheDocument();
    expect(within(beto).getByText('3 intentos')).toBeInTheDocument();
    expect(within(beto).queryByRole('button', { name: 'Habilitar un intento más' })).not.toBeInTheDocument();

    fireEvent.click(within(ana).getByRole('button', { name: 'Habilitar un intento más' }));

    expect(await within(ana).findByText('No aprobada · 50%')).toBeInTheDocument();
    expect(within(ana).getByText('2 de 3 intentos')).toBeInTheDocument();
    expect(cuerpoDe(ultimo(pedidos, 'POST cursos/admin/intentos.php'))).toEqual({ cuestionario_id: 60, user_id: 9, cantidad: 1 });
  });

  it('si no puede habilitar el intento, lo dice y deja la lista', async () => {
    editor({
      'GET cursos/admin/alumnos.php': { body: { alumnos: [alumno()] } },
      'POST cursos/admin/intentos.php': { status: 400, body: { error: 'Esta evaluación ya tiene reintentos ilimitados.' } },
    });

    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Habilitar un intento más' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('reintentos ilimitados');
    expect(screen.getByText('Ana')).toBeInTheDocument();
  });

  it('sin evaluaciones no hay columna', async () => {
    editor({ 'GET cursos/admin/alumnos.php': { body: { alumnos: [alumno({ evaluaciones: [], preguntas: { total: 0, respondidas: 0, acertadas: 0 } })] } } });

    fireEvent.click(await screen.findByRole('tab', { name: 'Alumnos' }));
    await screen.findByText('Ana');

    expect(screen.queryByRole('columnheader', { name: 'Evaluaciones' })).not.toBeInTheDocument();
  });
});
