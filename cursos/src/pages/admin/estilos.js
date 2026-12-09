// Clases de Tailwind que se repiten en el editor.
export const BOTON = 'inline-flex items-center justify-center gap-2 bg-tinta text-white text-sm font-semibold px-5 py-2.5 rounded-full hover:bg-verde-oscuro transition-colors disabled:opacity-50';
export const BOTON_SECUNDARIO = 'inline-flex items-center justify-center gap-2 border border-borde-fuerte text-tinta text-sm font-semibold px-4 py-2 rounded-full hover:border-tinta transition-colors disabled:opacity-50';
export const BOTON_ICONO = 'inline-flex items-center justify-center w-8 h-8 rounded-full text-tinta-media hover:bg-papel-hueso hover:text-tinta disabled:opacity-30';
export const CAMPO = 'w-full rounded-xl border border-borde-fuerte px-3 py-2 text-sm text-tinta focus:border-tinta focus:outline-none';
export const ETIQUETA = 'block text-sm font-semibold text-tinta mb-1';
export const TARJETA = 'rounded-2xl border border-borde bg-white p-5 sm:p-6';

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
