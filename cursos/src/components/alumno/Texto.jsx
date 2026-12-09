import React from 'react';

/**
 * Un texto del creador. Siempre como texto (React lo escapa): nunca se
 * inserta HTML de nadie. Los párrafos se separan con una línea en blanco y
 * se respetan los saltos de línea.
 */
function Texto({ contenido, className = '' }) {
  const parrafos = String(contenido || '')
    .split(/\n\s*\n/)
    .map((p) => p.trim())
    .filter(Boolean);

  if (!parrafos.length) {
    return null;
  }

  return (
    <div className={`space-y-4 text-tinta leading-relaxed ${className}`}>
      {parrafos.map((p, i) => (
        // eslint-disable-next-line react/no-array-index-key
        <p key={i} className="whitespace-pre-line">{p}</p>
      ))}
    </div>
  );
}

export default Texto;
