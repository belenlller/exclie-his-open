// Formas vacías de las secciones de la hoja de enfermería (F3c). Las llaves espejan
// App\Support\Clinical\NursingIntraop y NursingShortStay; el servidor normaliza al guardar.

/** Cuenta de materiales y textiles del trans-operatorio (p. 14), en el orden del papel. */
export const INTRAOP_MATERIALS = [
  ['gasas', 'Gasas'], ['compresas', 'Compresas'], ['hoja_bisturi', 'Hoja de bisturí'], ['agujas', 'Agujas'],
  ['tapon_nasal', 'Tapón nasal'], ['push', 'Push'], ['suturas', 'Suturas'], ['otras', 'Otras'],
];

// Espejo de NursingIntraop::num(): un número o una sumatoria de enteros («10+10+10»).
export function intraopNum(v) {
  const s = String(v ?? '').replace(/\s+/g, '');
  if (s === '') return null;
  if (/^\d+(\+\d+)*$/.test(s)) return s.split('+').reduce((a, n) => a + Number(n), 0);
  return Number.isNaN(Number(s)) ? null : Number(s);
}
// Lo esperado al final = el intermedio (cuenta corrida, sumatoria si se agregó material) o, si
// quedó vacío, el inicio. Como la lleva la clínica (simulacro 13-nov-2026).
export function intraopEsperado(row) {
  const esperado = intraopNum(row?.intermedio) ?? intraopNum(row?.inicio);
  return esperado === null ? '' : esperado;
}
export function intraopCuadra(row) {
  const t = intraopEsperado(row); const f = intraopNum(row?.final);
  return t === '' || f === null ? null : t === f;
}

/**
 * Avisos antes de guardar el registro trans-operatorio (simulacro 2, 18-nov-2026: «agregar
 * alertas antes de guardar en transoperatorio»). No bloquean —enfermería puede tener una razón—
 * pero se leen antes de asentar un registro que después solo se corrige con motivo.
 * `grave` marca lo que pone en riesgo a la paciente (cuenta que no cuadra, esterilización
 * positiva, incidente sin detalle).
 *
 * @returns {{texto: string, grave: boolean}[]}
 */
export function intraopAvisos(io) {
  const avisos = [];
  const add = (texto, grave = false) => avisos.push({ texto, grave });
  const filas = INTRAOP_MATERIALS.map(([k, label]) => [k === 'otras' && io.otras_label ? io.otras_label : label, io.material_count?.[k] ?? {}]);
  const capturadas = filas.filter(([, r]) => [r.inicio, r.intermedio, r.final].some((v) => String(v ?? '').trim() !== ''));

  if (!capturadas.length) add('La cuenta de materiales y textiles está vacía.');
  for (const [label, r] of capturadas) {
    if (intraopNum(r.final) === null) add(`${label}: falta la cuenta final.`, true);
    else if (intraopCuadra(r) === false) add(`${label}: el final (${intraopNum(r.final)}) no cuadra con lo esperado (${intraopEsperado(r)}).`, true);
  }
  if (!String(io.instrument_count?.cuenta ?? '').trim()) add('Falta la cuenta de instrumental.');
  if (!io.sterilization_validation) add('Falta la validación de esterilización (positivo o negativo).');
  else if (io.sterilization_validation === 'positivo') add('La validación de esterilización está marcada como POSITIVA.', true);
  if (!io.pathology?.v) add('No se indicó si hubo muestras patológicas.');
  else if (io.pathology.v === 'si' && !String(io.pathology.especimen ?? '').trim()) add('Hay muestras patológicas pero falta el espécimen.', true);
  if (!io.incidents?.v) add('No se indicó si hubo incidentes o accidentes.');
  else if (io.incidents.v === 'si' && !String(io.incidents.detail ?? '').trim()) add('Se marcó un incidente pero falta especificarlo.', true);
  if (!String(io.transfer_service ?? '').trim()) add('Falta el servicio al que se transfiere a la paciente.');
  return avisos;
}

export function emptyIntraop() {
  return {
    material_count: Object.fromEntries(INTRAOP_MATERIALS.map(([k]) => [k, { inicio: '', intermedio: '', final: '' }])),
    otras_label: '',
    instrument_count: { tiempo: '', cuenta: '', bulldogs: '' },
    sterilization_validation: '',
    medications: [],
    pathology: { v: '', especimen: '', patologo: '', medico_tratante: '' },
    transfer_service: '',
    incidents: { v: '', detail: '' },
    // Nota general de enfermería del quirófano (simulacro 13-nov-2026): la PAE es de piso.
    nota_general: '',
  };
}

/** Enfermería en corta estancia + time-out (p. 18). */
export const SHORT_STAY_PHASES = [['pre', 'Preoperatorio'], ['trans', 'Transoperatorio'], ['post', 'Post-operatorio']];
export const SHORT_STAY_VITALS = [['sat', 'Sat.'], ['ta', 'T.A.'], ['pulso', 'Pulso'], ['temp', 'Temp.'], ['fr', 'FR'], ['dolor', 'Dolor']];
export const SHORT_STAY_TIMEOUT = [
  ['paciente', 'Paciente correcto'], ['procedimiento', 'Procedimiento correcto'], ['sitio', 'Sitio correcto'],
  ['alergias', 'Alergias'], ['riesgo_sangrado', 'Riesgo de sangrado'], ['equipo', 'Disponibilidad de equipo'],
  ['via_venosa', 'Vía venosa permeable'], ['esterilidad', 'Esterilidad de equipo'],
];
export const SHORT_STAY_ANTECEDENTS = [
  ['hipertension', 'Hipertensión'], ['diabetes', 'Diabetes'], ['enfermedad_renal', 'Enfermedad renal'], ['otra', 'Otra'],
  ['tabaquismo', 'Tabaquismo'], ['alcoholismo', 'Alcoholismo'],
];
export const FALL_RISK = [['leve', 'Leve'], ['moderado', 'Moderado'], ['alto', 'Alto']];

export function emptyShortStay() {
  return {
    antecedentes: {
      ...Object.fromEntries(SHORT_STAY_ANTECEDENTS.map(([k]) => [k, false])),
      especifique: '', drogas: '', cirugias_previas: { v: '', detail: '' },
    },
    peso: '', talla: '', barreras: '', ayuno_horas: '', ultima_comida: '', medicamentos_actuales: '', deglucion: '',
    riesgo_caida: '', protesis_dental: '', preparacion_previa: { v: '', detail: '' },
    vitals_phases: Object.fromEntries(SHORT_STAY_PHASES.map(([p]) => [p, Object.fromEntries(SHORT_STAY_VITALS.map(([v]) => [v, '']))])),
    timeout: Object.fromEntries(SHORT_STAY_TIMEOUT.map(([k]) => [k, ''])),
    documento_valida: { consentimiento: false, otro: false, cual: '' },
  };
}
