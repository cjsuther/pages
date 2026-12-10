import { vi } from 'vitest';
import { crearReproductor, reproductorVimeo, reproductorYouTube } from '../src/video/reproductor';
import { crearSeguimiento, desdeDonde, llegoAlFinal } from '../src/video/seguimiento';
import { urlDeEmbed } from '../src/video/videos';
import { reiniciar, simularYouTube, simularVimeo } from './ayudantes';

beforeEach(reiniciar);

const esperar = () => new Promise((r) => { setTimeout(r, 0); });

describe('reanudar donde quedó', () => {
  it('YouTube arranca con start y Vimeo con #t', () => {
    const yt = new URL(urlDeEmbed({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, 'https://cursos.rezon.ar', 125.7));
    expect(yt.searchParams.get('start')).toBe('125');

    expect(urlDeEmbed({ proveedor: 'vimeo', id: '123', hash: 'ab' }, 'x', 90))
      .toBe('https://player.vimeo.com/video/123?h=ab&dnt=1#t=90s');
    expect(urlDeEmbed({ proveedor: 'vimeo', id: '123' }, 'x', 0)).toBe('https://player.vimeo.com/video/123?dnt=1');
    expect(new URL(urlDeEmbed({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, 'x', -3)).searchParams.has('start')).toBe(false);
  });

  it.each([
    [0, 600, false, 0],
    [3, 600, false, 0],
    [125, 600, false, 125],
    [595, 600, false, 0],
    [300, 600, true, 0],
    [300, null, false, 300],
  ])('visto %s de %s (completada: %s) → arranca en %s', (visto, duracion, completada, esperado) => {
    expect(desdeDonde(visto, duracion, completada)).toBe(esperado);
  });
});

describe('adaptador de YouTube', () => {
  it('avisa cuando está listo y, mientras reproduce, por dónde va', async () => {
    vi.useFakeTimers();

    try {
      const players = simularYouTube({ duracion: 600 });
      const ev = { alListo: vi.fn(), alProgreso: vi.fn(), alPausa: vi.fn(), alFin: vi.fn() };
      const r = await reproductorYouTube(document.createElement('iframe'), ev, { cadaMs: 500 });
      const p = players[0];

      p.eventos.onReady();
      expect(ev.alListo).toHaveBeenCalledWith({ duracion: 600 });

      p.tiempo = 10;
      p.eventos.onStateChange({ data: 1 });
      expect(ev.alProgreso).toHaveBeenLastCalledWith(10, 600);

      p.tiempo = 11;
      vi.advanceTimersByTime(500);
      expect(ev.alProgreso).toHaveBeenLastCalledWith(11, 600);

      p.tiempo = 12;
      p.eventos.onStateChange({ data: 2 });
      expect(ev.alPausa).toHaveBeenCalledWith(12);
      const llamadas = ev.alProgreso.mock.calls.length;
      vi.advanceTimersByTime(2000);
      expect(ev.alProgreso.mock.calls.length).toBe(llamadas);

      p.eventos.onStateChange({ data: 0 });
      expect(ev.alFin).toHaveBeenCalled();

      expect(await r.tiempoActual()).toBe(12);
      r.irA(30);
      expect(p.seekTo).toHaveBeenCalledWith(30, true);
      r.pausar();
      expect(p.pauseVideo).toHaveBeenCalled();

      r.destruir();
      p.eventos.onStateChange({ data: 1 });
      vi.advanceTimersByTime(2000);
      expect(ev.alProgreso.mock.calls.length).toBe(llamadas);
    } finally {
      vi.useRealTimers();
    }
  });

  it('al buscar otro punto (cargando) avisa el salto y deja de preguntar la posición', async () => {
    vi.useFakeTimers();

    try {
      const players = simularYouTube({ duracion: 600 });
      const ev = { alProgreso: vi.fn(), alSalto: vi.fn() };
      await reproductorYouTube(document.createElement('iframe'), ev, { cadaMs: 500 });
      const p = players[0];

      p.tiempo = 10;
      p.eventos.onStateChange({ data: 1 });
      p.tiempo = 400;
      p.eventos.onStateChange({ data: 3 });
      expect(ev.alSalto).toHaveBeenCalledWith(400);
      const llamadas = ev.alProgreso.mock.calls.length;
      vi.advanceTimersByTime(2000);
      expect(ev.alProgreso.mock.calls.length).toBe(llamadas);
    } finally {
      vi.useRealTimers();
    }
  });

  it('Vimeo avisa el salto con seeked', async () => {
    const players = simularVimeo({ duracion: 600 });
    const ev = { alSalto: vi.fn() };
    await reproductorVimeo(document.createElement('iframe'), ev);

    players[0].eventos.seeked({ seconds: 321.5 });
    players[0].eventos.seeked(undefined);
    expect(ev.alSalto.mock.calls).toEqual([[321.5], [0]]);
  });

  it('traduce los errores de la IFrame API', async () => {
    const players = simularYouTube();
    const alError = vi.fn();
    await reproductorYouTube(document.createElement('iframe'), { alError });

    players[0].eventos.onError({ data: 150 });

    expect(alError).toHaveBeenCalledWith('embed_deshabilitado');
  });

  it('sin duración ni posición válidas no inventa números', async () => {
    const players = simularYouTube({ duracion: 0 });
    const alProgreso = vi.fn();
    const alListo = vi.fn();
    const r = await reproductorYouTube(document.createElement('iframe'), { alProgreso, alListo });
    players[0].getCurrentTime = () => NaN;

    players[0].eventos.onReady();
    players[0].eventos.onStateChange({ data: 1 });

    expect(alListo).toHaveBeenCalledWith({ duracion: null });
    expect(alProgreso).toHaveBeenCalledWith(0, null);
    r.destruir();
  });
});

describe('adaptador de Vimeo', () => {
  it('pasa timeupdate, pausa, fin y la duración', async () => {
    const players = simularVimeo({ duracion: 300 });
    const ev = { alListo: vi.fn(), alProgreso: vi.fn(), alPausa: vi.fn(), alFin: vi.fn(), alError: vi.fn() };
    const r = await reproductorVimeo(document.createElement('iframe'), ev);
    const p = players[0];
    await esperar();

    expect(ev.alListo).toHaveBeenCalledWith({ duracion: 300 });

    p.eventos.timeupdate({ seconds: 12.5, duration: 300 });
    expect(ev.alProgreso).toHaveBeenCalledWith(12.5, 300);
    p.eventos.pause({ seconds: 13 });
    expect(ev.alPausa).toHaveBeenCalledWith(13);
    p.eventos.ended();
    expect(ev.alFin).toHaveBeenCalled();
    p.eventos.error({ name: 'PrivacyError' });
    expect(ev.alError).toHaveBeenCalledWith('dominio');

    expect(await r.tiempoActual()).toBe(42);
    r.irA(5);
    expect(p.setCurrentTime).toHaveBeenCalledWith(5);
    r.pausar();
    expect(p.pause).toHaveBeenCalled();

    r.destruir();
    p.eventos.timeupdate({ seconds: 99 });
    expect(ev.alProgreso).toHaveBeenCalledTimes(1);
  });

  it('un video privado falla al cargar', async () => {
    simularVimeo({ listo: Promise.reject(Object.assign(new Error('x'), { name: 'PasswordError' })) });
    const alError = vi.fn();
    await reproductorVimeo(document.createElement('iframe'), { alError });
    await esperar();

    expect(alError).toHaveBeenCalledWith('contrasena');
  });

  it('si no sabe la duración, igual queda listo', async () => {
    simularVimeo({ duracion: new Error('sin duración') });
    const alListo = vi.fn();
    await reproductorVimeo(document.createElement('iframe'), { alListo });
    await esperar();

    expect(alListo).toHaveBeenCalledWith({ duracion: null });
  });
});

describe('elegir el adaptador', () => {
  it('por el servicio del video', async () => {
    simularYouTube();
    simularVimeo();

    await crearReproductor({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, document.createElement('iframe'), {});
    await crearReproductor({ proveedor: 'vimeo', id: '1' }, document.createElement('iframe'), {});

    expect(window.YT.Player).toHaveBeenCalledTimes(1);
    expect(window.Vimeo.Player).toHaveBeenCalledTimes(1);
    await expect(crearReproductor({ proveedor: 'otro', id: '1' }, null, {})).rejects.toThrow('desconocido');
  });
});

describe('seguimiento del progreso', () => {
  function armar(opciones = {}) {
    let reloj = 0;
    const envios = [];
    const s = crearSeguimiento({
      enviar: (datos) => { envios.push(datos); return Promise.resolve(); },
      ahora: () => reloj,
      cadaMs: 15000,
      ...opciones,
    });

    return { s, envios, pasar: (ms) => { reloj += ms; } };
  }

  it('completa al 95 %', () => {
    expect(llegoAlFinal(540, 600)).toBe(false);
    expect(llegoAlFinal(569, 600)).toBe(false);
    expect(llegoAlFinal(570, 600)).toBe(true);
    expect(llegoAlFinal(570, null)).toBe(false);
  });

  it('manda cada 15 s la posición máxima, no cada vez que el reproductor habla', async () => {
    const { s, envios, pasar } = armar({ duracion: 600 });

    await s.posicion(5);
    await s.posicion(10);
    expect(envios).toEqual([]);

    pasar(15000);
    await s.posicion(20);
    expect(envios).toEqual([{ segundos: 20, completada: false }]);

    // Vuelve atrás a repasar: lo visto no baja.
    pasar(15000);
    await s.posicion(3);
    expect(envios).toHaveLength(1);
    expect(s.maximo).toBe(20);
  });

  it('al pausar guarda ya, y no repite lo que ya mandó', async () => {
    const { s, envios } = armar();

    await s.pausa(33);
    await s.pausa(33);
    await s.guardar();

    expect(envios).toEqual([{ segundos: 33, completada: false }]);
  });

  it('al llegar al 95 % la marca completada una sola vez y avisa', async () => {
    const alCompletar = vi.fn();
    const { s, envios } = armar({ duracion: 100, alCompletar });

    await s.posicion(50);
    await s.posicion(90, 100);
    await s.posicion(95, 100);
    await s.posicion(97, 100);

    expect(alCompletar).toHaveBeenCalledTimes(1);
    expect(envios).toEqual([{ segundos: 95, completada: true }]);
    expect(s.completada).toBe(true);
  });

  it('usa la duración del reproductor si el editor no la guardó', async () => {
    const { s, envios } = armar({ duracion: null });

    await s.posicion(96, 100);

    expect(envios).toEqual([{ segundos: 96, completada: true }]);
  });

  it('el fin del video la completa, con la posición al final', async () => {
    const { s, envios } = armar({ duracion: 200 });

    await s.posicion(10);
    await s.fin();

    expect(envios).toEqual([{ segundos: 200, completada: true }]);
  });

  it('una lección ya completada no vuelve a avisar', async () => {
    const alCompletar = vi.fn();
    const { s, envios } = armar({ completada: true, inicial: 100, duracion: 100, alCompletar });

    await s.fin();

    expect(alCompletar).not.toHaveBeenCalled();
    expect(envios).toEqual([]);
  });

  it('si el envío falla, lo reintenta en el próximo', async () => {
    let falla = true;
    const envios = [];
    const s = crearSeguimiento({
      enviar: (datos) => {
        envios.push(datos);
        return falla ? Promise.reject(new Error('sin red')) : Promise.resolve();
      },
    });

    await s.pausa(40);
    falla = false;
    await s.guardar();
    await s.guardar();

    expect(envios).toEqual([{ segundos: 40, completada: false }, { segundos: 40, completada: false }]);
  });
});
