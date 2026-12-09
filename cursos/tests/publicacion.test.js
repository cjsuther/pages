import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

// Lo que se publica junto al bundle en public_html/cursos: el .htaccess del
// subdominio y el chequeo de salud. Si alguien afloja la CSP, que se note acá.

const leer = (ruta) => readFileSync(fileURLToPath(new URL(ruta, import.meta.url)), 'utf8');

const HTACCESS = leer('../../cursos-publico/.htaccess');

function csp(header = 'Content-Security-Policy') {
  const linea = HTACCESS.split('\n').find((l) => l.trim().startsWith(`Header always set ${header} `));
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

  describe('la CSP nueva del reproductor del alumno, en Report-Only', () => {
    it('está, y no reemplaza a la que se aplica', () => {
      expect(csp()['default-src']).toEqual(["'none'"]);
      expect(csp('Content-Security-Policy-Report-Only')['default-src']).toEqual(["'none'"]);
    });

    it('sólo deja embeber youtube-nocookie y Vimeo, y cargar sus APIs', () => {
      const d = csp('Content-Security-Policy-Report-Only');
      expect(d['frame-src']).toEqual(['https://www.youtube-nocookie.com', 'https://player.vimeo.com']);
      expect(d['script-src']).toEqual(["'self'", 'https://www.youtube.com', 'https://player.vimeo.com']);
      expect(d['img-src']).toEqual(["'self'", 'https://rezon.ar', 'https://i.ytimg.com', 'https://i.vimeocdn.com']);
      expect(d['connect-src']).toEqual(["'self'", 'https://rezon.ar']);
      expect(d['style-src']).toEqual(["'self'"]);
      expect(d['object-src']).toEqual(["'none'"]);
      expect(d['frame-ancestors']).toEqual(["'none'"]);
      expect(d['base-uri']).toEqual(["'self'"]);
    });

    it('no admite comodines, unsafe-*, http:// ni data:', () => {
      for (const fuentes of Object.values(csp('Content-Security-Policy-Report-Only'))) {
        for (const f of fuentes) {
          expect(f).not.toMatch(/unsafe-|\*|^http:|^data:/);
        }
      }
    });

    it('lo que arma el reproductor entra en la política nueva', async () => {
      const { urlDeEmbed, SCRIPT_YOUTUBE, SCRIPT_VIMEO } = await import('../src/video/videos');
      const d = csp('Content-Security-Policy-Report-Only');
      const origen = (u) => new URL(u).origin;

      expect(d['frame-src']).toContain(origen(urlDeEmbed({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, 'https://cursos.rezon.ar', 30)));
      expect(d['frame-src']).toContain(origen(urlDeEmbed({ proveedor: 'vimeo', id: '1', hash: 'ab' }, 'https://cursos.rezon.ar', 30)));
      expect(d['script-src']).toContain(origen(SCRIPT_YOUTUBE));
      expect(d['script-src']).toContain(origen(SCRIPT_VIMEO));
    });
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
