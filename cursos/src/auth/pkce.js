// PKCE (RFC 7636) con S256: el verificador queda en el navegador y al
// servidor sólo va su hash. Sin dependencias: Web Crypto alcanza.

function base64url(bytes) {
  let binario = '';
  bytes.forEach((b) => { binario += String.fromCharCode(b); });

  return btoa(binario).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Texto aleatorio apto para URL, de `bytes` bytes de entropía. */
export function aleatorio(bytes = 32) {
  const valores = new Uint8Array(bytes);
  crypto.getRandomValues(valores);

  return base64url(valores);
}

/** El code_challenge de un verificador: base64url(SHA-256(verificador)). */
export async function desafioS256(verificador) {
  const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verificador));

  return base64url(new Uint8Array(hash));
}
