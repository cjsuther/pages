import React from 'react';
import { Routes, Route } from 'react-router';
import Marco from './components/Marco';
import RequiereSesion from './components/RequiereSesion';
import { SesionProvider } from './auth/SesionContext';
import Inicio from './pages/Inicio';
import NoEncontrada from './pages/NoEncontrada';
import AuthVuelta from './pages/AuthVuelta';
import AdminInicio from './pages/admin/AdminInicio';
import EditorDeCurso from './pages/admin/EditorDeCurso';
import MisCursos from './pages/MisCursos';
import Curso from './pages/Curso';
import Leccion from './pages/Leccion';

// El router lo pone main.jsx (BrowserRouter) y los tests (MemoryRouter), así
// las rutas se prueban sin tocar la URL del navegador.
function App() {
  return (
    <SesionProvider>
      <Routes>
        <Route element={<Marco />}>
          <Route index element={<Inicio />} />
          <Route path="auth/vuelta" element={<AuthVuelta />} />
          <Route path="mis-cursos" element={<RequiereSesion><MisCursos /></RequiereSesion>} />
          <Route path="c/:slug" element={<RequiereSesion><Curso /></RequiereSesion>} />
          <Route path="c/:slug/leccion/:id" element={<RequiereSesion><Leccion /></RequiereSesion>} />
          <Route path="admin" element={<RequiereSesion><AdminInicio /></RequiereSesion>} />
          <Route path="admin/cursos/:id" element={<RequiereSesion><EditorDeCurso /></RequiereSesion>} />
          <Route path="*" element={<NoEncontrada />} />
        </Route>
      </Routes>
    </SesionProvider>
  );
}

export default App;
