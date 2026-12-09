import React from 'react';

/** "3 de 10 lecciones" con su barra. */
function BarraDeProgreso({ completadas = 0, lecciones = 0 }) {
  const pct = lecciones > 0 ? Math.round((Math.min(completadas, lecciones) / lecciones) * 100) : 0;

  return (
    <div>
      <div
        role="progressbar"
        aria-label="Avance del curso"
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={pct}
        className="h-2 w-full rounded-full bg-papel-hueso overflow-hidden"
      >
        <div className="h-full rounded-full bg-verde-oscuro transition-all" style={{ width: `${pct}%` }} />
      </div>
      <p className="mt-1.5 text-xs text-tinta-media">
        {completadas} de {lecciones} {lecciones === 1 ? 'lección' : 'lecciones'} · {pct}%
      </p>
    </div>
  );
}

export default BarraDeProgreso;
