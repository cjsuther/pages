import React, { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { BookOpen } from 'lucide-react';
import { api } from '../api/cliente';
import { useTitulo } from '../hooks/useTitulo';
import BarraDeProgreso from '../components/alumno/BarraDeProgreso';

/** "15/01/2027" a partir de lo que manda la API ("2027-01-15 10:00:00"). */
export function fecha(valor) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(valor || ''));

  return m ? `${m[3]}/${m[2]}/${m[1]}` : null;
}

/** /mis-cursos: los cursos que la persona puede ver ahora (acceso vigente). */
function MisCursos() {
  useTitulo('Mis cursos');
  const [cursos, setCursos] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    let activo = true;

    api('cursos/mis-cursos.php')
      .then((r) => { if (activo) setCursos(r.cursos || []); })
      .catch((e) => { if (activo) setError(e.message); });

    return () => { activo = false; };
  }, []);

  return (
    <div className="space-y-8">
      <h1 className="text-2xl sm:text-3xl font-bold text-tinta">Mis cursos</h1>

      {error && <p role="alert" className="text-red-700">{error}</p>}
      {!error && cursos === null && <p className="text-tinta-media">Cargando…</p>}

      {cursos && cursos.length === 0 && (
        <div className="rounded-2xl border border-borde bg-papel-hueso p-6 sm:p-8 text-center">
          <BookOpen className="w-8 h-8 mx-auto text-tinta-media" aria-hidden="true" />
          <p className="mt-4 font-semibold text-tinta">Todavía no tenés cursos.</p>
          <p className="mt-2 text-sm text-tinta-media">
            Cuando compres uno en la página de un artista o espacio en Rezon.ar, aparece acá.
            Si lo compraste con otra cuenta, salí y entrá con esa.
          </p>
        </div>
      )}

      {cursos && cursos.length > 0 && (
        <ul className="grid gap-5 sm:grid-cols-2">
          {cursos.map((c) => (
            <li key={c.id}>
              <Link
                to={`/c/${c.slug}`}
                className="block h-full rounded-2xl border border-borde bg-white overflow-hidden hover:border-tinta transition-colors"
              >
                {c.portada_url && (
                  <img src={c.portada_url} alt="" className="w-full aspect-video object-cover bg-papel-hueso" />
                )}
                <div className="p-4 sm:p-5 space-y-3">
                  <div>
                    <h2 className="font-semibold text-tinta break-words">{c.titulo}</h2>
                    {c.pagina && <p className="text-sm text-tinta-media">{c.pagina}</p>}
                  </div>
                  <BarraDeProgreso completadas={c.completadas} lecciones={c.lecciones} />
                  <p className="text-xs text-tinta-media">
                    {c.vence_en ? `Tu acceso vence el ${fecha(c.vence_en)}.` : 'Acceso para siempre.'}
                  </p>
                </div>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export default MisCursos;
