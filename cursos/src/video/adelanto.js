// No dejar adelantar el video (pedido de Cristian, 10/12/2026): el alumno
// puede volver atrás, pero no saltar más allá de lo que ya vio.
//
// Ni YouTube ni Vimeo dejan sacar sólo la barra de avance del reproductor,
// así que se hace con su API: se lleva el segundo máximo visto y, si el
// reproductor aparece más adelante de lo que pudo avanzar reproduciendo, se
// lo vuelve a ese punto. Funciona igual en el celular (también el doble
// toque para adelantar 10 s de YouTube), porque mira la posición, no los
// controles.
//
// Cuánto pudo avanzar reproduciendo: lo que pasó en el reloj desde la última
// vez que se lo miró, por la velocidad más alta que ofrecen (2x), más un
// margen. Con la pestaña en segundo plano el navegador espacia los avisos
// del reproductor (hasta uno por minuto): por eso cuenta el reloj y no la
// cantidad de avisos. Al pausar, cargar o saltar, el reloj vuelve a cero:
// pausar diez minutos no habilita a adelantar diez minutos.
//
// Es la experiencia, no una prueba: el navegador es del alumno. La API
// completa la lección por lo que le informa el reproductor (seguimiento.js).

/** Segundos de margen: menos que esto no se considera un salto. */
export const TOLERANCIA = 2;

/** La velocidad más alta de los reproductores (YouTube y Vimeo llegan a 2x), con algo de aire. */
export const VELOCIDAD_MAXIMA = 2.5;

/** Parte del video que hay que haber visto para que el fin cuente (como seguimiento.js). */
export const PARTE_PARA_TERMINAR = 0.95;

/**
 * @param {object} opciones
 *   inicial    segundos ya vistos (lo que dijo la API, o desde dónde arranca)
 *   volver     (segundos) => void: lleva el reproductor a ese punto
 *   avisar     () => void: se lo frenó (para mostrar por qué)
 *   tolerancia, velocidad, ahora   para los tests
 */
export function crearGuardian({
  inicial = 0, volver, avisar = () => {}, tolerancia = TOLERANCIA, velocidad = VELOCIDAD_MAXIMA, ahora = () => Date.now(),
}) {
  let maximo = Math.max(0, Number(inicial) || 0);
  // Cuándo se lo miró reproduciendo por última vez (null: quieto).
  let desde = null;

  function frenar() {
    desde = null;
    volver(maximo);
    avisar();

    return null;
  }

  function aceptar(t) {
    if (t > maximo) {
      maximo = t;
    }

    return t;
  }

  return {
    /**
     * Reproduciendo, el reproductor va por `segundos`. Devuelve la posición
     * si vale, o null si era un salto (y ya lo volvió atrás).
     */
    avance(segundos) {
      const t = Math.max(0, Number(segundos) || 0);
      const ya = ahora();
      const transcurrido = desde === null ? 0 : Math.max(0, (ya - desde) / 1000);

      if (t > maximo + tolerancia + transcurrido * velocidad) {
        return frenar();
      }

      desde = ya;

      return aceptar(t);
    },

    /** El reproductor saltó o se detuvo en `segundos` (pausa, carga, salto). */
    salto(segundos) {
      const t = Math.max(0, Number(segundos) || 0);
      desde = null;

      if (t > maximo + tolerancia) {
        return frenar();
      }

      return aceptar(t);
    },

    /** Sin bloqueo: anota lo visto sin frenar nada (por si el bloqueo se vuelve a prender). */
    visto(segundos) {
      desde = null;

      return aceptar(Math.max(0, Number(segundos) || 0));
    },

    /** Se detuvo (sin saber dónde): lo próximo no puede venir con reloj a favor. */
    quieto() {
      desde = null;
    },

    /** Si el fin del video vale: sólo si lo vio casi entero. Sin duración, sí. */
    puedeTerminar(duracion) {
      const d = Number(duracion);

      if (!(d > 0)) {
        return true;
      }

      return maximo + tolerancia >= d * PARTE_PARA_TERMINAR;
    },

    /** Lleva al alumno al último punto que vio (cuando el fin no vale). */
    volverAlMaximo() {
      return frenar();
    },

    get maximo() { return maximo; },
  };
}
