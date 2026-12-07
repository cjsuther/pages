import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach, beforeEach, vi } from 'vitest';

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
  localStorage.clear();
  sessionStorage.clear();
});

beforeEach(() => {
  // Ningún test sale a la red: quien necesite una respuesta la simula.
  global.fetch = vi.fn(() =>
    Promise.reject(new Error('fetch no simulado en el test'))
  );
});
