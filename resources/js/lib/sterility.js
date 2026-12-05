/**
 * Vigencia de la esterilización de una charola (CEYE, simulacro 2 del 18-nov-2026: «agrega countdown
 * de cuándo se caduca cada charola»). La regla de días por método vive en el servidor
 * (`SterilizationLoad::SHELF_LIFE_DAYS`); aquí solo se cuenta hacia `sterile_until`.
 *
 * Umbrales de color: ámbar a ≤ 7 días, rojo a ≤ 24 h, insignia roja al caducar.
 */
const HOUR = 3600 * 1000;
const DAY = 24 * HOUR;

/**
 * @param {{status?: string, sterile_until?: string|null}} tray
 * @param {number} now  milisegundos (Date.now()), para que la vista lo refresque cada minuto
 * @returns {{state: 'no_aplica'|'sin_fecha'|'caducada'|'vigente', label: string, tone: string, expired: boolean}}
 */
export function sterilityInfo(tray, now = Date.now()) {
  if (!tray || tray.status !== 'disponible') {
    return { state: 'no_aplica', label: '—', tone: 'muted', expired: false };
  }
  if (!tray.sterile_until) {
    return { state: 'sin_fecha', label: 'Sin fecha de esterilización registrada', tone: 'amber', expired: false };
  }
  const left = new Date(tray.sterile_until).getTime() - now;
  if (left <= 0) {
    return { state: 'caducada', label: 'Caducada · esterilizar de nuevo', tone: 'rose', expired: true };
  }

  return {
    state: 'vigente',
    label: `Caduca en ${countdown(left)}`,
    tone: left <= DAY ? 'rose' : (left <= 7 * DAY ? 'amber' : 'emerald'),
    expired: false,
  };
}

/** «12 d 05 h», o «05 h 12 min» en el último día. */
export function countdown(ms) {
  const pad = (n) => String(n).padStart(2, '0');
  const days = Math.floor(ms / DAY);
  const hours = Math.floor((ms % DAY) / HOUR);
  if (days > 0) return `${days} d ${pad(hours)} h`;
  const minutes = Math.floor((ms % HOUR) / 60000);

  return `${pad(hours)} h ${pad(minutes)} min`;
}

/** Fecha y hora local corta (dd/mm/aaaa hh:mm) para «estéril hasta». */
export function formatDateTime(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  const pad = (n) => String(n).padStart(2, '0');

  return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** Fin de vigencia de una carga a partir de su fecha y los días de su método. */
export function loadSterileUntil(load, methods = []) {
  if (!load?.load_date) return null;
  const days = (methods.find((m) => m.value === (load.method || 'vapor')) || {}).days;
  if (!days) return null;

  return new Date(new Date(load.load_date).getTime() + days * DAY).toISOString();
}
