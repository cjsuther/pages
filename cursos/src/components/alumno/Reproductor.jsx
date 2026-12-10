import React, { useEffect, useRef, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { urlDeEmbed } from '../../video/videos';
import { crearReproductor } from '../../video/reproductor';
import { crearVigilante, resuelta } from '../../video/placas';
import { crearGuardian } from '../../video/adelanto';
import Cuestionario from './Cuestionario';

export const VIDEO_NO_DISPONIBLE = 'Este video no está disponible por ahora; ya le avisamos al creador.';

/**
 * El video de una lección, con la API de su servicio conectada para medir el
 * avance (docs/ANALISIS-CURSOS.md §6.3). Arranca en `inicio` (reanudar).
 *
 * Si el reproductor da error, se muestra el aviso y se llama a `alError`
 * (la lección avisa a video-roto.php). Si la API del servicio no carga (por
 * ejemplo, la bloquea una extensión), el video se ve igual pero no se mide.
 *
 * Las placas (`cuestionarios`, §6.9): al llegar a su segundo (o al final) el
 * video se pausa y la pregunta aparece en un panel al lado o debajo del
 * video (nunca encima). No se puede adelantar más
 * allá de una placa sin resolver: el vigilante vuelve el video a ella, y esa
 * posición no llega a `alProgreso`. `alResolver(respuesta, cuestionario)`
 * avisa cada vez que el alumno contesta.
 *
 * `sinAdelantar` (adelanto.js): no deja saltar más allá de lo ya visto
 * (`vistoHasta`, lo que dijo la API); volver atrás, sí. El fin del video sólo
 * cuenta si lo vio casi entero. Se puede apagar en medio (la lección se
 * completó): desde ahí, libre.
 */
function Reproductor({
  video, titulo, inicio = 0, cuestionarios = [], sinAdelantar = false, vistoHasta = 0,
  alListo, alProgreso, alPausa, alFin, alError, alResolver,
}) {
  const iframe = useRef(null);
  const [estado, setEstado] = useState('cargando');
  const [placa, setPlaca] = useState(null);
  const [frenado, setFrenado] = useState(0);
  const vigilante = useRef(null);
  const bloqueo = useRef(sinAdelantar);
  bloqueo.current = sinAdelantar;
  // Lo visto al abrir la lección: después lo lleva el guardián.
  const [vistoAlAbrir] = useState(() => Math.max(Number(vistoHasta) || 0, Number(inicio) || 0));
  const llamadas = useRef({});
  llamadas.current = { alListo, alProgreso, alPausa, alFin, alError, alResolver };
  const iniciales = useRef(cuestionarios);
  const panel = useRef(null);
  const placaId = placa ? placa.id : null;

  // Al abrir una placa, el panel queda a la vista (en el celular está debajo
  // del video) y recibe el foco, para teclado y lectores de pantalla.
  useEffect(() => {
    const el = panel.current;

    if (!placaId || !el) {
      return;
    }

    const quieto = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ behavior: quieto ? 'auto' : 'smooth', block: 'nearest' });
    }

    el.focus({ preventScroll: true });
  }, [placaId]);
  const pendientesIniciales = (iniciales.current || []).filter((c) => !resuelta(c));
  // El inicio vale para el primer src: cambiarlo después recargaría el video.
  const [desde] = useState(inicio);
  // Con el bloqueo al abrir se apagan los atajos de teclado del reproductor.
  const [sinAtajos] = useState(sinAdelantar);
  const src = urlDeEmbed(video, window.location.origin, desde, { sinAdelantar: sinAtajos });

  // El aviso de "no se puede adelantar" se va solo a los pocos segundos.
  useEffect(() => {
    if (!frenado) {
      return undefined;
    }

    const reloj = setTimeout(() => setFrenado(0), 4000);

    return () => clearTimeout(reloj);
  }, [frenado]);

  useEffect(() => {
    let activo = true;
    const llamar = (nombre, ...args) => {
      const fn = llamadas.current[nombre];

      if (activo && fn) {
        fn(...args);
      }
    };

    if (!src) {
      setEstado('error');
      llamar('alError', 'reproductor');

      return () => { activo = false; };
    }

    let reproductor = null;
    let duracionActual = null;
    setEstado('cargando');
    setPlaca(null);

    const enElReproductor = (accion, ...args) => {
      if (reproductor && reproductor[accion]) {
        Promise.resolve(reproductor[accion](...args)).catch(() => {});
      }
    };

    const guardian = crearGuardian({
      inicial: vistoAlAbrir,
      volver: (segundos) => enElReproductor('irA', segundos),
      avisar: () => {
        if (activo) {
          setFrenado((n) => n + 1);
        }
      },
    });
    // Con el bloqueo apagado igual se lleva la cuenta de lo visto (por si se
    // vuelve a prender), pero no se frena nada.
    const vigila = () => bloqueo.current;

    vigilante.current = crearVigilante({
      placas: iniciales.current || [],
      pausar: () => enElReproductor('pausar'),
      reanudar: () => enElReproductor('reanudar'),
      irA: (segundos) => enElReproductor('irA', segundos),
      mostrar: (p) => {
        if (!activo) {
          return;
        }

        // En pantalla completa la placa no se vería: se sale.
        if (p && document.fullscreenElement && document.exitFullscreen) {
          document.exitFullscreen().catch(() => {});
        }

        setPlaca(p);
      },
    });

    crearReproductor(video, iframe.current, {
      alListo: (datos) => {
        if (datos && Number(datos.duracion) > 0) {
          duracionActual = Number(datos.duracion);
        }

        if (activo) {
          setEstado('listo');
        }
        llamar('alListo', datos);
      },
      alProgreso: (segundos, duracion) => {
        if (Number(duracion) > 0) {
          duracionActual = Number(duracion);
        }

        if (vigila() && guardian.avance(segundos) === null) {
          return;
        }

        if (!vigila()) {
          guardian.visto(segundos);
        }

        if (activo && vigilante.current.posicion(segundos)) {
          return;
        }

        llamar('alProgreso', segundos, duracion);
      },
      alPausa: (segundos) => {
        // Pausado después de un salto: cuenta lo último que vio de verdad.
        const valido = vigila() ? guardian.salto(segundos) : segundos;
        llamar('alPausa', valido === null ? guardian.maximo : valido);
      },
      alSalto: (segundos) => {
        if (vigila()) {
          guardian.salto(segundos);
        } else {
          guardian.quieto();
        }
      },
      alFin: () => {
        // Llegó al final saltando: vuelve a lo último que vio y sigue de ahí.
        if (vigila() && !guardian.puedeTerminar(duracionActual)) {
          guardian.volverAlMaximo();
          enElReproductor('reanudar');

          return;
        }

        if (activo) {
          vigilante.current.fin();
        }

        llamar('alFin');
      },
      alError: (motivo) => {
        if (activo) {
          setEstado('error');
        }
        llamar('alError', motivo);
      },
    })
      .then((r) => {
        reproductor = r;

        if (!activo) {
          r.destruir();
        }
      })
      .catch(() => {
        if (activo) {
          setEstado('sin_api');
        }
      });

    return () => {
      activo = false;

      if (reproductor) {
        reproductor.destruir();
      }
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [src]);

  // Si el video no carga, o no se puede seguir por dónde va, las placas no
  // aparecerían nunca: las pendientes se muestran debajo, para que una
  // evaluación no deje al alumno trabado por un video roto.
  const respaldo = (!src || estado === 'error' || estado === 'sin_api') && pendientesIniciales.length > 0 && (
    <div className="space-y-6 rounded-2xl border border-borde bg-white p-5 sm:p-8">
      {pendientesIniciales.map((c) => (
        <Cuestionario
          key={c.id}
          cuestionario={c}
          alResultado={(r) => {
            const fn = llamadas.current.alResolver;

            if (fn) {
              fn(r, c);
            }
          }}
        />
      ))}
    </div>
  );

  if (!src || estado === 'error') {
    return (
      <div className="space-y-4">
        <div role="alert" className="flex flex-col items-center justify-center gap-3 w-full aspect-video rounded-2xl bg-papel-hueso text-center px-6">
          <AlertTriangle className="w-8 h-8 text-tinta-media" aria-hidden="true" />
          <p className="font-semibold text-tinta">{VIDEO_NO_DISPONIBLE}</p>
          <p className="text-sm text-tinta-media">Podés seguir con las otras lecciones del curso.</p>
        </div>
        {respaldo}
      </div>
    );
  }

  const etiquetaDelPanel = placa && placa.tipo === 'evaluacion' ? 'Evaluación sobre el video' : 'Pregunta sobre el video';

  return (
    <div className="space-y-2">
      {/*
        La placa va en un panel debajo del video, nunca encima: los términos de
        YouTube no dejan tapar su reproductor (decisión de Cristian, 10/12/2026).
        Tampoco al lado: en escritorio la columna de la lección mide ~615 px
        (el temario va a la derecha) y con el panel al costado el video quedaba
        de 250 px. Vimeo usa el mismo panel, para que se vea igual con los dos.
        grid-cols-1 (minmax(0,1fr)) para que un enunciado largo no estire la
        columna más allá de la pantalla.
      */}
      <div className={placa ? 'grid grid-cols-1 gap-4' : ''}>
        {/* YouTube pide un reproductor de al menos 200 × 200 px: a lo ancho, 16:9. */}
        <div className="relative w-full aspect-video min-h-[200px] overflow-hidden rounded-2xl bg-tinta">
          <iframe
            ref={iframe}
            src={src}
            title={titulo ? `Video: ${titulo}` : 'Video de la lección'}
            className="absolute inset-0 w-full h-full"
            allow="autoplay; fullscreen; picture-in-picture; encrypted-media"
            allowFullScreen
          />
        </div>
        {placa && (
          <aside
            ref={panel}
            tabIndex={-1}
            aria-label={etiquetaDelPanel}
            className="min-w-0 rounded-2xl border-2 border-tinta bg-white p-4 sm:p-6 break-words focus:outline-none"
          >
            <p className="mb-3 text-xs font-semibold uppercase tracking-wide text-tinta-media">
              El video está en pausa: contestá para seguir
            </p>
            <Cuestionario
              key={placa.id}
              cuestionario={placa}
              alResultado={(r) => {
                const fn = llamadas.current.alResolver;

                if (fn) {
                  fn(r, placa);
                }
              }}
              alSeguir={(id) => vigilante.current.resolver(id)}
              alRepasar={() => vigilante.current.repasar()}
            />
          </aside>
        )}
      </div>
      {/* Fuera del iframe y siempre en la página: lo leen también los lectores de pantalla. */}
      <p aria-live="polite" className={frenado ? 'text-sm font-semibold text-tinta' : 'sr-only'}>
        {frenado ? 'En este curso no se puede adelantar el video: podés volver atrás, pero no saltar lo que todavía no viste.' : ''}
      </p>
      {estado === 'sin_api' && (
        <p className="text-xs text-tinta-media">
          No pudimos conectar con el reproductor: el video se ve, pero esta vez no vamos a guardar por dónde vas.
        </p>
      )}
      {respaldo}
    </div>
  );
}

export default Reproductor;
