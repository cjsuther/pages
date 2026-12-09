import React from 'react';
import { useLocation } from 'react-router';
import { LogIn } from 'lucide-react';
import { useSesion } from '../auth/SesionContext';

/** Lo de adentro sólo con sesión; si no, el botón para entrar con rezon.ar. */
function RequiereSesion({ children }) {
  const { estado, entrar } = useSesion();
  const location = useLocation();

  if (estado === 'cargando') {
    return <p className="text-center text-tinta-media">Cargando…</p>;
  }

  if (estado !== 'con_sesion') {
    return (
      <div className="max-w-md mx-auto text-center">
        <h1 className="text-2xl font-bold text-tinta">Entrá para seguir</h1>
        <p className="mt-4 text-tinta-media">
          Usá tu cuenta de Rezon.ar: si ya entraste en rezon.ar, no te vamos a pedir la contraseña.
        </p>
        <button
          type="button"
          onClick={() => entrar(location.pathname + location.search)}
          className="mt-8 inline-flex items-center gap-2 bg-tinta text-white font-semibold px-6 py-3 rounded-full hover:bg-verde-oscuro transition-colors"
        >
          <LogIn className="w-5 h-5" aria-hidden="true" />
          Entrar con Rezon.ar
        </button>
      </div>
    );
  }

  return children;
}

export default RequiereSesion;
