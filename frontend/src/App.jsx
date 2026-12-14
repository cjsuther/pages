import React, { useState, useEffect } from 'react';
import { BrowserRouter, Routes, Route, Navigate } from 'react-router';
import { HelmetProvider } from 'react-helmet-async';
import { usePageTracking } from './hooks/usePageTracking';
import Home from './pages/Home';
import ParaArtistas from './pages/ParaArtistas';
import ParaAsistentes from './pages/ParaAsistentes';
import Comisiones from './pages/Comisiones';
import Precios from './pages/Precios';
import Login, { SinSesion } from './pages/Login';
import Register from './pages/Register';
import Pages from './pages/Pages';
import MyPages from './pages/MyPages';
import PageEditor from './pages/PageEditor';
import ItemEditor from './pages/ItemEditor';
import Puerta from './pages/Puerta';
import VentaEnVivo from './pages/VentaEnVivo';
import PublicPage from './pages/PublicPage';
import EventDetail from './pages/EventDetail';
import PaginaDeProducto from './pages/PaginaDeProducto';
import EstadoOrden from './pages/EstadoOrden';
import EstadoCompra from './pages/EstadoCompra';
import Descarga from './pages/Descarga';
import Baja from './pages/Baja';
import Autorizar from './pages/Autorizar';
import SubirImagen from './pages/SubirImagen';
import { paginaDelDominio } from './utils/dominio';
import { esSitioCarcajada } from './utils/carcajada';
import RutasCarcajada from './carcajada/RutasCarcajada';

// La URL de la API sale de VITE_API_URL (ver .env.production). El valor por
// defecto es el de desarrollo, así que `npm run dev` funciona sin configurar
// nada y el build de producción no depende de editar este archivo a mano.
const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

export const AuthContext = React.createContext(null);

function AppRoutes() {
  usePageTracking();
  return null;
}

function App() {
  const [token, setToken] = useState(localStorage.getItem('token'));
  const [user, setUser] = useState(null);
  // Si esta persona administra la plataforma. Sólo decide qué ofrece la
  // interfaz: cada endpoint vuelve a verificarlo por su cuenta, así que
  // ponerlo en true a mano desde la consola no habilita nada.
  const [esPlataforma, setEsPlataforma] = useState(false);

  useEffect(() => {
    if (!token) {
      setEsPlataforma(false);
      return undefined;
    }

    const userData = JSON.parse(localStorage.getItem('user') || 'null');
    setUser(userData);

    let vigente = true;

    fetch(`${API_URL}/users/profile.php`, { headers: { Authorization: `Bearer ${token}` } })
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        if (vigente && d) setEsPlataforma(Boolean(d.es_plataforma));
      })
      .catch(() => {});

    return () => { vigente = false; };
  }, [token]);

  const login = (token, user) => {
    localStorage.setItem('token', token);
    localStorage.setItem('user', JSON.stringify(user));
    setToken(token);
    setUser(user);
  };

  const logout = () => {
    localStorage.removeItem('token');
    localStorage.removeItem('user');
    setToken(null);
    setUser(null);
  };

  const updateUser = (updatedUser) => {
    localStorage.setItem('user', JSON.stringify(updatedUser));
    setUser(updatedUser);
  };

  return (
    <HelmetProvider>
      <AuthContext.Provider value={{ token, user, esPlataforma, login, logout, updateUser, apiUrl: API_URL }}>
        <BrowserRouter>
          <AppRoutes />
          {/* Carcajada vive en su subdominio con esta misma aplicación: las
              cuentas, la API y los componentes son los de Rezonar, y lo único
              que cambia son las pantallas. */}
          {esSitioCarcajada() ? <RutasCarcajada apiUrl={API_URL} /> : (
          <Routes>
            {/* En un dominio propio la raíz es la página, no el home de
                Rezonar. El resto de las rutas —/evento, /entrada— andan igual
                en los dos dominios: es la misma aplicación. */}
            <Route
              path="/"
              element={paginaDelDominio()
                ? <PublicPage slugForzado={paginaDelDominio()} />
                : <Home />}
            />
            {/* Antes de /:slug, como el resto de las rutas del sitio. */}
            <Route path="/artistas" element={<ParaArtistas />} />
            <Route path="/asistentes" element={<ParaAsistentes />} />
            <Route path="/precios" element={<Precios />} />
            {/* Con sesión, al destino anotado antes de entrar (o a la raíz). */}
            <Route path="/login" element={<SinSesion><Login /></SinSesion>} />
            <Route path="/register" element={<SinSesion><Register /></SinSesion>} />
            <Route path="/pages" element={token ? <Pages /> : <Navigate to="/login" />} />
            <Route path="/my-pages" element={token ? <MyPages /> : <Navigate to="/login" />} />
            {/* El reporte de la plataforma. Quién puede verlo lo decide el
                servidor: acá sólo se exige estar identificado. */}
            <Route path="/comisiones" element={token ? <Comisiones /> : <Navigate to="/login" />} />
            <Route path="/page/:id" element={token ? <PageEditor /> : <Navigate to="/login" />} />
            <Route path="/page/:id/item/:linkId" element={token ? <ItemEditor /> : <Navigate to="/login" />} />
            <Route path="/evento/:id" element={<EventDetail />} />
            {/* El link para compartir un producto digital (#27). */}
            <Route path="/producto/:id" element={<PaginaDeProducto />} />
            <Route path="/entrada/:codigo" element={<EstadoOrden apiUrl={API_URL} />} />
            {/* Productos digitales: la vuelta de Mercado Pago y el link del
                mail, que lleva el token después del #. */}
            <Route path="/compra/:codigo" element={<EstadoCompra apiUrl={API_URL} />} />
            <Route path="/descarga" element={<Descarga apiUrl={API_URL} />} />
            <Route path="/baja-de-mails" element={<Baja apiUrl={API_URL} />} />
            <Route path="/puerta" element={<Puerta apiUrl={API_URL} />} />
            {/* La clave va en la dirección: es lo que le permite a WhatsApp
                mostrar el afiche del evento al compartir el link. Sin clave
                sigue andando para los links viejos, que la llevaban tras el #. */}
            <Route path="/venta" element={<VentaEnVivo apiUrl={API_URL} />} />
            <Route path="/venta/:clave" element={<VentaEnVivo apiUrl={API_URL} />} />
            {/* Antes de /:slug: es una ruta del sitio, no una página pública. */}
            <Route path="/oauth/authorize" element={<Autorizar />} />
            <Route path="/subir/:token" element={<SubirImagen />} />
            <Route path="/:slug" element={<PublicPage />} />
          </Routes>
          )}
        </BrowserRouter>
      </AuthContext.Provider>
    </HelmetProvider>
  );
}

export default App;
