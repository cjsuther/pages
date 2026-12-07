// Los colores y la tipografía son los de rezon.ar: salen del mismo preset.
import rezon from '../compartido/tailwind-preset.js';

export default {
  presets: [rezon],
  content: [
    './index.html',
    './src/**/*.{js,jsx}',
  ],
  plugins: [],
};
