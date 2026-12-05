import { reactive } from 'vue';

/**
 * `confirmar()` — confirmación de la casa antes de guardar algo que después no se edita libre
 * (simulacro 2, 18-nov-2026: «agregar alertas antes de guardar en transoperatorio»).
 *
 * Hermano de `pedir()` (usePedir.js) y por las mismas razones no usa `window.confirm`: el nativo
 * sale con el estilo del navegador, bloquea la pestaña y no puede listar avisos.
 *
 *   const ok = await confirmar({
 *     titulo: 'Antes de guardar…',
 *     mensaje: 'Es uno solo por cirugía.',
 *     avisos: [{ texto: 'Gasas: el final no cuadra', grave: true }, 'Falta el servicio'],
 *     aceptar: 'Guardar así',
 *   });
 *
 * Devuelve una promesa con `true` (aceptó) o `false` (canceló o cerró). El diálogo vive UNA vez
 * en AppLayout (`ConfirmarDialog.vue`) y lee este estado.
 */
export const estadoConfirmar = reactive({
  abierto: false,
  titulo: '',
  mensaje: '',
  avisos: [],
  aceptar: 'Aceptar',
  cancelar: 'Cancelar',
  resolver: null,
});

export function confirmar({ titulo = 'Confirmar', mensaje = '', avisos = [], aceptar = 'Aceptar', cancelar = 'Cancelar' } = {}) {
  // Si quedó uno abierto (doble clic), se cancela antes de abrir el nuevo.
  if (estadoConfirmar.resolver) estadoConfirmar.resolver(false);
  return new Promise((resolve) => {
    Object.assign(estadoConfirmar, {
      titulo,
      mensaje,
      avisos: avisos.map((a) => (typeof a === 'string' ? { texto: a, grave: false } : a)),
      aceptar,
      cancelar,
      resolver: resolve,
      abierto: true,
    });
  });
}

export function responderConfirmar(valor) {
  const r = estadoConfirmar.resolver;
  estadoConfirmar.resolver = null;
  estadoConfirmar.abierto = false;
  if (r) r(!!valor);
}
