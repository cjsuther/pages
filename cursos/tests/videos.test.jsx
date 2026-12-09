import React from 'react';
import { vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import {
  cargarVimeo, cargarYouTube, escuchar, mensajeDe, mismoVideo, motivoDeVimeo, motivoDeYouTube, SCRIPT_VIMEO,
  SCRIPT_YOUTUBE, urlDeEmbed, videoValido,
} from '../src/video/videos';
import PruebaDeVideo from '../src/components/PruebaDeVideo';
import { reiniciar } from './ayudantes';

beforeEach(reiniciar);
afterEach(() => {
  document.head.querySelectorAll('script').forEach((s) => s.remove());
});

/** Un YT.Player de mentira que guarda sus eventos para dispararlos desde el test. */
function simularYouTube(duracion = 754) {
  const players = [];
  window.YT = {
    PlayerState: { PLAYING: 1 },
    Player: vi.fn(function Player(elemento, opciones) {
      this.elemento = elemento;
      this.eventos = opciones.events;
      this.getDuration = () => duracion;
      players.push(this);
    }),
  };

  return players;
}

/** Lo mismo para el Player SDK de Vimeo. */
function simularVimeo({ duracion = 600, listo = Promise.resolve() } = {}) {
  const players = [];
  window.Vimeo = {
    Player: vi.fn(function Player(elemento) {
      this.elemento = elemento;
      this.eventos = {};
      this.on = (nombre, fn) => { this.eventos[nombre] = fn; };
      this.getDuration = () => (duracion instanceof Error ? Promise.reject(duracion) : Promise.resolve(duracion));
      this.ready = () => listo;
      players.push(this);
    }),
  };

  return players;
}

describe('armar el reproductor', () => {
  it('YouTube en modo de privacidad mejorada y con la IFrame API', () => {
    const url = new URL(urlDeEmbed({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, 'https://cursos.rezon.ar'));

    expect(url.origin + url.pathname).toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');
    expect(url.searchParams.get('enablejsapi')).toBe('1');
    expect(url.searchParams.get('origin')).toBe('https://cursos.rezon.ar');
  });

  it('Vimeo con el hash de los no listados', () => {
    expect(urlDeEmbed({ proveedor: 'vimeo', id: '123456789', hash: 'abcdef1234' }))
      .toBe('https://player.vimeo.com/video/123456789?h=abcdef1234&dnt=1');
    expect(urlDeEmbed({ proveedor: 'vimeo', id: '123456789', hash: null }))
      .toBe('https://player.vimeo.com/video/123456789?dnt=1');
  });

  it.each([
    [null],
    [{ proveedor: 'dailymotion', id: 'x7tgad0' }],
    [{ proveedor: 'youtube', id: '"><script>' }],
    [{ proveedor: 'youtube', id: 'dQw4w9WgXcQ', hash: 'abc' }],
    [{ proveedor: 'vimeo', id: '123', hash: '../x' }],
    [{ proveedor: 'vimeo', id: 'abc' }],
  ])('no arma nada con un video que no tiene la forma esperada (%j)', (video) => {
    expect(videoValido(video)).toBe(false);
    expect(urlDeEmbed(video)).toBeNull();
  });

  it('compara videos por servicio, id y hash', () => {
    expect(mismoVideo({ proveedor: 'vimeo', id: '1', hash: 'a' }, { proveedor: 'vimeo', id: 1, hash: 'a', url: 'x' })).toBe(true);
    expect(mismoVideo({ proveedor: 'vimeo', id: '1', hash: null }, { proveedor: 'vimeo', id: '1' })).toBe(true);
    expect(mismoVideo({ proveedor: 'vimeo', id: '1', hash: 'a' }, { proveedor: 'vimeo', id: '1', hash: 'b' })).toBe(false);
    expect(mismoVideo(null, { proveedor: 'vimeo', id: '1' })).toBe(false);
  });

  it('traduce los errores de cada reproductor', () => {
    expect(motivoDeYouTube(100)).toBe('no_encontrado');
    expect(motivoDeYouTube(2)).toBe('no_encontrado');
    expect(motivoDeYouTube(101)).toBe('embed_deshabilitado');
    expect(motivoDeYouTube(150)).toBe('embed_deshabilitado');
    expect(motivoDeYouTube(5)).toBe('reproductor');
    expect(motivoDeVimeo({ name: 'PrivacyError' })).toBe('dominio');
    expect(motivoDeVimeo({ name: 'PasswordError' })).toBe('contrasena');
    expect(motivoDeVimeo({ name: 'NotFoundError' })).toBe('no_encontrado');
    expect(motivoDeVimeo(undefined)).toBe('reproductor');
    expect(mensajeDe('dominio')).toContain('cursos.rezon.ar');
    expect(mensajeDe('inventado')).toBe(mensajeDe('reproductor'));
  });
});

describe('cargar las APIs', () => {
  it('la IFrame API de YouTube se carga una vez y espera a que avise', async () => {
    const anterior = vi.fn();
    window.onYouTubeIframeAPIReady = anterior;

    const a = cargarYouTube();
    const b = cargarYouTube();
    const scripts = document.head.querySelectorAll(`script[src="${SCRIPT_YOUTUBE}"]`);
    expect(scripts).toHaveLength(1);

    window.YT = { Player: vi.fn() };
    window.onYouTubeIframeAPIReady();

    expect(await a).toBe(window.YT);
    expect(await b).toBe(window.YT);
    expect(anterior).toHaveBeenCalled();
    expect(await cargarYouTube()).toBe(window.YT);
  });

  it('si el script de YouTube no carga, se puede volver a intentar', async () => {
    const a = cargarYouTube();
    document.head.querySelector('script').onerror();
    await expect(a).rejects.toThrow('No se pudo cargar');

    cargarYouTube();
    expect(document.head.querySelectorAll(`script[src="${SCRIPT_YOUTUBE}"]`)).toHaveLength(2);
  });

  it('el SDK de Vimeo se carga de su script oficial', async () => {
    const a = cargarVimeo();
    const script = document.head.querySelector(`script[src="${SCRIPT_VIMEO}"]`);
    window.Vimeo = { Player: vi.fn() };
    script.onload();

    expect(await a).toBe(window.Vimeo);
    expect(await cargarVimeo()).toBe(window.Vimeo);
  });

  it('si el script de Vimeo no carga, falla y se puede reintentar', async () => {
    const a = cargarVimeo();
    document.head.querySelector('script').onerror();
    await expect(a).rejects.toThrow();

    cargarVimeo();
    expect(document.head.querySelectorAll(`script[src="${SCRIPT_VIMEO}"]`)).toHaveLength(2);
  });
});

describe('escuchar al reproductor', () => {
  it('YouTube: avisa una vez cuando arranca, con la duración', async () => {
    const players = simularYouTube();
    const alResultado = vi.fn();
    const iframe = document.createElement('iframe');

    await escuchar({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, iframe, alResultado);
    players[0].eventos.onStateChange({ data: 2 });
    players[0].eventos.onStateChange({ data: 1 });
    players[0].eventos.onStateChange({ data: 1 });

    expect(players[0].elemento).toBe(iframe);
    expect(alResultado).toHaveBeenCalledTimes(1);
    expect(alResultado).toHaveBeenCalledWith({ ok: true, duracion: 754 });
  });

  it('YouTube: un error dice el motivo', async () => {
    const players = simularYouTube();
    const alResultado = vi.fn();

    await escuchar({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, document.createElement('iframe'), alResultado);
    players[0].eventos.onError({ data: 150 });

    expect(alResultado).toHaveBeenCalledWith({ ok: false, motivo: 'embed_deshabilitado' });
  });

  it('Vimeo: avisa cuando arranca y cuando no se puede ver', async () => {
    const players = simularVimeo();
    const alResultado = vi.fn();

    await escuchar({ proveedor: 'vimeo', id: '1' }, document.createElement('iframe'), alResultado);
    players[0].eventos.play();
    await waitFor(() => expect(alResultado).toHaveBeenCalledWith({ ok: true, duracion: 600 }));

    const otro = vi.fn();
    await escuchar({ proveedor: 'vimeo', id: '1' }, document.createElement('iframe'), otro);
    players[1].eventos.error({ name: 'PrivacyError' });
    expect(otro).toHaveBeenCalledWith({ ok: false, motivo: 'dominio' });
  });

  it('Vimeo: si no está listo es un error, y sin duración igual anda', async () => {
    const error = new Error('x');
    error.name = 'PasswordError';
    simularVimeo({ listo: Promise.reject(error) });
    const alResultado = vi.fn();

    await escuchar({ proveedor: 'vimeo', id: '1' }, document.createElement('iframe'), alResultado);
    await waitFor(() => expect(alResultado).toHaveBeenCalledWith({ ok: false, motivo: 'contrasena' }));

    const players = simularVimeo({ duracion: new Error('sin duración') });
    const otro = vi.fn();
    await escuchar({ proveedor: 'vimeo', id: '1' }, document.createElement('iframe'), otro);
    players[0].eventos.play();
    await waitFor(() => expect(otro).toHaveBeenCalledWith({ ok: true, duracion: null }));
  });

  it('desconectado, no avisa más', async () => {
    const players = simularYouTube();
    const alResultado = vi.fn();

    const desconectar = await escuchar({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, document.createElement('iframe'), alResultado);
    desconectar();
    players[0].eventos.onStateChange({ data: 1 });

    expect(alResultado).not.toHaveBeenCalled();
  });
});

describe('<PruebaDeVideo>', () => {
  it('muestra el reproductor y dice que se ve bien cuando arranca', async () => {
    const players = simularYouTube();
    const alResultado = vi.fn();

    render(<PruebaDeVideo video={{ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }} alResultado={alResultado} />);

    const iframe = screen.getByTitle('Vista previa del video');
    expect(iframe.getAttribute('src')).toContain('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');
    expect(screen.getByText(/Dale play/)).toBeInTheDocument();

    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.onStateChange({ data: 1 }));

    expect(await screen.findByRole('status')).toHaveTextContent('se reproduce bien');
    expect(alResultado).toHaveBeenCalledWith({ ok: true, duracion: 754 });
  });

  it('si no se puede ver, dice por qué', async () => {
    const players = simularVimeo();

    render(<PruebaDeVideo video={{ proveedor: 'vimeo', id: '123456789', hash: 'abcdef1234' }} />);

    await waitFor(() => expect(players).toHaveLength(1));
    act(() => players[0].eventos.error({ name: 'PrivacyError' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('no permite verse en cursos.rezon.ar');
  });

  it('si la API no carga, lo dice sin romper la vista previa', async () => {
    render(<PruebaDeVideo video={{ proveedor: 'vimeo', id: '1' }} />);

    document.head.querySelector('script').onerror();

    expect(await screen.findByRole('alert')).toHaveTextContent('No pudimos cargar el reproductor');
    expect(screen.getByTitle('Vista previa del video')).toBeInTheDocument();
  });

  it('con un video inválido no dibuja nada', () => {
    const { container } = render(<PruebaDeVideo video={{ proveedor: 'youtube', id: 'malo' }} />);

    expect(container).toBeEmptyDOMElement();
  });

  it('al desmontarse no avisa', async () => {
    const players = simularYouTube();
    const alResultado = vi.fn();
    const { unmount } = render(<PruebaDeVideo video={{ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }} alResultado={alResultado} />);

    await waitFor(() => expect(players).toHaveLength(1));
    unmount();
    players[0].eventos.onStateChange({ data: 1 });

    expect(alResultado).not.toHaveBeenCalled();
  });
});
