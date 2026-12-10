import { vi } from 'vitest';
import { crearGuardian, TOLERANCIA } from '../src/video/adelanto';
import { urlDeEmbed } from '../src/video/videos';
import { fechaYHora, textoDeRespuesta } from '../src/pages/admin/RespuestasDelAlumno';

function armar(opciones = {}) {
  let reloj = 0;
  const volver = vi.fn();
  const avisar = vi.fn();
  const g = crearGuardian({ volver, avisar, ahora: () => reloj, ...opciones });

  return { g, volver, avisar, pasar: (ms) => { reloj += ms; } };
}

describe('no dejar adelantar el video', () => {
  it('reproduciendo avanza; un salto hacia adelante vuelve a lo último visto', () => {
    const { g, volver, avisar, pasar } = armar({ inicial: 100 });

    expect(g.avance(100.5)).toBe(100.5);
    pasar(500);
    expect(g.avance(101)).toBe(101);
    pasar(500);
    expect(g.avance(400)).toBeNull();

    expect(volver).toHaveBeenCalledWith(101);
    expect(avisar).toHaveBeenCalledTimes(1);
    expect(g.maximo).toBe(101);
  });

  it('volver atrás siempre se puede, y lo visto no baja', () => {
    const { g, volver, pasar } = armar({ inicial: 300 });

    expect(g.salto(10)).toBe(10);
    pasar(500);
    expect(g.avance(10.5)).toBe(10.5);
    expect(volver).not.toHaveBeenCalled();
    expect(g.maximo).toBe(300);

    // Y puede volver a adelantar hasta lo que ya había visto.
    expect(g.salto(299)).toBe(299);
    expect(volver).not.toHaveBeenCalled();
  });

  it('tolera saltos chicos (los avisos llegan cada medio segundo, y a 2x)', () => {
    const { g, volver, pasar } = armar({ inicial: 50 });

    expect(g.salto(50 + TOLERANCIA)).toBe(52);
    pasar(500);
    expect(g.avance(53)).toBe(53);
    pasar(500);
    expect(g.avance(54)).toBe(54);
    expect(volver).not.toHaveBeenCalled();
  });

  it('con la pestaña en segundo plano los avisos se espacian: cuenta el reloj', () => {
    const { g, volver, pasar } = armar({ inicial: 0 });

    g.avance(0);
    pasar(60000);
    expect(g.avance(60)).toBe(60);
    expect(volver).not.toHaveBeenCalled();
  });

  it('pausar mucho tiempo no habilita a adelantar ese tiempo', () => {
    const { g, volver, pasar } = armar({ inicial: 10 });

    g.avance(10);
    g.quieto();
    pasar(10 * 60 * 1000);
    expect(g.avance(600)).toBeNull();
    expect(volver).toHaveBeenCalledWith(10);
  });

  it('un salto adelante sin reproducir (buscar en pausa) también vuelve', () => {
    const { g, volver } = armar({ inicial: 20 });

    expect(g.salto(200)).toBeNull();
    expect(volver).toHaveBeenCalledWith(20);
  });

  it('el fin sólo vale si vio casi todo el video', () => {
    expect(armar({ inicial: 100 }).g.puedeTerminar(600)).toBe(false);
    expect(armar({ inicial: 569 }).g.puedeTerminar(600)).toBe(true);
    expect(armar({ inicial: 0 }).g.puedeTerminar(null)).toBe(true);
  });

  it('sin bloqueo anota lo visto sin frenar', () => {
    const { g, volver } = armar({ inicial: 0 });

    expect(g.visto(500)).toBe(500);
    expect(volver).not.toHaveBeenCalled();
    expect(g.maximo).toBe(500);
  });

  it('apaga los atajos de teclado del reproductor y en el iPhone se ve dentro de la página', () => {
    const yt = new URL(urlDeEmbed({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, 'x', 0, { sinAdelantar: true }));
    expect(yt.searchParams.get('disablekb')).toBe('1');
    expect(yt.searchParams.get('playsinline')).toBe('1');
    expect(new URL(urlDeEmbed({ proveedor: 'youtube', id: 'dQw4w9WgXcQ' }, 'x')).searchParams.has('disablekb')).toBe(false);

    expect(urlDeEmbed({ proveedor: 'vimeo', id: '123' }, 'x', 0, { sinAdelantar: true }))
      .toBe('https://player.vimeo.com/video/123?dnt=1&keyboard=0');
  });

  it('posiciones que no son números cuentan como el principio; sin opciones usa el reloj de verdad', () => {
    const volver = vi.fn();
    const g = crearGuardian({ inicial: 'x', volver });

    expect(g.avance(undefined)).toBe(0);
    expect(g.salto('nada')).toBe(0);
    expect(g.visto(null)).toBe(0);
    expect(g.maximo).toBe(0);
    expect(g.volverAlMaximo()).toBeNull();
    expect(volver).toHaveBeenCalledWith(0);
  });
});

describe('cómo se leen las respuestas en el detalle del alumno', () => {
  it('fecha y hora', () => {
    expect(fechaYHora('2026-12-10 14:05:33')).toBe('10/12/2026 14:05');
    expect(fechaYHora('2026-12-10')).toBe('10/12/2026');
    expect(fechaYHora(null)).toBe('');
  });

  it('opción, verdadero o falso, o sin respuesta', () => {
    expect(textoDeRespuesta({ tipo: 'opcion_multiple', opciones: ['Do', 'Re'] }, 1)).toBe('Re');
    expect(textoDeRespuesta({ tipo: 'opcion_multiple', opciones: ['Do'] }, 3)).toBe('Opción 4');
    expect(textoDeRespuesta({ tipo: null, opciones: null }, 0)).toBe('Opción 1');
    expect(textoDeRespuesta({ tipo: 'verdadero_falso' }, false)).toBe('Falso');
    expect(textoDeRespuesta({ tipo: null }, true)).toBe('Verdadero');
    expect(textoDeRespuesta({ tipo: 'opcion_multiple' }, null)).toBe('Sin respuesta');
  });
});
