// El reproductor del alumno (docs/ANALISIS-CURSOS.md §6.3): un adaptador por
// servicio que expone lo mismo, así la lección no sabe si el video es de
// YouTube o de Vimeo.
//
//   pausar(), reanudar(), tiempoActual(), irA(segundos), destruir()
//   eventos: alListo({ duracion }), alProgreso(segundos, duracion),
//            alPausa(segundos), alSalto(segundos), alFin(), alError(motivo)
//
// alSalto avisa que el reproductor se movió sin estar reproduciendo (el
// alumno buscó otro punto, o se quedó cargando): sirve para no dejar
// adelantar (adelanto.js).
//
// El iframe lo arma la app (urlDeEmbed); acá sólo se le conecta la API.

import { cargarVimeo, cargarYouTube, motivoDeVimeo, motivoDeYouTube } from './videos';

// La IFrame API de YouTube no tiene evento de avance: mientras reproduce se
// le pregunta la posición cada medio segundo.
export const CADA_MS_YOUTUBE = 500;

const nada = () => {};

function conEventos(eventos) {
  return {
    alListo: eventos.alListo || nada,
    alProgreso: eventos.alProgreso || nada,
    alPausa: eventos.alPausa || nada,
    alSalto: eventos.alSalto || nada,
    alFin: eventos.alFin || nada,
    alError: eventos.alError || nada,
  };
}

/** Adaptador de la IFrame API de YouTube. */
export async function reproductorYouTube(iframe, eventos = {}, { cadaMs = CADA_MS_YOUTUBE } = {}) {
  const ev = conEventos(eventos);
  const YT = await cargarYouTube();
  const estados = { ENDED: 0, PLAYING: 1, PAUSED: 2, BUFFERING: 3, ...(YT.PlayerState || {}) };
  let reloj = null;
  let activo = true;
  let player = null;

  const posicion = () => {
    const t = player && typeof player.getCurrentTime === 'function' ? Number(player.getCurrentTime()) : 0;

    return Number.isFinite(t) ? t : 0;
  };
  const duracion = () => {
    const d = player && typeof player.getDuration === 'function' ? Number(player.getDuration()) : 0;

    return Number.isFinite(d) && d > 0 ? d : null;
  };
  const parar = () => {
    if (reloj) {
      clearInterval(reloj);
      reloj = null;
    }
  };

  player = new YT.Player(iframe, {
    events: {
      onReady: () => {
        if (activo) {
          ev.alListo({ duracion: duracion() });
        }
      },
      onStateChange: (e) => {
        if (!activo) {
          return;
        }

        if (e.data === estados.PLAYING) {
          if (!reloj) {
            reloj = setInterval(() => ev.alProgreso(posicion(), duracion()), cadaMs);
          }

          ev.alProgreso(posicion(), duracion());
        } else if (e.data === estados.PAUSED) {
          parar();
          ev.alPausa(posicion());
        } else if (e.data === estados.ENDED) {
          parar();
          ev.alFin();
        } else if (e.data === estados.BUFFERING) {
          // Al buscar otro punto, YouTube pasa por "cargando" antes de seguir.
          parar();
          ev.alSalto(posicion());
        }
      },
      onError: (e) => {
        if (activo) {
          parar();
          ev.alError(motivoDeYouTube(e.data));
        }
      },
    },
  });

  return {
    pausar: () => player.pauseVideo && player.pauseVideo(),
    reanudar: () => player.playVideo && player.playVideo(),
    tiempoActual: async () => posicion(),
    irA: (segundos) => player.seekTo && player.seekTo(segundos, true),
    destruir: () => {
      activo = false;
      parar();
    },
  };
}

/** Adaptador del Player SDK de Vimeo. */
export async function reproductorVimeo(iframe, eventos = {}) {
  const ev = conEventos(eventos);
  const Vimeo = await cargarVimeo();
  const player = new Vimeo.Player(iframe);
  let activo = true;
  const si = (fn) => (...args) => {
    if (activo) {
      fn(...args);
    }
  };

  // timeupdate llega "generalmente cada 250 ms" con { seconds, duration }.
  player.on('timeupdate', si((d) => ev.alProgreso(Number(d && d.seconds) || 0, Number(d && d.duration) || null)));
  player.on('pause', si((d) => ev.alPausa(Number(d && d.seconds) || 0)));
  player.on('seeked', si((d) => ev.alSalto(Number(d && d.seconds) || 0)));
  player.on('ended', si(() => ev.alFin()));
  player.on('error', si((e) => ev.alError(motivoDeVimeo(e))));

  player.ready()
    .then(() => player.getDuration().catch(() => null))
    .then(si((duracion) => ev.alListo({ duracion: Number(duracion) || null })))
    .catch(si((e) => ev.alError(motivoDeVimeo(e))));

  return {
    pausar: () => player.pause(),
    reanudar: () => player.play(),
    tiempoActual: () => player.getCurrentTime(),
    irA: (segundos) => player.setCurrentTime(segundos),
    destruir: () => {
      activo = false;
    },
  };
}

/** El adaptador que corresponde al servicio del video. */
export function crearReproductor(video, iframe, eventos, opciones) {
  if (video && video.proveedor === 'youtube') {
    return reproductorYouTube(iframe, eventos, opciones);
  }

  if (video && video.proveedor === 'vimeo') {
    return reproductorVimeo(iframe, eventos);
  }

  return Promise.reject(new Error('Servicio de video desconocido'));
}
