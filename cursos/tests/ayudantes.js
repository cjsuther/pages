import { vi } from 'vitest';
import { reiniciarParaTests } from '../src/auth/sesion';
import { olvidarScripts } from '../src/video/videos';

export const API = 'https://rezon.ar/api';

/**
 * Simula la API de rezon.ar. `rutas` es { 'MÉTODO camino': respuesta }, donde
 * el camino va sin la base ni el query (p. ej. 'GET cursos/admin/cursos.php')
 * y la respuesta es { status, body } o una función (url, opciones) que la
 * devuelve. Cada pedido queda en `pedidos`.
 *
 * El refresco del token (oauth/token.php) contesta solo, salvo que se pise.
 */
export function simularApi(rutas = {}) {
  const pedidos = [];

  global.fetch = vi.fn(async (url, opciones = {}) => {
    const metodo = (opciones.method || 'GET').toUpperCase();
    const u = new URL(url);
    const camino = u.pathname.replace(/^\/api\//, '');
    const clave = `${metodo} ${camino}`;
    pedidos.push({ clave, url: u, opciones });

    let respuesta = rutas[clave];

    if (respuesta === undefined && clave === 'POST oauth/token.php') {
      respuesta = { status: 200, body: { access_token: 'acceso-nuevo', refresh_token: 'refresco-nuevo', expires_in: 3600 } };
    }

    if (respuesta === undefined && clave === 'POST oauth/revocar.php') {
      respuesta = { status: 200, body: {} };
    }

    if (typeof respuesta === 'function') {
      respuesta = await respuesta(u, opciones);
    }

    if (respuesta === undefined) {
      throw new Error(`pedido no simulado: ${clave}`);
    }

    const status = respuesta.status === undefined ? 200 : respuesta.status;

    return {
      ok: status >= 200 && status < 300,
      status,
      json: async () => {
        if (respuesta.body === undefined) {
          throw new Error('sin cuerpo');
        }

        return respuesta.body;
      },
      blob: async () => new Blob([respuesta.archivo || 'xlsx']),
    };
  });

  return pedidos;
}

/** Deja una sesión guardada (el refresco); el acceso se pide al usarla. */
export function conSesion() {
  localStorage.setItem('cursos.refresco', 'refresco-guardado');
}

export function cuerpoDe(pedido) {
  return pedido.opciones.body ? JSON.parse(pedido.opciones.body) : null;
}

export function reiniciar() {
  reiniciarParaTests();
  olvidarScripts();
  delete window.YT;
  delete window.Vimeo;
  delete window.onYouTubeIframeAPIReady;
}

/** Un curso como lo devuelve el backend, con un módulo y una lección de video. */
export function cursoDePrueba(cambios = {}) {
  return {
    curso: {
      id: 3, page_id: 5, slug: 'guitarra', titulo: 'Guitarra desde cero', descripcion: null, portada_url: null,
      estado: 'borrador', precio: 10000, acceso_dias: null, cargos_al_comprador: false,
      url: 'https://cursos.rezon.ar/c/guitarra', publicado_en: null, ...(cambios.curso || {}),
    },
    modulos: cambios.modulos || [
      {
        id: 8, titulo: 'Primeros acordes', orden: 0,
        lecciones: [
          {
            id: 21, titulo: 'La mano izquierda', tipo: 'video', orden: 0, vista_previa: false, duracion_seg: 754,
            contenido: null,
            video: {
              proveedor: 'vimeo', id: '123456789', hash: 'abcdef1234', estado: 'ok', url: 'https://vimeo.com/123456789/abcdef1234',
              titulo: 'Clase 1', miniatura: null, verificado_en: '2026-12-09 10:00:00', error: null, mensaje: null,
            },
          },
          {
            id: 22, titulo: 'Lectura', tipo: 'texto', orden: 1, vista_previa: true, duracion_seg: null,
            contenido: 'Hola', video: null,
          },
        ],
      },
    ],
  };
}

/** Un YT.Player de mentira con posición y estado que maneja el test. */
export function simularYouTube({ duracion = 600 } = {}) {
  const players = [];
  window.YT = {
    PlayerState: { ENDED: 0, PLAYING: 1, PAUSED: 2 },
    Player: vi.fn(function Player(elemento, opciones) {
      this.elemento = elemento;
      this.eventos = opciones.events;
      this.tiempo = 0;
      this.getCurrentTime = () => this.tiempo;
      this.getDuration = () => duracion;
      this.pauseVideo = vi.fn();
      this.playVideo = vi.fn();
      this.seekTo = vi.fn((t) => { this.tiempo = t; });
      players.push(this);
    }),
  };

  return players;
}

/** El Player SDK de Vimeo de mentira. */
export function simularVimeo({ duracion = 600, listo = Promise.resolve() } = {}) {
  const players = [];
  window.Vimeo = {
    Player: vi.fn(function Player(elemento) {
      this.elemento = elemento;
      this.eventos = {};
      this.on = (nombre, fn) => { this.eventos[nombre] = fn; };
      this.ready = () => listo;
      this.getDuration = () => (duracion instanceof Error ? Promise.reject(duracion) : Promise.resolve(duracion));
      this.getCurrentTime = vi.fn(() => Promise.resolve(42));
      this.setCurrentTime = vi.fn(() => Promise.resolve());
      this.pause = vi.fn(() => Promise.resolve());
      this.play = vi.fn(() => Promise.resolve());
      players.push(this);
    }),
  };

  return players;
}
