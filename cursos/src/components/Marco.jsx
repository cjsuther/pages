import React from 'react';
import { Link, Outlet } from 'react-router';
import logo from '@rezon-publico/logo-negro.png';
import { REZON_URL } from '../config';
import { useSesion } from '../auth/SesionContext';

/**
 * El marco de cursos.rezon.ar: barra arriba, contenido, pie abajo. Las rutas
 * se dibujan en el <Outlet />.
 */
function Marco() {
  const { estado, salir } = useSesion();

  return (
    <div className="min-h-screen bg-white text-tinta flex flex-col">
      <header className="border-b border-borde bg-white sticky top-0 z-40">
        <div className="max-w-5xl mx-auto px-5 sm:px-6 h-16 sm:h-20 flex items-center justify-between gap-4">
          <Link to="/" className="flex items-center gap-3" aria-label="Ir al inicio de Cursos de Rezon.ar">
            <img src={logo} alt="Rezonar" className="h-8 sm:h-9" />
            <span className="text-sm font-semibold text-verde-oscuro bg-verde-claro px-3 py-1 rounded-full">
              Cursos
            </span>
          </Link>
          <nav className="flex items-center gap-4 sm:gap-6">
            {estado === 'con_sesion' && (
              <>
                <Link to="/mis-cursos" className="text-sm font-semibold text-tinta-media hover:text-verde-oscuro transition-colors">
                  Mis cursos
                </Link>
                <Link to="/admin" className="hidden sm:inline text-sm font-semibold text-tinta-media hover:text-verde-oscuro transition-colors">
                  Cursos que das
                </Link>
                <button
                  type="button"
                  onClick={salir}
                  className="text-sm font-semibold text-tinta-media hover:text-verde-oscuro transition-colors"
                >
                  Salir
                </button>
              </>
            )}
            <a
              href={REZON_URL}
              className="text-sm font-semibold text-tinta-media hover:text-verde-oscuro transition-colors"
            >
              Ir a rezon.ar
            </a>
          </nav>
        </div>
      </header>

      <main className="flex-1 w-full max-w-5xl mx-auto px-5 sm:px-6 py-10 sm:py-14">
        <Outlet />
      </main>

      <footer className="border-t border-borde">
        <div className="max-w-5xl mx-auto px-5 sm:px-6 py-8 flex flex-col sm:flex-row justify-between items-center gap-4 text-sm">
          <a href="mailto:hola@rezon.ar" className="text-tinta-media hover:text-verde-oscuro font-medium transition-colors">
            Soporte
          </a>
          <p className="text-tinta-suave">© {new Date().getFullYear()} Rezonar</p>
        </div>
      </footer>
    </div>
  );
}

export default Marco;
