import { reactive } from 'vue';

/**
 * `pedir()` — reemplazo de `window.prompt()` con un diálogo de la casa (26-oct-2026).
 *
 * El prompt nativo sale en el idioma y el estilo del navegador, bloquea toda la pestaña, en
 * tableta se ve distinto en cada equipo y no se puede probar de forma automática. BT-025 ya lo
 * había quitado de la cancelación de cirugías; quedaban doce: testigos del consentimiento,
 * motivos de anulación, fechas de retiro de dispositivos, reenvío de CFDI…
 *
 * Mismo contrato que `window.prompt`: devuelve una promesa con el texto escrito, o `null` si
 * se canceló. Quien lo usa sólo cambia `window.prompt(…)` por `await pedir(…)`.
 *
 * El diálogo vive UNA vez en AppLayout (`PedirDialog.vue`) y lee este estado.
 */
export const estadoPedir = reactive({
  abierto: false,
  mensaje: '',
  valor: '',
  resolver: null,
});

export function pedir(mensaje, valorInicial = '') {
  // Si quedó uno abierto (doble clic), se cancela antes de abrir el nuevo.
  if (estadoPedir.resolver) estadoPedir.resolver(null);
  return new Promise((resolve) => {
    estadoPedir.mensaje = mensaje;
    estadoPedir.valor = valorInicial ?? '';
    estadoPedir.resolver = resolve;
    estadoPedir.abierto = true;
  });
}

export function responderPedir(valor) {
  const r = estadoPedir.resolver;
  estadoPedir.resolver = null;
  estadoPedir.abierto = false;
  if (r) r(valor);
}
