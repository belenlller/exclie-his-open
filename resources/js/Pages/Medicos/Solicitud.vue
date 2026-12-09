<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Select } from '@/Components/ui/select';
import { Download, CheckCircle2, XCircle, AlertTriangle, Upload } from 'lucide-vue-next';

const props = defineProps({
  solicitud: { type: Object, required: true },
  kindLabel: { type: String, default: '' },
  statusLabel: { type: String, default: '' },
  documentos: { type: Array, default: () => [] },
  faltantes: { type: Array, default: () => [] },
  polizaCubre: { type: Boolean, default: null },
  coberturaMinima: { type: Number, default: 5000000 },
  puedeVerBancarios: { type: Boolean, default: false },
  puedeResolver: { type: Boolean, default: false },
  recibida: { type: String, default: null },
  resuelta: { type: String, default: null },
  tiposDocumento: { type: Array, default: () => [] },
  tiposFaltantes: { type: Array, default: () => [] },
});

const page = usePage();
const puedeAprobar = computed(() => page.props.auth?.caps?.['menu.medicos']?.crear === true);
const puedeRechazar = computed(() => page.props.auth?.caps?.['menu.medicos']?.editar === true);
// Listar, aprobar y rechazar es solo de administración; el servidor lo exige.
// «Agregar un documento» sigue con su capacidad de siempre (`puedeAprobar`).
const esAdmin = computed(() => !!page.props.auth?.can?.es_admin);
const flash = computed(() => page.props.flash?.success);
const errorAprobar = computed(() => page.props.errors?.aprobar);

// Computada: tras aprobar o rechazar, Inertia trae la solicitud nueva en el mismo componente;
// una copia fija dejaba el estado viejo (la etiqueta «Aprobada» salía en ámbar de pendiente).
const s = computed(() => props.solicitud);
const fecha = (v) => (v ? String(v).slice(0, 10) : '—');
const dinero = (v) => (v == null ? '—' : `$${Number(v).toLocaleString('es-MX', { minimumFractionDigits: 2 })}`);

const rechazoAbierto = ref(false);
const motivo = ref('');
const procesando = ref(false);

// Se aprueba con lo que la persona mandó (05-nov). Si falta algo, primero se dice qué y se
// confirma; lo que faltó queda en las notas de la revisión.
const confirmarAbierto = ref(false);
const pedirAprobar = () => {
  if (props.faltantes.length) confirmarAbierto.value = true;
  else aprobar(false);
};
const aprobar = (conFaltantes) => {
  procesando.value = true;
  router.post(`/medicos/solicitudes/${s.value.id}/aprobar`, { con_faltantes: conFaltantes ? 1 : 0 }, {
    preserveScroll: true,
    onSuccess: () => { confirmarAbierto.value = false; },
    onFinish: () => { procesando.value = false; },
  });
};
const rechazar = () => {
  procesando.value = true;
  router.post(`/medicos/solicitudes/${s.value.id}/rechazar`, { review_notes: motivo.value }, {
    preserveScroll: true,
    onSuccess: () => { rechazoAbierto.value = false; },
    onFinish: () => { procesando.value = false; },
  });
};

// ── Agregar un documento que la persona no subió (05-nov) ─────────────────────
// Sin la fotografía (u otro mínimo) no se aprueba, y sin aprobar no hay cuenta: la persona
// se lo manda a la clínica y aquí se agrega. Solo agrega; lo que subió la persona no se toca.
const maxTexto = computed(() => page.props.subidas?.maxTexto || '1 GB');
const nuevo = ref({ type: props.tiposFaltantes[0] || props.tiposDocumento[0]?.value || '', side: 'frente' });
const archivoNuevo = ref(null);
const inputArchivo = ref(null);
const subiendo = ref(false);
const avance = ref(0);
const errorDoc = computed(() => page.props.errors?.file || page.props.errors?.type || page.props.errors?.side);
const pideLado = computed(() => props.tiposDocumento.find((t) => t.value === nuevo.value.type)?.ambosLados === true);
const etiquetaTipo = (t) => (props.tiposFaltantes.includes(t.value) ? `${t.label} (falta)` : t.label);

const elegirArchivoNuevo = (e) => { archivoNuevo.value = e.target.files?.[0] ?? null; };
const subirDocumento = () => {
  if (!archivoNuevo.value || !nuevo.value.type) return;
  subiendo.value = true;
  avance.value = 0;
  router.post(`/medicos/solicitudes/${s.value.id}/documentos`, {
    type: nuevo.value.type,
    side: pideLado.value ? nuevo.value.side : null,
    file: archivoNuevo.value,
  }, {
    forceFormData: true,
    preserveScroll: true,
    onProgress: (e) => { avance.value = Math.round(e?.percentage ?? 0); },
    onSuccess: () => {
      archivoNuevo.value = null;
      if (inputArchivo.value) inputArchivo.value.value = '';
      nuevo.value = { type: props.tiposFaltantes[0] || props.tiposDocumento[0]?.value || '', side: 'frente' };
    },
    onFinish: () => { subiendo.value = false; },
  });
};

const bloques = computed(() => [
  { titulo: 'Personales', filas: [
    ['Nombre', s.value.name], ['Correo', s.value.email], ['Teléfono', s.value.phone],
    ['Fecha de nacimiento', fecha(s.value.birth_date)], ['Domicilio', s.value.address],
    ...(props.puedeVerBancarios ? [['CURP', s.value.curp], ['RFC', s.value.rfc]] : []),
  ] },
  { titulo: 'Profesionales', filas: [
    ['Especialidad', s.value.specialty], ['Universidad', s.value.university],
    ['Cédula federal profesional', s.value.cedula_federal], ['Cédula estatal profesional', s.value.cedula_estatal],
    ['Cédula federal de especialidad', s.value.cedula_especialidad_federal], ['Cédula estatal de especialidad', s.value.cedula_especialidad_estatal],
    ['Consejo', s.value.council], ['Certificado del consejo', `${fecha(s.value.council_certified_on)} → ${fecha(s.value.council_expires_on)}`],
    ['Re-certificación', `${fecha(s.value.recertified_on)} → ${fecha(s.value.recert_expires_on)}`],
  ] },
  { titulo: 'Póliza de responsabilidad civil', filas: [
    ['Aseguradora', s.value.insurance_company], ['Póliza', s.value.insurance_policy],
    ['Cobertura', dinero(s.value.insurance_coverage)], ['Vigente hasta', fecha(s.value.insurance_expires_on)],
  ] },
  ...(props.puedeVerBancarios ? [{ titulo: 'Bancarios', filas: [
    ['Banco', s.value.bank_name], ['CLABE', s.value.bank_clabe], ['Cuenta', s.value.bank_account], ['Titular', s.value.bank_holder],
  ] }] : []),
]);
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div v-if="flash" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ flash }}</div>
      <div v-if="errorAprobar" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> {{ errorAprobar }}
      </div>

      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Button v-if="esAdmin" variant="ghost" size="sm" @click="router.get('/medicos/solicitudes')">← Solicitudes</Button>
          <h1 class="mt-1 text-xl font-semibold text-foreground">
            #{{ s.id }} · {{ s.name }}
            <Badge class="ml-2" tone="neutral">{{ kindLabel }}</Badge>
            <Badge class="ml-1" :tone="{ pendiente: 'amber', aprobada: 'emerald', rechazada: 'rose' }[s.status] || 'neutral'">{{ statusLabel }}</Badge>
          </h1>
          <p class="text-xs text-muted-foreground">Recibida {{ recibida || '—' }}</p>
        </div>
        <div v-if="puedeResolver && esAdmin" class="flex gap-2">
          <Button v-if="puedeRechazar" variant="destructive" :disabled="procesando" @click="rechazoAbierto = true">
            <XCircle class="h-4 w-4" /> Rechazar
          </Button>
          <Button v-if="puedeAprobar" :disabled="procesando" @click="pedirAprobar">
            <CheckCircle2 class="h-4 w-4" /> Aprobar
          </Button>
        </div>
      </div>

      <!-- Lo que falta para poder aprobar, dicho antes del clic. -->
      <div v-if="puedeResolver && faltantes.length" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        <strong>Falta:</strong> {{ faltantes.join(' · ') }}.
        <span v-if="puedeAprobar && esAdmin" class="block text-amber-800">
          Se puede aprobar así, con lo que mandó: queda anotado lo que faltó y se sube después en su ficha.
          Si ya te lo mandó por otro medio, súbelo abajo, en «Agregar un documento».
        </span>
      </div>
      <div v-if="polizaCubre === false" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        La póliza declarada ({{ dinero(s.insurance_coverage) }}) está por debajo de la cobertura mínima
        ({{ dinero(coberturaMinima) }}). No impide aprobar, pero conviene pedir la actualizada.
      </div>
      <div v-if="s.status !== 'pendiente'" class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm">
        Resuelta por <strong>{{ s.reviewer?.name || '—' }}</strong> el {{ resuelta || '—' }}.
        <span v-if="s.review_notes" class="block text-muted-foreground">Notas: {{ s.review_notes }}</span>
        <!-- /medicos/{id} es el JSON de la ficha, no una pantalla: el enlace abre la ficha dentro de Médicos. -->
        <span v-if="s.doctor" class="block">Expediente:
          <a :href="`/medicos?abrir=${s.doctor.id}&pestana=documentos`" class="font-medium text-primary underline"
             @click.prevent="router.get('/medicos', { abrir: s.doctor.id, pestana: 'documentos' })">{{ s.doctor.name }}</a>
          <span class="text-muted-foreground"> · sus documentos ya están en la pestaña «Documentos» de su ficha.</span>
        </span>
        <span v-if="s.nurse" class="block">Ficha: <strong>{{ s.nurse.name }}</strong> en Catálogos › Enfermería.
          <span class="text-muted-foreground">Sus documentos se consultan aquí, en esta solicitud; también desde el botón «Documentos» de su renglón en el catálogo.</span>
        </span>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <Card v-for="b in bloques" :key="b.titulo">
          <CardContent class="p-4">
            <h2 class="mb-3 text-sm font-semibold text-foreground">{{ b.titulo }}</h2>
            <dl class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)] gap-x-3 gap-y-1.5 text-sm">
              <template v-for="[k, v] in b.filas" :key="k">
                <dt class="text-muted-foreground">{{ k }}</dt>
                <dd class="text-foreground">{{ v || '—' }}</dd>
              </template>
            </dl>
          </CardContent>
        </Card>

        <Card class="lg:col-span-2">
          <CardContent class="p-4">
            <h2 class="mb-3 text-sm font-semibold text-foreground">Documentos ({{ documentos.length }})</h2>
            <div v-if="documentos.length" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
              <a v-for="d in documentos" :key="d.id" :href="`/medicos/solicitudes/${s.id}/documentos/${d.id}`"
                 class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm hover:bg-muted/40">
                <span>
                  <span class="block text-foreground">{{ d.type_label }}<span v-if="d.side" class="text-muted-foreground"> · {{ d.side }}</span></span>
                  <span class="block text-[11px] text-muted-foreground">{{ d.original_name }} · {{ d.size_kb }} KB</span>
                </span>
                <Download class="h-4 w-4 shrink-0 text-muted-foreground" />
              </a>
            </div>
            <p v-else class="text-sm italic text-muted-foreground">Sin documentos adjuntos.</p>
          </CardContent>
        </Card>

        <Card v-if="puedeResolver && puedeAprobar && tiposDocumento.length" class="lg:col-span-2">
          <CardContent class="space-y-3 p-4">
            <div>
              <h2 class="text-sm font-semibold text-foreground">Agregar un documento</h2>
              <p class="text-xs text-muted-foreground">
                Para lo que la persona no subió y le mandó a la clínica (por ejemplo, su fotografía). Queda anotado
                que lo agregó la clínica; lo que ella subió no se cambia. PDF, Word o imagen, hasta {{ maxTexto }}.
              </p>
            </div>
            <div class="grid gap-3 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,0.6fr)_minmax(0,1.4fr)_auto] sm:items-end">
              <div class="space-y-1.5">
                <Label>Documento</Label>
                <Select v-model="nuevo.type">
                  <option v-for="t in tiposDocumento" :key="t.value" :value="t.value">{{ etiquetaTipo(t) }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Lado</Label>
                <Select v-if="pideLado" v-model="nuevo.side">
                  <option value="frente">Frente</option>
                  <option value="reverso">Reverso</option>
                </Select>
                <p v-else class="flex h-9 items-center text-sm text-muted-foreground">No aplica</p>
              </div>
              <div class="space-y-1.5">
                <Label>Archivo</Label>
                <input
                  ref="inputArchivo" type="file" accept=".pdf,.doc,.docx,image/jpeg,image/png,image/webp"
                  class="block w-full text-sm text-muted-foreground" @change="elegirArchivoNuevo"
                />
              </div>
              <Button :disabled="subiendo || !archivoNuevo || !nuevo.type" @click="subirDocumento">
                <Upload class="h-4 w-4" /> {{ subiendo ? `Subiendo ${avance}%…` : 'Subir' }}
              </Button>
            </div>
            <p v-if="errorDoc" class="text-sm text-rose-700">{{ errorDoc }}</p>
          </CardContent>
        </Card>
      </div>
    </div>

    <Dialog v-model:open="confirmarAbierto" title="Aprobar con lo que mandó">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Aprobar a {{ s.name }} con lo que mandó</h2>
        <p class="text-sm text-muted-foreground">
          Falta: <strong class="text-foreground">{{ faltantes.join(' · ') }}</strong>.
        </p>
        <p class="text-sm text-muted-foreground">
          Al aprobar entra a los catálogos y se le crea su cuenta para usar la plataforma. Lo que faltó queda
          anotado en la revisión y se sube después en su ficha (Médicos › Documentos).
        </p>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="confirmarAbierto = false">Cancelar</Button>
          <Button :disabled="procesando" @click="aprobar(true)">
            <CheckCircle2 class="h-4 w-4" /> Aprobar con lo que mandó
          </Button>
        </div>
      </div>
    </Dialog>

    <Dialog v-model:open="rechazoAbierto" title="Rechazar solicitud">
      <div class="space-y-4 p-5">
        <h2 class="text-base font-semibold text-foreground">Rechazar la solicitud de {{ s.name }}</h2>
        <p class="text-sm text-muted-foreground">La persona tiene derecho a saber por qué. El motivo queda escrito.</p>
        <div class="space-y-1.5">
          <Label>Motivo *</Label>
          <Textarea v-model="motivo" rows="3" maxlength="1000" placeholder="Qué falta o qué no procede." />
        </div>
        <div class="flex justify-end gap-2">
          <Button variant="ghost" @click="rechazoAbierto = false">Cancelar</Button>
          <Button variant="destructive" :disabled="procesando || motivo.trim().length < 5" @click="rechazar">Rechazar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
