// Clases de Tailwind que se repiten en el editor. Todo lo que se toca mide al
// menos 44 × 44 px, y los campos usan 16 px en el celular (con menos, iOS hace
// zoom al escribir).
export const BOTON = 'inline-flex items-center justify-center gap-2 min-h-[44px] bg-tinta text-white text-sm font-semibold px-5 py-2.5 rounded-full hover:bg-verde-oscuro transition-colors disabled:opacity-50';
export const BOTON_SECUNDARIO = 'inline-flex items-center justify-center gap-2 min-h-[44px] border border-borde-fuerte text-tinta text-sm font-semibold px-4 py-2.5 rounded-full hover:border-tinta transition-colors disabled:opacity-50';
export const BOTON_ICONO = 'inline-flex shrink-0 items-center justify-center w-11 h-11 rounded-full text-tinta-media hover:bg-papel-hueso hover:text-tinta disabled:opacity-30';
export const CAMPO = 'w-full min-w-0 min-h-[44px] rounded-xl border border-borde-fuerte bg-white px-3 py-2 text-base sm:text-sm text-tinta focus:border-tinta focus:outline-none';
export const ETIQUETA = 'block text-sm font-semibold text-tinta mb-1';
export const TARJETA = 'rounded-2xl border border-borde bg-white p-4 sm:p-6';
// Un checkbox con su texto: toda la fila se puede tocar.
export const CASILLA = 'flex items-start gap-3 min-h-[44px] py-2 text-sm text-tinta cursor-pointer';
export const CASILLA_INPUT = 'mt-0.5 h-5 w-5 shrink-0';
// Un link suelto (volver, anterior, siguiente) con su zona táctil.
export const LINK_SUELTO = 'inline-flex items-center gap-1 min-h-[44px] text-sm font-semibold';

/** "$ 10.000" */
export function pesos(valor) {
  return `$ ${Number(valor || 0).toLocaleString('es-AR', { maximumFractionDigits: 2 })}`;
}

/** 754 → "12:34" */
export function duracion(segundos) {
  if (!segundos) {
    return null;
  }

  const m = Math.floor(segundos / 60);
  const s = String(segundos % 60).padStart(2, '0');

  return m >= 60 ? `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}:${s}` : `${m}:${s}`;
}
