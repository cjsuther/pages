// Direcciones públicas. No hay secretos: todo esto queda en el bundle.
export const REZON_URL = import.meta.env.VITE_REZON_URL || 'https://rezon.ar';

// La API es la de rezon.ar (docs/ANALISIS-CURSOS.md §3).
export const API_URL = import.meta.env.VITE_API_URL || `${REZON_URL}/api`;

// El cliente OAuth "de la casa" que registra migration_oauth_cursos.sql y el
// recurso al que queda atado el token: un token de cursos no sirve para nada
// más de rezon.ar.
export const CLIENT_ID = 'cursos';
export const RECURSO = 'https://cursos.rezon.ar';
export const ALCANCE = 'cursos';
