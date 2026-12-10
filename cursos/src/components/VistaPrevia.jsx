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

/** La franja de arriba del curso y de la lección cuando el creador mira un curso sin publicar. */
export function FranjaDeVistaPrevia({ curso }) {
  const texto = curso.estado === 'archivado'
    ? 'Vista previa: este curso está archivado'
    : 'Vista previa: este curso todavía no está publicado';

  return (
    <div
      role="status"
      className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 sm:gap-4 rounded-2xl bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-tinta"
    >
      <p className="min-w-0">
        <span className="font-semibold">{texto}.</span>{' '}
        <span className="text-tinta-media">Lo que hagas acá no se guarda como progreso ni como respuestas de alumno.</span>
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
