import React, { createContext, useContext, useEffect, useMemo, useState } from 'react';
import { cerrarSesion, conectarPestanas, hayRefresco, iniciarLogin, suscribir, tokenDeAcceso } from './sesion';

const SesionContext = createContext(null);

/**
 * Si hay sesión en cursos.rezon.ar. Estados: 'cargando' (hay un refresco
 * guardado y se está canjeando), 'con_sesion' y 'sin_sesion'.
 */
export function SesionProvider({ children }) {
  const [estado, setEstado] = useState(() => (hayRefresco() ? 'cargando' : 'sin_sesion'));

  useEffect(() => {
    const dejar = suscribir((conSesion) => setEstado(conSesion ? 'con_sesion' : 'sin_sesion'));
    // Las otras pestañas avisan cuando refrescan o salen.
    const desconectar = conectarPestanas();

    if (hayRefresco()) {
      tokenDeAcceso().then((token) => setEstado(token ? 'con_sesion' : 'sin_sesion'));
    }

    return () => {
      dejar();
      desconectar();
    };
  }, []);

  const valor = useMemo(() => ({
    estado,
    entrar: (volverA) => iniciarLogin(volverA),
    salir: () => cerrarSesion(),
  }), [estado]);

  return <SesionContext.Provider value={valor}>{children}</SesionContext.Provider>;
}

export function useSesion() {
  return useContext(SesionContext);
}
