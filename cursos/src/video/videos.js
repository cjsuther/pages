// Los reproductores de YouTube y Vimeo (docs/ANALISIS-CURSOS.md §6.3).
//
// El iframe lo arma siempre esta app con el servicio + id (+ hash) que
// guardó el backend, contra una lista fija de hosts: nunca se usa un link ni
// HTML que venga de afuera. Los mismos hosts están en la CSP de
// cursos-publico/.htaccess (frame-src y script-src).

const FORMAS = {
  youtube: /^[A-Za-z0-9_-]{11}$/,
  vimeo: /^[0-9]{1,15}$/,
};

const HASH = /^[A-Za-z0-9]{1,64}$/;

export const SCRIPT_YOUTUBE = 'https://www.youtube.com/iframe_api';
export const SCRIPT_VIMEO = 'https://player.vimeo.com/api/player.js';

/** Por qué un video no se ve, como lo dice el backend (Videos::MOTIVOS). */
export const MOTIVOS = {
  no_encontrado: 'El video no existe o se borró.',
  privado: 'El video es privado o no se puede insertar en otros sitios.',
  restringido: 'El video está restringido: puede ser privado o estar limitado a otros dominios.',
  embed_deshabilitado: 'El video no permite que se lo inserte en otros sitios.',
  dominio: 'El video no permite verse en cursos.rezon.ar.',
  contrasena: 'El video tiene contraseña: así no se puede ver dentro del curso.',
  reproductor: 'El reproductor no pudo cargar el video.',
  sin_respuesta: 'No pudimos comprobar el video: el servicio no respondió.',
};

export function mensajeDe(motivo) {
  return MOTIVOS[motivo] || MOTIVOS.reproductor;
}

/** Si el video tiene la forma de su servicio. */
export function videoValido(video) {
  if (!video || !FORMAS[video.proveedor] || !FORMAS[video.proveedor].test(String(video.id))) {
    return false;
  }

  return !video.hash || (video.proveedor === 'vimeo' && HASH.test(video.hash));
}

/**
 * El src del iframe, o null si el video no tiene la forma esperada.
 *
 * `inicio` (segundos) arranca el video ahí: es como se reanuda una lección
 * sin tener que hacer saltar al reproductor después de cargar.
 *
 * `sinAdelantar`: apaga los atajos de teclado del reproductor (las flechas
 * adelantan de a 5 s). La barra de avance no se puede sacar sin sacar todos
 * los controles; los saltos los vuelve atrás adelanto.js.
 */
export function urlDeEmbed(video, origen = window.location.origin, inicio = 0, { sinAdelantar = false } = {}) {
  if (!videoValido(video)) {
    return null;
  }

  const desde = Math.max(0, Math.floor(Number(inicio) || 0));

  if (video.proveedor === 'youtube') {
    // Modo de privacidad mejorada; enablejsapi para la IFrame API.
    // playsinline: en el iPhone se ve dentro de la página, no en el reproductor del sistema.
    const params = new URLSearchParams({ enablejsapi: '1', rel: '0', playsinline: '1', origin: origen });

    if (sinAdelantar) {
      params.set('disablekb', '1');
    }

    if (desde > 0) {
      params.set('start', String(desde));
    }

    return `https://www.youtube-nocookie.com/embed/${video.id}?${params.toString()}`;
  }

  const params = new URLSearchParams();

  if (video.hash) {
    params.set('h', video.hash);
  }

  params.set('dnt', '1');

  if (sinAdelantar) {
    params.set('keyboard', '0');
  }

  return `https://player.vimeo.com/video/${video.id}?${params.toString()}${desde > 0 ? `#t=${desde}s` : ''}`;
}

/** Si dos videos son el mismo (servicio, id y hash). */
export function mismoVideo(a, b) {
  return Boolean(a && b) && a.proveedor === b.proveedor && String(a.id) === String(b.id) && (a.hash || null) === (b.hash || null);
}

const promesas = {};

function agregarScript(src) {
  return new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = src;
    script.async = true;
    script.onload = resolve;
    script.onerror = () => reject(new Error(`No se pudo cargar ${src}`));
    document.head.appendChild(script);
  });
}

/** La IFrame API de YouTube (sin npm: se carga su script una sola vez). */
export function cargarYouTube() {
  if (window.YT && window.YT.Player) {
    return Promise.resolve(window.YT);
  }

  if (!promesas.youtube) {
    promesas.youtube = new Promise((resolve, reject) => {
      const anterior = window.onYouTubeIframeAPIReady;
      window.onYouTubeIframeAPIReady = () => {
        if (typeof anterior === 'function') {
          anterior();
        }

        resolve(window.YT);
      };
      agregarScript(SCRIPT_YOUTUBE).catch((e) => {
        delete promesas.youtube;
        reject(e);
      });
    });
  }

  return promesas.youtube;
}

/** El Player SDK de Vimeo, cargado de su script oficial. */
export function cargarVimeo() {
  if (window.Vimeo && window.Vimeo.Player) {
    return Promise.resolve(window.Vimeo);
  }

  if (!promesas.vimeo) {
    promesas.vimeo = agregarScript(SCRIPT_VIMEO)
      .then(() => window.Vimeo)
      .catch((e) => {
        delete promesas.vimeo;
        throw e;
      });
  }

  return promesas.vimeo;
}

/** Códigos de onError de la IFrame API de YouTube. */
export function motivoDeYouTube(codigo) {
  if (codigo === 100 || codigo === 2) {
    return 'no_encontrado';
  }

  if (codigo === 101 || codigo === 150) {
    return 'embed_deshabilitado';
  }

  return 'reproductor';
}

/** Nombres de los errores del Player SDK de Vimeo. */
export function motivoDeVimeo(error) {
  const nombre = error && error.name;

  if (nombre === 'PrivacyError') {
    return 'dominio';
  }

  if (nombre === 'PasswordError') {
    return 'contrasena';
  }

  if (nombre === 'NotFoundError') {
    return 'no_encontrado';
  }

  return 'reproductor';
}

/**
 * Conecta un iframe ya armado con la API de su servicio y avisa una sola vez
 * qué pasó: { ok: true, duracion } cuando el video arranca, o
 * { ok: false, motivo } si el reproductor da error.
 *
 * @return {Promise<function>} cómo desconectarse
 */
export async function escuchar(video, iframe, alResultado) {
  let avisado = false;
  const avisar = (resultado) => {
    if (!avisado) {
      avisado = true;
      alResultado(resultado);
    }
  };

  if (video.proveedor === 'youtube') {
    const YT = await cargarYouTube();
    const reproductor = new YT.Player(iframe, {
      events: {
        onStateChange: (e) => {
          if (e.data === YT.PlayerState.PLAYING) {
            avisar({ ok: true, duracion: Math.round(reproductor.getDuration()) || null });
          }
        },
        onError: (e) => avisar({ ok: false, motivo: motivoDeYouTube(e.data) }),
      },
    });

    return () => { avisado = true; };
  }

  const Vimeo = await cargarVimeo();
  const reproductor = new Vimeo.Player(iframe);
  reproductor.on('play', () => {
    reproductor.getDuration()
      .then((duracion) => avisar({ ok: true, duracion: Math.round(duracion) || null }))
      .catch(() => avisar({ ok: true, duracion: null }));
  });
  reproductor.on('error', (e) => avisar({ ok: false, motivo: motivoDeVimeo(e) }));
  reproductor.ready().catch((e) => avisar({ ok: false, motivo: motivoDeVimeo(e) }));

  return () => { avisado = true; };
}

/** Sólo para los tests. */
export function olvidarScripts() {
  delete promesas.youtube;
  delete promesas.vimeo;
}
