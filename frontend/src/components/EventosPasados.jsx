import React, { useState } from 'react';
import { Link } from 'react-router';
import { ChevronDown, ChevronRight, Search } from 'lucide-react';

/** De a cuántos se muestran: cientos de filas de una harían eterno el editor. */
export const TANDA = 20;

/**
 * Los eventos vencidos de un grupo, en el editor de la página.
 *
 * Antes iban mezclados con los vigentes y en orden ascendente, así que en una
 * página con cientos de shows pasados el editor arrancaba por el más viejo y
 * el de esta semana quedaba al fondo. Ahora van aparte, plegados, del más
 * reciente al más viejo y de a tandas, con un filtro por nombre. Cada uno
 * tiene su acceso a las ventas, y el listado de Ventas › Entradas (que trae
 * lo vendido de cada uno y filtra los que vendieron) queda a un clic.
 *
 * La página pública no cambia: ahí los vencidos siguen sin mostrarse.
 *
 * @param pasados eventos vencidos, ya ordenados del más reciente al más viejo
 * @param fila    cómo se dibuja cada evento: la misma fila que los vigentes
 */
function EventosPasados({ pasados, fila, pageId }) {
  const [abierto, setAbierto] = useState(false);
  const [mostrados, setMostrados] = useState(TANDA);
  const [texto, setTexto] = useState('');

  const buscado = texto.trim().toLowerCase();
  const filtrados = buscado
    ? pasados.filter((e) => (e.text || '').toLowerCase().includes(buscado))
    : pasados;
  const visibles = filtrados.slice(0, mostrados);
  const Chevron = abierto ? ChevronDown : ChevronRight;

  return (
    <div className="mt-4 border-t border-borde pt-3">
      <button
        type="button"
        onClick={() => setAbierto(!abierto)}
        aria-expanded={abierto}
        className="flex items-center gap-2 text-sm font-semibold text-tinta-media hover:text-tinta transition"
      >
        <Chevron className="w-4 h-4" aria-hidden="true" />
        Eventos pasados ({pasados.length})
      </button>

      {abierto && (
        <div className="mt-3 space-y-2">
          <div className="flex flex-wrap items-center gap-3">
            <div className="relative flex-1 min-w-[12rem]">
              <Search className="w-4 h-4 text-tinta-suave absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="search"
                value={texto}
                onChange={(e) => { setTexto(e.target.value); setMostrados(TANDA); }}
                placeholder="Buscar un evento pasado"
                aria-label="Buscar un evento pasado"
                className="w-full pl-9 pr-3 py-2 rounded-lg bg-white border border-borde text-sm focus:border-verde-oscuro focus:outline-none"
              />
            </div>
            <Link
              to={`/page/${pageId}?s=ventas&v=entradas&estado=vencidos`}
              className="text-sm text-verde-oscuro hover:underline font-medium"
            >
              Ver lo vendido en los pasados
            </Link>
          </div>

          {filtrados.length === 0 && (
            <p className="text-sm text-tinta-suave py-2">Ningún evento pasado coincide con la búsqueda.</p>
          )}

          {visibles.map((evento, i) => fila(evento, i))}

          {filtrados.length > visibles.length && (
            <div className="flex items-center justify-between gap-3 pt-1">
              <span className="text-xs text-tinta-suave">
                Mostrando {visibles.length} de {filtrados.length}
              </span>
              <button
                type="button"
                onClick={() => setMostrados(mostrados + TANDA)}
                className="px-4 py-1.5 rounded-full border border-borde text-sm font-semibold text-tinta-media hover:border-borde-fuerte hover:text-tinta"
              >
                Ver más
              </button>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

export default EventosPasados;
