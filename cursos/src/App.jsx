import React from 'react';
import { Routes, Route } from 'react-router';
import Marco from './components/Marco';
import Inicio from './pages/Inicio';
import NoEncontrada from './pages/NoEncontrada';

// El router lo pone main.jsx (BrowserRouter) y los tests (MemoryRouter), así
// las rutas se prueban sin tocar la URL del navegador.
function App() {
  return (
    <Routes>
      <Route element={<Marco />}>
        <Route index element={<Inicio />} />
        <Route path="*" element={<NoEncontrada />} />
      </Route>
    </Routes>
  );
}

export default App;
