import { API_URL, REZON_URL, CLIENT_ID, RECURSO, ALCANCE } from '../config';
import { aleatorio, desafioS256 } from './pkce';

// La sesión de cursos.rezon.ar (docs/ANALISIS-CURSOS.md §1.3 C).
//
// Se entra con el SSO de rezon.ar: código de autorización + PKCE, con el
// cliente de la casa "cursos" (sin pantalla de consentimiento). El token de
// acceso dura una hora y vive sólo en memoria; el de refresco, que rota en
// cada uso, en el localStorage de este subdominio. Nunca se guarda ni se pide
// el JWT de rezon.ar: lo que se lleve una XSS acá no administra páginas.

const CLAVE_REFRESCO = 'cursos.refresco';
const CLAVE_PEDIDO = 'cursos.pedido-de-entrada';

// Margen para no usar un token que vence en el camino.
const MARGEN_MS = 30 * 1000;

let acceso = null; // { token, venceEn }
let refrescando = null;
const oyentes = new Set();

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

/** Avisa cada vez que se entra o se sale. Devuelve cómo dejar de escuchar. */
export function suscribir(oyente) {
  oyentes.add(oyente);

  return () => oyentes.delete(oyente);
}

function avisar(conSesion) {
  oyentes.forEach((oyente) => oyente(conSesion));
}

function guardar(respuesta) {
  acceso = {
    token: respuesta.access_token,
    venceEn: Date.now() + (Number(respuesta.expires_in) || 3600) * 1000,
  };

  if (respuesta.refresh_token) {
    localStorage.setItem(CLAVE_REFRESCO, respuesta.refresh_token);
  }

  avisar(true);
}

function olvidar() {
  const habia = acceso !== null || localStorage.getItem(CLAVE_REFRESCO) !== null;
  acceso = null;
  localStorage.removeItem(CLAVE_REFRESCO);

  if (habia) {
    avisar(false);
  }
}

export function hayRefresco() {
  return localStorage.getItem(CLAVE_REFRESCO) !== null;
}

async function pedirToken(campos) {
  const r = await fetch(`${API_URL}/oauth/token.php`, {
    method: 'POST',
    body: new URLSearchParams({ client_id: CLIENT_ID, ...campos }),
  });

  return { ok: r.ok, cuerpo: await r.json().catch(() => ({})) };
}

/**
 * Manda a entrar con rezon.ar. Al volver (/auth/vuelta) se sigue en
 * `volverA`. Lo que hace falta para terminar queda en sessionStorage: sólo
 * esta pestaña puede canjear el código.
 */
export async function iniciarLogin(volverA = '/') {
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
}

/**
 * La vuelta de rezon.ar: comprueba el state, canjea el código y devuelve
 * adónde seguir. Lanza un Error con un mensaje para mostrar si algo no da.
 */
export async function completarLogin(params) {
  const guardado = JSON.parse(sessionStorage.getItem(CLAVE_PEDIDO) || 'null');
  sessionStorage.removeItem(CLAVE_PEDIDO);

  if (params.get('error')) {
    throw new Error('No pudimos entrar con tu cuenta de Rezon.ar. Probá de nuevo.');
  }

  const codigo = params.get('code');

  if (!guardado || !codigo || params.get('state') !== guardado.estado) {
    throw new Error('El pedido para entrar venció o no es de esta pestaña. Probá de nuevo.');
  }

  const { ok, cuerpo } = await pedirToken({
    grant_type: 'authorization_code',
    code: codigo,
    redirect_uri: urlDeVuelta(),
    code_verifier: guardado.verificador,
  });

  if (!ok || !cuerpo.access_token) {
    throw new Error('No pudimos terminar de entrar. Probá de nuevo.');
  }

  guardar(cuerpo);

  return rutaSegura(guardado.volverA);
}

async function refrescarAhora() {
  const refresco = localStorage.getItem(CLAVE_REFRESCO);

  if (!refresco) {
    olvidar();
    return null;
  }

  try {
    const { ok, cuerpo } = await pedirToken({ grant_type: 'refresh_token', refresh_token: refresco });

    if (!ok || !cuerpo.access_token) {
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
 * Un token de acceso nuevo con el de refresco. Uno a la vez, también entre
 * pestañas (Web Locks): el refresco rota, y si dos pestañas usaran el mismo
 * el servidor lo tomaría como robado y cerraría la sesión en todas.
 */
export function refrescar() {
  if (!refrescando) {
    const conCandado = typeof navigator !== 'undefined' && navigator.locks
      ? navigator.locks.request('cursos.refresco', refrescarAhora)
      : refrescarAhora();

    refrescando = conCandado.finally(() => { refrescando = null; });
  }

  return refrescando;
}

/** Un token de acceso vigente, o null si no hay sesión. */
export async function tokenDeAcceso() {
  if (acceso && acceso.venceEn - MARGEN_MS > Date.now()) {
    return acceso.token;
  }

  return refrescar();
}

/** Cierra la sesión: revoca el refresco (y con él su cadena) y olvida todo. */
export async function cerrarSesion() {
  const refresco = localStorage.getItem(CLAVE_REFRESCO);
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
}

/** Sólo para los tests: arranca sin sesión en memoria. */
export function reiniciarParaTests() {
  acceso = null;
  refrescando = null;
  oyentes.clear();
}
