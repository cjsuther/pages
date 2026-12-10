import React from 'react';
import { Link } from 'react-router';
import { Eye, Pencil } from 'lucide-react';
import { BOTON_SECUNDARIO } from '../pages/admin/estilos';

/**
 * Si quien mira el curso lo administra y el curso no está publicado: lo ve
 * en vista previa. Así no deja progreso ni intentos como alumno, aunque
 * también tenga acceso (la API tampoco los guarda).
 */
export function esVistaPreviaDelCreador(datos) {
  return Boolean(datos && datos.creador && datos.curso && datos.curso.estado !== 'publicado');
}

/** Abre el curso como lo ve el alumno, en otra pestaña (el editor queda abierto). */
export function BotonDeVistaPrevia({ slug, titulo = null, className = '' }) {
  return (
    <a
      href={`/c/${slug}`}
      target="_blank"
      rel="noopener noreferrer"
      className={`${BOTON_SECUNDARIO} ${className}`}
    >
      <Eye className="w-4 h-4" aria-hidden="true" />
      Vista previa
      <span className="sr-only">{titulo ? ` de ${titulo}` : ''} (se abre en otra pestaña)</span>
    </a>
  );
}

/**
 * Por qué lo que hace quien mira no queda como progreso, o null si queda:
 *   'vista_previa'  el creador mira su curso sin publicar
 *   'creador'       el creador mira su curso publicado sin tenerlo como alumno
 * (la API sólo guarda avance con acceso; sin esto, el creador probaba el
 * curso publicado y no veía por qué no se le registraba nada).
 */
export function motivoSinProgreso(datos) {
  if (esVistaPreviaDelCreador(datos)) {
    return 'vista_previa';
  }

  return datos && datos.creador && !datos.acceso ? 'creador' : null;
}

const TEXTOS = {
  borrador: ['Vista previa: este curso todavía no está publicado.', 'En vista previa tu avance no se guarda, ni tus respuestas: así no se mezclan con las de los alumnos.'],
  archivado: ['Vista previa: este curso está archivado.', 'En vista previa tu avance no se guarda, ni tus respuestas: así no se mezclan con las de los alumnos.'],
  creador: ['Lo ves como creador:', 'tu avance no se guarda porque no tenés el curso como alumno. Tus respuestas se corrigen, pero tampoco quedan.'],
};

/**
 * La franja de arriba del curso y de la lección cuando el creador mira su
 * curso y lo que hace no queda (motivoSinProgreso).
 */
export function FranjaDeVistaPrevia({ curso, motivo = 'vista_previa' }) {
  let clave = 'creador';

  if (motivo === 'vista_previa') {
    clave = curso.estado === 'archivado' ? 'archivado' : 'borrador';
  }

  const [titulo, detalle] = TEXTOS[clave];

  return (
    <div
      role="status"
      className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 sm:gap-4 rounded-2xl bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-tinta"
    >
      <p className="min-w-0">
        <span className="font-semibold">{titulo}</span>{' '}
        <span>{detalle}</span>
      </p>
      <Link
        to={`/admin/cursos/${curso.id}`}
        className="inline-flex shrink-0 items-center gap-1.5 min-h-[44px] font-semibold text-verde-oscuro hover:underline"
      >
        <Pencil className="w-4 h-4" aria-hidden="true" />
        Volver a editar
      </Link>
    </div>
  );
}
