import { API_URL, REZON_URL, CLIENT_ID, RECURSO, ALCANCE } from '../config';
import { aleatorio, desafioS256 } from './pkce';

// La sesión de cursos.rezon.ar (docs/ANALISIS-CURSOS.md §1.3 C).
//
// Se entra con el SSO de rezon.ar: código de autorización + PKCE, con el
// cliente de la casa "cursos" (sin pantalla de consentimiento). El token de
// acceso dura una hora y vive sólo en memoria; el de refresco, que rota en
// cada uso, en el localStorage de este subdominio. Nunca se guarda ni se pide
// el JWT de rezon.ar: lo que se lleve una XSS acá no administra páginas.
//
// Varias pestañas abiertas comparten el refresco, y el servidor toma un
// refresco usado dos veces como robado: revoca la cadena entera y la persona
// queda afuera en todas (OAuth::refrescar). Además, al rotar el refresco se
// revoca el token de acceso de esa misma vuelta. Por eso las pestañas se
// coordinan:
//   - Un candado: refresca una sola a la vez (Web Locks; si el navegador no
//     lo tiene, un candado en localStorage).
//   - Quien refresca les pasa el acceso nuevo a las demás (BroadcastChannel),
//     y la que esperaba el candado lo usa en vez de volver a refrescar.
//   - Salir en una pestaña saca a todas.

const CLAVE_REFRESCO = 'cursos.refresco';
const CLAVE_PEDIDO = 'cursos.pedido-de-entrada';
const CLAVE_CANDADO = 'cursos.refresco.candado';
const NOMBRE_CANDADO = 'cursos.refresco';
const NOMBRE_CANAL = 'cursos.sesion';

// Margen para no usar un token que vence en el camino.
const MARGEN_MS = 30 * 1000;

// Candado en localStorage: cuánto vale (si la pestaña que lo tiene se cierra,
// se libera solo), cada cuánto se mira y cuánto se espera como mucho.
const CANDADO_VALE_MS = 10 * 1000;
const CANDADO_PASO_MS = 50;
const CANDADO_ESPERA_MS = 15 * 1000;

// Cuánto se espera el acceso que manda la pestaña que acaba de refrescar
// (el mensaje del canal puede llegar después de que se libera el candado).
const ESPERA_DEL_CANAL_MS = 500;

// Salir de la app hacia rezon.ar. Aparte para que los tests lo puedan
// reemplazar (jsdom no navega).
export const navegador = {
  ir: (url) => window.location.assign(url),
};

export function urlDeVuelta() {
  return `${window.location.origin}/auth/vuelta`;
}

/** Sólo caminos de este sitio: "//otro.sitio" o "https://…" vuelven al inicio. */
export function rutaSegura(ruta) {
  return typeof ruta === 'string' && ruta.startsWith('/') && !ruta.startsWith('//') && !ruta.startsWith('/\\')
    ? ruta
    : '/';
}

const dormir = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

/**
 * Un candado entre pestañas hecho con localStorage, para navegadores sin
 * Web Locks. Se escribe, se espera un momento y se relee: si dos pestañas
 * escriben a la vez, gana la última y la otra sigue esperando.
 */
export async function conCandadoLocal(almacen, fn, { vale = CANDADO_VALE_MS, paso = CANDADO_PASO_MS, espera = CANDADO_ESPERA_MS } = {}) {
  const yo = aleatorio(9);
  const limite = Date.now() + espera;
  const leer = () => {
    try {
      return JSON.parse(almacen.getItem(CLAVE_CANDADO) || 'null');
    } catch (e) {
      return null;
    }
  };

  for (;;) {
    const actual = leer();

    if (!actual || !(actual.hasta > Date.now())) {
      almacen.setItem(CLAVE_CANDADO, JSON.stringify({ id: yo, hasta: Date.now() + vale }));
      // eslint-disable-next-line no-await-in-loop
      await dormir(paso);

      if ((leer() || {}).id === yo) {
        break;
      }
    } else if (Date.now() > limite) {
      // Algo quedó trabado: mejor seguir que dejar la pestaña colgada.
      break;
    } else {
      // eslint-disable-next-line no-await-in-loop
      await dormir(paso);
    }
  }

  try {
    return await fn();
  } finally {
    if ((leer() || {}).id === yo) {
      almacen.removeItem(CLAVE_CANDADO);
    }
  }
}

/**
 * Una sesión. La app usa una sola (la de abajo); los tests arman varias con
 * el mismo almacén para simular pestañas.
 *
 * @param {object} entorno
 *   almacen  () => Storage compartido entre pestañas (localStorage)
 *   candados () => LockManager o null (navigator.locks)
 *   canal    () => BroadcastChannel o null
 *   ventana  () => window o null (para el evento storage)
 */
export function crearSesion(entorno = {}) {
  const almacen = entorno.almacen || (() => window.localStorage);
  const candados = entorno.candados || (() => (typeof navigator !== 'undefined' && navigator.locks ? navigator.locks : null));
  const abrirCanal = entorno.canal || (() => (typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel(NOMBRE_CANAL) : null));
  const ventana = entorno.ventana || (() => (typeof window !== 'undefined' ? window : null));

  let acceso = null; // { token, venceEn }
  let refrescando = null;
  let canal = null;
  const oyentes = new Set();
  const esperandoAcceso = new Set();

  function avisar(conSesion) {
    oyentes.forEach((oyente) => oyente(conSesion));
  }

  function vigente() {
    return acceso && acceso.venceEn - MARGEN_MS > Date.now() ? acceso.token : null;
  }

  function vigenteDistinto(rechazado) {
    const token = vigente();

    return token && token !== rechazado ? token : null;
  }

  function contarles(mensaje) {
    if (canal) {
      try {
        canal.postMessage(mensaje);
      } catch (e) {
        // Una pestaña que no se entera refresca por su cuenta, con el candado.
      }
    }
  }

  function guardar(respuesta) {
    acceso = {
      token: respuesta.access_token,
      venceEn: Date.now() + (Number(respuesta.expires_in) || 3600) * 1000,
    };

    if (respuesta.refresh_token) {
      almacen().setItem(CLAVE_REFRESCO, respuesta.refresh_token);
    }

    contarles({ tipo: 'acceso', token: acceso.token, venceEn: acceso.venceEn });
    avisar(true);
  }

  /** Se va la sesión de esta pestaña (en memoria). */
  function soltar() {
    const habia = acceso !== null;
    acceso = null;

    if (habia) {
      avisar(false);
    }
  }

  /** Se va la sesión de todas: el refresco guardado también. */
  function olvidar() {
    const habia = acceso !== null || almacen().getItem(CLAVE_REFRESCO) !== null;
    acceso = null;
    almacen().removeItem(CLAVE_REFRESCO);
    contarles({ tipo: 'salida' });

    if (habia) {
      avisar(false);
    }
  }

  function recibir(mensaje) {
    if (!mensaje || typeof mensaje !== 'object') {
      return;
    }

    if (mensaje.tipo === 'acceso' && typeof mensaje.token === 'string' && Number(mensaje.venceEn) > Date.now()) {
      acceso = { token: mensaje.token, venceEn: Number(mensaje.venceEn) };
      esperandoAcceso.forEach((listo) => listo());
      avisar(true);
    } else if (mensaje.tipo === 'salida') {
      soltar();
    }
  }

  async function pedirToken(campos) {
    const r = await fetch(`${API_URL}/oauth/token.php`, {
      method: 'POST',
      body: new URLSearchParams({ client_id: CLIENT_ID, ...campos }),
    });

    return { ok: r.ok, status: r.status, cuerpo: await r.json().catch(() => ({})) };
  }

  /** Espera (un rato) a que otra pestaña mande su acceso nuevo. */
  function esperarAcceso(ms) {
    return new Promise((resolve) => {
      const listo = () => {
        clearTimeout(reloj);
        esperandoAcceso.delete(listo);
        resolve();
      };
      const reloj = setTimeout(listo, ms);
      esperandoAcceso.add(listo);
    });
  }

  async function refrescarAhora(rechazado, visto, otraVez = true) {
    // Mientras esta pestaña esperaba el candado, otra pudo haber refrescado:
    // se nota porque el refresco guardado ya no es el que se vio al pedir el
    // candado. Su acceso nuevo llega por el canal; con ese no hace falta
    // gastar otro refresco.
    if (canal && !vigenteDistinto(rechazado) && almacen().getItem(CLAVE_REFRESCO) !== visto) {
      await esperarAcceso(ESPERA_DEL_CANAL_MS);
    }

    const yaHay = vigenteDistinto(rechazado);

    if (yaHay) {
      return yaHay;
    }

    const refresco = almacen().getItem(CLAVE_REFRESCO);

    if (!refresco) {
      soltar();
      return null;
    }

    try {
      const { ok, status, cuerpo } = await pedirToken({ grant_type: 'refresh_token', refresh_token: refresco });

      // El servidor caído o saturado no dice nada del refresco: la sesión
      // sigue, como sin red. Sólo un rechazo (4xx) la termina.
      if (!ok && (status >= 500 || status === 429)) {
        return null;
      }

      if (!ok || !cuerpo.access_token) {
        // Si en el camino otra pestaña (sin candado) dejó otro refresco, se
        // prueba con ese antes de dar la sesión por terminada.
        const ahora = almacen().getItem(CLAVE_REFRESCO);

        if (otraVez && ahora && ahora !== refresco) {
          return refrescarAhora(rechazado, ahora, false);
        }

        olvidar();
        return null;
      }

      guardar(cuerpo);

      return acceso.token;
    } catch (e) {
      // Sin red no se pierde la sesión: el refresco sigue guardado.
      return null;
    }
  }

  /**
   * Un token de acceso nuevo con el de refresco. Uno a la vez en esta
   * pestaña y entre pestañas.
   *
   * @param {string|null} rechazado el token que la API acaba de rechazar: si
   *   otra pestaña ya trajo uno distinto, se usa ese.
   */
  function refrescar(rechazado = null) {
    if (!refrescando) {
      const locks = candados();
      const visto = almacen().getItem(CLAVE_REFRESCO);
      const tarea = () => refrescarAhora(rechazado, visto);
      let conCandado;

      if (locks) {
        conCandado = locks.request(NOMBRE_CANDADO, tarea);
      } else {
        conCandado = conCandadoLocal(almacen(), tarea);
      }

      refrescando = conCandado.finally(() => { refrescando = null; });
    }

    return refrescando;
  }

  const sesion = {
    suscribir(oyente) {
      oyentes.add(oyente);

      return () => oyentes.delete(oyente);
    },

    hayRefresco() {
      return almacen().getItem(CLAVE_REFRESCO) !== null;
    },

    /**
     * Escucha a las otras pestañas (el acceso nuevo, la salida). Devuelve
     * cómo dejar de escuchar.
     */
    conectar() {
      const dejar = [];

      if (!canal) {
        canal = abrirCanal();

        if (canal) {
          const alMensaje = (e) => recibir(e.data);
          canal.addEventListener('message', alMensaje);
          const abierto = canal;
          dejar.push(() => {
            abierto.removeEventListener('message', alMensaje);
            abierto.close();

            if (canal === abierto) {
              canal = null;
            }
          });
        }
      }

      // Sin BroadcastChannel, al menos la salida se nota por el almacén.
      const w = ventana();

      if (w) {
        const alCambiar = (e) => {
          if (e.key === CLAVE_REFRESCO && e.newValue === null) {
            soltar();
          }
        };
        w.addEventListener('storage', alCambiar);
        dejar.push(() => w.removeEventListener('storage', alCambiar));
      }

      return () => dejar.forEach((d) => d());
    },

    /**
     * Manda a entrar con rezon.ar. Al volver (/auth/vuelta) se sigue en
     * `volverA`. Lo que hace falta para terminar queda en sessionStorage: sólo
     * esta pestaña puede canjear el código.
     */
    async iniciarLogin(volverA = '/') {
      const verificador = aleatorio(48);
      const estado = aleatorio(24);
      const desafio = await desafioS256(verificador);

      sessionStorage.setItem(CLAVE_PEDIDO, JSON.stringify({ verificador, estado, volverA: rutaSegura(volverA) }));

      const params = new URLSearchParams({
        response_type: 'code',
        client_id: CLIENT_ID,
        redirect_uri: urlDeVuelta(),
        code_challenge: desafio,
        code_challenge_method: 'S256',
        scope: ALCANCE,
        resource: RECURSO,
        state: estado,
      });

      navegador.ir(`${REZON_URL}/oauth/authorize?${params.toString()}`);
    },

    /**
     * La vuelta de rezon.ar: comprueba el state, canjea el código y devuelve
     * adónde seguir. Lanza un Error con un mensaje para mostrar si algo no da.
     */
    async completarLogin(params) {
      let guardado = null;

      try {
        guardado = JSON.parse(sessionStorage.getItem(CLAVE_PEDIDO) || 'null');
      } catch (e) {
        guardado = null;
      }

      sessionStorage.removeItem(CLAVE_PEDIDO);

      // Si algo no da, el error lleva adónde se iba: "Probar de nuevo" vuelve
      // a pedir entrar hacia ahí (el curso que se estaba por comprar), no a
      // otro lado.
      const fallo = (mensaje) => Object.assign(new Error(mensaje), {
        volverA: rutaSegura(guardado && guardado.volverA),
      });

      if (params.get('error')) {
        throw fallo('No pudimos entrar con tu cuenta de Rezon.ar. Probá de nuevo.');
      }

      const codigo = params.get('code');

      if (!guardado || !codigo || params.get('state') !== guardado.estado) {
        throw fallo('El pedido para entrar venció o no es de esta pestaña. Probá de nuevo.');
      }

      const { ok, cuerpo } = await pedirToken({
        grant_type: 'authorization_code',
        code: codigo,
        redirect_uri: urlDeVuelta(),
        code_verifier: guardado.verificador,
      });

      if (!ok || !cuerpo.access_token) {
        throw fallo('No pudimos terminar de entrar. Probá de nuevo.');
      }

      guardar(cuerpo);

      return rutaSegura(guardado.volverA);
    },

    refrescar,

    /** Un token de acceso vigente, o null si no hay sesión. */
    async tokenDeAcceso() {
      return vigente() || refrescar();
    },

    /** Cierra la sesión en todas las pestañas: revoca el refresco (y con él su cadena) y olvida todo. */
    async cerrarSesion() {
      const refresco = almacen().getItem(CLAVE_REFRESCO);
      olvidar();

      if (refresco) {
        try {
          await fetch(`${API_URL}/oauth/revocar.php`, {
            method: 'POST',
            body: new URLSearchParams({ token: refresco, token_type_hint: 'refresh_token', client_id: CLIENT_ID }),
          });
        } catch (e) {
          // Ya no está en el navegador; el servidor lo vence solo.
        }
      }
    },

    /** Sólo para los tests: arranca sin sesión en memoria. */
    reiniciar() {
      acceso = null;
      refrescando = null;
      oyentes.clear();
    },
  };

  return sesion;
}

// La sesión de la app.
const sesion = crearSesion();

export const suscribir = (oyente) => sesion.suscribir(oyente);
export const hayRefresco = () => sesion.hayRefresco();
export const conectarPestanas = () => sesion.conectar();
export const iniciarLogin = (volverA) => sesion.iniciarLogin(volverA);
export const completarLogin = (params) => sesion.completarLogin(params);
export const refrescar = (rechazado) => sesion.refrescar(rechazado);
export const tokenDeAcceso = () => sesion.tokenDeAcceso();
export const cerrarSesion = () => sesion.cerrarSesion();
export const reiniciarParaTests = () => sesion.reiniciar();
