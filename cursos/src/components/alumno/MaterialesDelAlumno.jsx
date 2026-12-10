import React, { useState } from 'react';
import { Download, Paperclip } from 'lucide-react';
import { descargar, tamano } from '../../pages/admin/Materiales';

/** Los materiales descargables de un curso o una lección (la API sólo los manda con acceso). */
function MaterialesDelAlumno({ materiales, titulo = 'Materiales' }) {
  const [bajando, setBajando] = useState(null);
  const [error, setError] = useState(null);

  if (!materiales || !materiales.length) {
    return null;
  }

  const bajar = async (m) => {
    setBajando(m.id);
    setError(null);

    try {
      await descargar('cursos/material.php', { id: m.id }, m.nombre);
    } catch (e) {
      setError(e.message);
    } finally {
      setBajando(null);
    }
  };

  return (
    <section aria-label={titulo} className="rounded-2xl border border-borde p-4 sm:p-5">
      <h2 className="flex items-center gap-2 font-semibold text-tinta">
        <Paperclip className="w-4 h-4" aria-hidden="true" />
        {titulo}
      </h2>
      <ul className="mt-2 divide-y divide-borde">
        {materiales.map((m) => (
          <li key={m.id} className="flex items-center justify-between gap-3 text-sm">
            <span className="min-w-0 truncate text-tinta">
              {m.nombre} <span className="text-tinta-media">· {tamano(m.bytes)}</span>
            </span>
            <button
              type="button"
              onClick={() => bajar(m)}
              disabled={bajando !== null}
              aria-label={`Bajar ${m.nombre}`}
              className="inline-flex items-center gap-1.5 shrink-0 min-h-[44px] px-2 -mr-2 font-semibold text-verde-oscuro hover:underline disabled:opacity-50"
            >
              <Download className="w-4 h-4" aria-hidden="true" />
              {bajando === m.id ? 'Bajando…' : 'Bajar'}
            </button>
          </li>
        ))}
      </ul>
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
    </section>
  );
}

export default MaterialesDelAlumno;
