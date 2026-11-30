/** Zona en la que se viven los shows: la misma que usa la API (api/lib/Fechas.php). */
export const ZONA_ARGENTINA = 'America/Argentina/Buenos_Aires';

const formatoIso = new Intl.DateTimeFormat('en-CA', {
  timeZone: ZONA_ARGENTINA,
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
});

/**
 * Hoy en Argentina, en AAAA-MM-DD, para comparar con las fechas de los shows.
 *
 * `toISOString()` da la fecha en UTC: después de las 21 de Argentina ya es
 * mañana, y el show de esa noche figuraba como pasado.
 */
export function hoyEnArgentina(ahora = new Date()) {
  const partes = Object.fromEntries(formatoIso.formatToParts(ahora).map((p) => [p.type, p.value]));

  return `${partes.year}-${partes.month}-${partes.day}`;
}
