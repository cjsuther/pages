import React, { useEffect, useRef, useState } from 'react';
import { CheckCircle2, AlertTriangle } from 'lucide-react';
import { escuchar, mensajeDe, urlDeEmbed } from '../video/videos';

/**
 * La prueba del video en el editor (docs/ANALISIS-CURSOS.md §6.4): el mismo
 * reproductor, en el mismo dominio, que va a ver el alumno. Si arranca, el
 * video anda; si da error, se dice por qué.
 *
 * `alResultado` recibe { ok, duracion } o { ok: false, motivo }, una vez.
 */
function PruebaDeVideo({ video, alResultado }) {
  const iframe = useRef(null);
  const [estado, setEstado] = useState({ tipo: 'esperando' });
  const src = urlDeEmbed(video);

  useEffect(() => {
    if (!src || !iframe.current) {
      return undefined;
    }

    let desconectar = null;
    let activo = true;
    setEstado({ tipo: 'esperando' });

    escuchar(video, iframe.current, (resultado) => {
      if (!activo) {
        return;
      }

      setEstado(resultado.ok ? { tipo: 'ok' } : { tipo: 'error', motivo: resultado.motivo });

      if (alResultado) {
        alResultado(resultado);
      }
    })
      .then((d) => { desconectar = d; })
      .catch(() => {
        if (activo) {
          setEstado({ tipo: 'sin_api' });
        }
      });

    return () => {
      activo = false;

      if (desconectar) {
        desconectar();
      }
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [src]);

  if (!src) {
    return null;
  }

  return (
    <div className="space-y-3">
      <div className="relative w-full aspect-video overflow-hidden rounded-xl bg-tinta">
        <iframe
          ref={iframe}
          src={src}
          title="Vista previa del video"
          className="absolute inset-0 w-full h-full"
          allow="autoplay; fullscreen; picture-in-picture; encrypted-media"
          allowFullScreen
        />
      </div>

      {estado.tipo === 'esperando' && (
        <p className="text-sm text-tinta-media">
          Dale play a la vista previa: si se reproduce, tus alumnos lo van a ver igual.
        </p>
      )}

      {estado.tipo === 'ok' && (
        <p role="status" className="flex items-center gap-2 text-sm font-semibold text-verde-oscuro">
          <CheckCircle2 className="w-4 h-4" aria-hidden="true" />
          El video se reproduce bien.
        </p>
      )}

      {estado.tipo === 'error' && (
        <p role="alert" className="flex items-start gap-2 text-sm font-semibold text-red-700">
          <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" aria-hidden="true" />
          {mensajeDe(estado.motivo)} Revisá la guía de abajo.
        </p>
      )}

      {estado.tipo === 'sin_api' && (
        <p role="alert" className="text-sm text-tinta-media">
          No pudimos cargar el reproductor para comprobarlo. Si la vista previa se ve, el video anda.
        </p>
      )}
    </div>
  );
}

export default PruebaDeVideo;
