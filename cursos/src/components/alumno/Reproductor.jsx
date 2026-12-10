import React, { useEffect, useRef, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { urlDeEmbed } from '../../video/videos';
import { crearReproductor } from '../../video/reproductor';
import { crearVigilante, resuelta } from '../../video/placas';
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
 * video se pausa y la pregunta aparece encima. No se puede adelantar más
 * allá de una placa sin resolver: el vigilante vuelve el video a ella, y esa
 * posición no llega a `alProgreso`. `alResolver(respuesta, cuestionario)`
 * avisa cada vez que el alumno contesta.
 */
function Reproductor({
  video, titulo, inicio = 0, cuestionarios = [], alListo, alProgreso, alPausa, alFin, alError, alResolver,
}) {
  const iframe = useRef(null);
  const [estado, setEstado] = useState('cargando');
  const [placa, setPlaca] = useState(null);
  const vigilante = useRef(null);
  const llamadas = useRef({});
  llamadas.current = { alListo, alProgreso, alPausa, alFin, alError, alResolver };
  const iniciales = useRef(cuestionarios);
  const pendientesIniciales = (iniciales.current || []).filter((c) => !resuelta(c));
  // El inicio vale para el primer src: cambiarlo después recargaría el video.
  const [desde] = useState(inicio);
  const src = urlDeEmbed(video, window.location.origin, desde);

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
    setEstado('cargando');
    setPlaca(null);

    const enElReproductor = (accion, ...args) => {
      if (reproductor && reproductor[accion]) {
        Promise.resolve(reproductor[accion](...args)).catch(() => {});
      }
    };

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
        if (activo) {
          setEstado('listo');
        }
        llamar('alListo', datos);
      },
      alProgreso: (segundos, duracion) => {
        if (activo && vigilante.current.posicion(segundos)) {
          return;
        }

        llamar('alProgreso', segundos, duracion);
      },
      alPausa: (segundos) => llamar('alPausa', segundos),
      alFin: () => {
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

  return (
    <div className="space-y-2">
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
        {placa && (
          <div
            role="dialog"
            aria-modal="true"
            aria-label={placa.tipo === 'evaluacion' ? 'Evaluación sobre el video' : 'Pregunta sobre el video'}
            className="absolute inset-0 overflow-y-auto bg-white/95 p-4 sm:p-8"
          >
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
          </div>
        )}
      </div>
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
