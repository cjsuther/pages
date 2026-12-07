// Direcciones públicas. No hay secretos: todo esto queda en el bundle.
// Por ahora la app no llama a la API; VITE_API_URL se va a usar desde la
// fase 1 (docs/ANALISIS-CURSOS.md §8).
export const REZON_URL = import.meta.env.VITE_REZON_URL || 'https://rezon.ar';
