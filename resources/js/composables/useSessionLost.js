// Sesión perdida: una sola regla para reconocerla y un solo aviso.
//
// Con la sesión caducada, las rutas web redirigen al login aunque se pida JSON (302; `fetch`
// la sigue y entrega el 200 de /login con `redirected` en true, así que `res.ok` NO basta),
// o contestan 419 (token CSRF de una sesión que ya no existe); 401 queda por si algún día se
// responde JSON. `fetch` no falla con ninguno: hay que mirar la respuesta, y antes que `res.ok`.
// Quien lo detecte (la campana y el pin de AppLayout, o el autoguardado) llama a
// `notifySessionLost()` y AppLayout muestra el aviso rojo.
export const SESSION_LOST_EVENT = 'his:session-lost';

export function isSessionLostResponse(res) {
  return Boolean(res) && (res.redirected || res.status === 401 || res.status === 419);
}

export function notifySessionLost() {
  window.dispatchEvent(new CustomEvent(SESSION_LOST_EVENT));
}
