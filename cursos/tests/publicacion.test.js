import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

// Lo que se publica junto al bundle en public_html/cursos: el .htaccess del
// subdominio y el chequeo de salud. Si alguien afloja la CSP, que se note acá.

const leer = (ruta) => readFileSync(fileURLToPath(new URL(ruta, import.meta.url)), 'utf8');

const HTACCESS = leer('../../cursos-publico/.htaccess');

function csp() {
  const linea = HTACCESS.split('\n').find((l) => /Header always set Content-Security-Policy /.test(l));
  expect(linea).toBeDefined();
  const valor = linea.match(/"([^"]+)"/)[1];
  return Object.fromEntries(
    valor.split(';').map((d) => d.trim()).filter(Boolean).map((d) => {
      const [nombre, ...fuentes] = d.split(/\s+/);
      return [nombre, fuentes];
    })
  );
}

describe('cursos-publico/.htaccess', () => {
  it('resuelve cualquier ruta con el SPA', () => {
    expect(HTACCESS).toMatch(/RewriteCond %\{REQUEST_FILENAME\} !-f/);
    expect(HTACCESS).toMatch(/RewriteRule \. \/index\.html \[L\]/);
  });

  it('la CSP parte de nada y sólo admite scripts propios y las APIs de YouTube y Vimeo', () => {
    const d = csp();
    expect(d['default-src']).toEqual(["'none'"]);
    expect(d['script-src']).toEqual(["'self'", 'https://www.youtube.com', 'https://player.vimeo.com']);
    expect(d['style-src']).toEqual(["'self'"]);
    expect(d['object-src']).toEqual(["'none'"]);
    expect(d['frame-ancestors']).toEqual(["'none'"]);
    expect(d['base-uri']).toEqual(["'self'"]);
  });

  it('sólo se pueden embeber los reproductores de YouTube y Vimeo', () => {
    expect(csp()['frame-src']).toEqual([
      'https://www.youtube-nocookie.com',
      'https://www.youtube.com',
      'https://player.vimeo.com',
    ]);
  });

  it('no hay comodines, unsafe-* ni http:// en ninguna directiva', () => {
    for (const fuentes of Object.values(csp())) {
      for (const f of fuentes) {
        expect(f).not.toMatch(/unsafe-|\*|^http:/);
      }
    }
  });

  it('manda los headers de seguridad', () => {
    for (const header of [
      'X-Content-Type-Options "nosniff"',
      'X-Frame-Options "DENY"',
      'Referrer-Policy "strict-origin-when-cross-origin"',
      'Strict-Transport-Security',
      'Permissions-Policy',
    ]) {
      expect(HTACCESS).toContain(`Header always set ${header}`);
    }
  });
});

describe('chequeo de salud', () => {
  it('public/salud.json dice que es el servicio de cursos', () => {
    // deploy.sh busca exactamente este texto en https://cursos.rezon.ar/salud.json
    const salud = leer('../public/salud.json');
    expect(salud).toContain('"servicio":"cursos"');
    expect(JSON.parse(salud)).toEqual({ servicio: 'cursos', estado: 'ok' });
  });
});
