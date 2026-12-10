import React, { useEffect, useState } from 'react';
import { Link, Outlet, useLocation } from 'react-router';
import { Menu, X } from 'lucide-react';
import logo from '@rezon-publico/logo-negro.png';
import { REZON_URL } from '../config';
import { useSesion } from '../auth/SesionContext';

const LINK_ANCHO = 'text-sm font-semibold text-tinta-media hover:text-verde-oscuro transition-colors';
const LINK_MENU = 'flex items-center w-full min-h-[44px] px-5 text-base font-semibold text-tinta hover:bg-papel-hueso transition-colors';

/** Los destinos de la barra; los mismos en la barra ancha y en el menú del celular. */
function Destinos({ estado, salir, claseLink, claseItem = '' }) {
  return (
    <>
      {estado === 'con_sesion' && (
        <>
          <li className={claseItem}><Link to="/mis-cursos" className={claseLink}>Mis cursos</Link></li>
          <li className={claseItem}><Link to="/admin" className={claseLink}>Administrar cursos</Link></li>
          <li className={claseItem}>
            <button type="button" onClick={salir} className={`${claseLink} text-left`}>Salir</button>
          </li>
        </>
      )}
      <li className={claseItem}><a href={REZON_URL} className={claseLink}>Ir a rezon.ar</a></li>
    </>
  );
}

/**
 * El marco de cursos.rezon.ar: barra arriba, contenido, pie abajo. Las rutas
 * se dibujan en el <Outlet />. Desde md la barra muestra todos los destinos;
 * más angosto, van en un menú que se abre con el botón de la derecha.
 */
function Marco() {
  const { estado, salir } = useSesion();
  const { pathname } = useLocation();
  const [menuAbierto, setMenuAbierto] = useState(false);

  // Al ir a otra pantalla el menú se cierra solo.
  useEffect(() => { setMenuAbierto(false); }, [pathname]);

  useEffect(() => {
    if (!menuAbierto) {
      return undefined;
    }

    const alTeclear = (e) => {
      if (e.key === 'Escape') {
        setMenuAbierto(false);
      }
    };
    document.addEventListener('keydown', alTeclear);

    return () => document.removeEventListener('keydown', alTeclear);
  }, [menuAbierto]);

  const salirYCerrar = () => {
    setMenuAbierto(false);
    salir();
  };

  return (
    <div className="min-h-screen bg-white text-tinta flex flex-col">
      <header className="border-b border-borde bg-white sticky top-0 z-40">
        <div className="max-w-5xl mx-auto px-4 sm:px-6 h-16 sm:h-20 flex items-center justify-between gap-4">
          <Link to="/" className="flex items-center gap-3 min-w-0 min-h-[44px]" aria-label="Ir al inicio de Cursos de Rezon.ar">
            <img src={logo} alt="Rezonar" className="h-8 sm:h-9" />
            <span className="text-sm font-semibold text-verde-oscuro bg-verde-claro px-3 py-1 rounded-full">
              Cursos
            </span>
          </Link>

          <nav aria-label="Principal" className="hidden md:block">
            <ul className="flex items-center gap-6">
              <Destinos estado={estado} salir={salir} claseLink={`${LINK_ANCHO} inline-flex items-center justify-center min-h-[44px] min-w-[44px]`} />
            </ul>
          </nav>

          <button
            type="button"
            className="md:hidden inline-flex items-center justify-center w-11 h-11 -mr-2 rounded-full text-tinta hover:bg-papel-hueso"
            aria-expanded={menuAbierto}
            aria-controls="menu-movil"
            aria-label={menuAbierto ? 'Cerrar menú' : 'Abrir menú'}
            onClick={() => setMenuAbierto((a) => !a)}
          >
            {menuAbierto ? <X className="w-6 h-6" aria-hidden="true" /> : <Menu className="w-6 h-6" aria-hidden="true" />}
          </button>
        </div>

        {menuAbierto && (
          <nav id="menu-movil" aria-label="Menú" className="md:hidden border-t border-borde bg-white">
            <ul className="py-2">
              <Destinos estado={estado} salir={salirYCerrar} claseLink={LINK_MENU} />
            </ul>
          </nav>
        )}
      </header>

      <main className="flex-1 w-full max-w-5xl mx-auto px-4 sm:px-6 py-8 sm:py-14">
        <Outlet />
      </main>

      <footer className="border-t border-borde">
        <div className="max-w-5xl mx-auto px-4 sm:px-6 py-6 sm:py-8 flex flex-col sm:flex-row justify-between items-center gap-2 sm:gap-4 text-sm">
          <a href="mailto:hola@rezon.ar" className="inline-flex items-center min-h-[44px] px-2 text-tinta-media hover:text-verde-oscuro font-medium transition-colors">
            Soporte
          </a>
          <p className="text-tinta-suave">© {new Date().getFullYear()} Rezonar</p>
        </div>
      </footer>
    </div>
  );
}

export default Marco;
