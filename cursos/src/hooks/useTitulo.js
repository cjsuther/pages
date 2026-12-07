import { useEffect } from 'react';

const SITIO = 'Cursos de Rezon.ar';

// Título de la pestaña. Sin react-helmet-async: alcanza con document.title y
// es una dependencia menos.
export function useTitulo(titulo) {
  useEffect(() => {
    document.title = titulo ? `${titulo} · ${SITIO}` : SITIO;
  }, [titulo]);
}
