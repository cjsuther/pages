import React, { useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { completarLogin } from '../auth/sesion';
import { useSesion } from '../auth/SesionContext';
import { useTitulo } from '../hooks/useTitulo';

/** /auth/vuelta: rezon.ar vuelve acá con el código del SSO. */
function AuthVuelta() {
  useTitulo('Entrando');
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { entrar } = useSesion();
  const [error, setError] = useState(null);
  const hecho = useRef(false);

  useEffect(() => {
    // El código se canjea una sola vez (StrictMode monta dos veces en desarrollo).
    if (hecho.current) {
      return;
    }

    hecho.current = true;
    completarLogin(params)
      .then((destino) => navigate(destino, { replace: true }))
      .catch((e) => setError({ mensaje: e.message, volverA: e.volverA || '/' }));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (error) {
    return (
      <div className="max-w-md mx-auto text-center">
        <h1 className="text-2xl font-bold text-tinta">No pudimos entrar</h1>
        <p className="mt-4 text-tinta-media">{error.mensaje}</p>
        <button
          type="button"
          onClick={() => entrar(error.volverA)}
          className="mt-8 bg-tinta text-white font-semibold px-6 py-3 rounded-full hover:bg-verde-oscuro transition-colors"
        >
          Probar de nuevo
        </button>
      </div>
    );
  }

  return <p className="text-center text-tinta-media">Entrando con tu cuenta de Rezon.ar…</p>;
}

export default AuthVuelta;
