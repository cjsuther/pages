import React from 'react';
import { Link } from 'react-router';
import { CheckCircle2, Circle, ClipboardCheck, FileText, Lock, PlayCircle } from 'lucide-react';
import { duracion } from '../../pages/admin/estilos';

/**
 * Si la persona puede abrir la lección: con el curso (o siendo el creador),
 * o si es de vista previa. Las que vienen después de una evaluación sin
 * aprobar están bloqueadas (lo dice la API).
 */
export function puedeAbrir(leccion, conAcceso) {
  return Boolean((conAcceso && !leccion.bloqueada) || leccion.vista_previa);
}

/** Las lecciones del temario en orden, sin los módulos. */
export function enOrden(modulos) {
  return (modulos || []).flatMap((m) => m.lecciones || []);
}

/**
 * Dónde seguir: la primera lección sin completar que se puede abrir; si
 * están todas, la primera.
 */
export function dondeSeguir(modulos, conAcceso) {
  const abribles = enOrden(modulos).filter((l) => puedeAbrir(l, conAcceso));

  return abribles.find((l) => !l.completada) || abribles[0] || null;
}

function Icono({ leccion, abrible, conAcceso }) {
  if (conAcceso && leccion.completada) {
    return <CheckCircle2 className="w-5 h-5 shrink-0 text-verde-oscuro" aria-label="Completada" />;
  }

  if (!abrible) {
    return <Lock className="w-5 h-5 shrink-0 text-tinta-suave" aria-label="Bloqueada" />;
  }

  if (leccion.tipo === 'evaluacion') {
    return <ClipboardCheck className="w-5 h-5 shrink-0 text-tinta-media" aria-label="Evaluación" />;
  }

  if (conAcceso) {
    return <Circle className="w-5 h-5 shrink-0 text-tinta-suave" aria-hidden="true" />;
  }

  const DelTipo = leccion.tipo === 'video' ? PlayCircle : FileText;

  return <DelTipo className="w-5 h-5 shrink-0 text-tinta-media" aria-hidden="true" />;
}

/** Módulos y lecciones del curso, con lo completado, lo bloqueado y la actual. */
function Temario({ slug, modulos, conAcceso, actual = null }) {
  if (!modulos || !modulos.length) {
    return <p className="text-sm text-tinta-media">Este curso todavía no tiene lecciones.</p>;
  }

  return (
    <nav aria-label="Temario" className="space-y-6">
      {modulos.map((m) => (
        <section key={m.id}>
          <h3 className="text-xs font-semibold uppercase tracking-wide text-tinta-media">{m.titulo}</h3>
          <ol className="mt-2 divide-y divide-borde rounded-2xl border border-borde overflow-hidden">
            {(m.lecciones || []).map((l) => {
              const abrible = puedeAbrir(l, conAcceso);
              const esActual = actual !== null && l.id === actual;
              const contenido = (
                <>
                  <Icono leccion={l} abrible={abrible} conAcceso={conAcceso} />
                  <span className="flex-1 min-w-0">
                    <span className="block truncate font-medium">{l.titulo}</span>
                    {!conAcceso && l.vista_previa && (
                      <span className="text-xs font-semibold text-verde-oscuro">Vista previa gratis</span>
                    )}
                    {conAcceso && l.bloqueada && (
                      <span className="text-xs text-tinta-media">Se habilita al aprobar la evaluación anterior</span>
                    )}
                  </span>
                  {l.duracion_seg ? <span className="text-xs text-tinta-media tabular-nums">{duracion(l.duracion_seg)}</span> : null}
                </>
              );

              return (
                <li key={l.id} className={esActual ? 'bg-verde-claro' : 'bg-white'}>
                  {abrible ? (
                    <Link
                      to={`/c/${slug}/leccion/${l.id}`}
                      aria-current={esActual ? 'page' : undefined}
                      className="flex items-center gap-3 min-h-[44px] px-4 py-3 text-sm text-tinta hover:bg-papel-hueso"
                    >
                      {contenido}
                    </Link>
                  ) : (
                    <div className="flex items-center gap-3 px-4 py-3 text-sm text-tinta-media">{contenido}</div>
                  )}
                </li>
              );
            })}
          </ol>
        </section>
      ))}
    </nav>
  );
}

export default Temario;
