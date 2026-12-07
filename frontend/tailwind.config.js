// Colores y tipografía de la marca: viven en compartido/tailwind-preset.js,
// que también usa cursos/, así las dos apps no pueden decir cosas distintas.
import rezon from '../compartido/tailwind-preset.js';

export default {
  presets: [rezon],
  content: [
    "./index.html",
    "./src/**/*.{js,jsx}"
  ],
  plugins: [],
}
