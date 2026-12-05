<script setup>
import { ref } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import {
  Settings as SettingsIcon, UserCog, Globe, SlidersHorizontal,
  Mail, KeyRound, ShieldCheck, CheckCircle2, AlertCircle, Network,
  ClipboardList, Stethoscope, Building2, Scissors, FileSignature, Boxes, Bot,
  Users, ShieldHalf, Search, Pencil, Plus, Trash2, Save, Fingerprint, ReceiptText,
  Printer, ArrowUp, ArrowDown, X,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Dialog } from '@/Components/ui/dialog';
import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { cn } from '@/lib/utils';

const page = usePage();
const props = defineProps({
  profile: { type: Object, default: () => ({}) },
  region: { type: Object, default: () => ({}) },
  system: { type: Object, default: () => ({}) },
  procedures: { type: Object, default: () => ({}) },
  patientFile: { type: Object, default: () => ({ catalog: [], selected: [] }) },
  company: { type: Object, default: () => ({}) },
  // F2 · IVA por concepto ({ values, labels, rates }).
  iva: { type: Object, default: () => ({ values: {}, labels: {}, rates: [] }) },
  // Membrete YA RESUELTO por el servidor (App\Support\ClinicIdentity): la vista previa
  // muestra lo que se imprime, no lo que está capturado en los campos de arriba.
  letterhead: { type: Object, default: () => ({ name: '', address_lines: [] }) },
  // Identidad fiscal (emisor madre) — solo lectura aquí.
  fiscal: { type: Object, default: null },
  companyDocuments: { type: Array, default: () => [] },
  companyDocumentTypes: { type: Array, default: () => [] },
  isAdmin: { type: Boolean, default: false },
  users: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
  viewGroups: { type: Array, default: () => [] },
  roleViewSettings: { type: Object, default: () => ({}) },
  userViewOverrides: { type: Object, default: () => ({}) },
  roleBaselines: { type: Object, default: () => ({}) },
  complianceItems: { type: Array, default: () => [] },
});

// Quien no es administrador aterriza en «Mi cuenta»: es la única pestaña suya, y antes
// caía en «Empresa», que sólo podía mirar.
const activeTab = ref(props.isAdmin ? 'empresa' : 'cuenta');

// ---- Cumplimiento COFEPRIS ----
const complianceModal = ref(false);
const complianceForm = ref({ category: 'Licencias', name: '', doc_ref: '', expires_at: '', status: 'pendiente', notes: '' });
const complianceCount = computed(() => {
  const c = { vigente: 0, pendiente: 0, vencido: 0 };
  (props.complianceItems || []).forEach((i) => { c[i.status] = (c[i.status] || 0) + 1; });
  return c;
});
const saveCompliance = (close) => {
  router.post('/configuracion/cumplimiento', complianceForm.value, { preserveScroll: true, onSuccess: () => { complianceForm.value = { category: 'Licencias', name: '', doc_ref: '', expires_at: '', status: 'pendiente', notes: '' }; close(); } });
};
const updateCompliance = (item, status) => {
  router.post(`/configuracion/cumplimiento/${item.id}`, { status, doc_ref: item.doc_ref, expires_at: item.expires_at, notes: item.notes }, { preserveScroll: true });
};
const deleteCompliance = (item) => {
  if (!confirm(`¿Eliminar "${item.name}"?`)) return;
  router.delete(`/configuracion/cumplimiento/${item.id}`, { preserveScroll: true });
};

// ---- Tarjeta Usuario ----
const profileForm = useForm({ email: props.profile.email });
const passwordForm = useForm({ current_password: '', password: '', password_confirmation: '' });

const saveProfile = () => profileForm.put('/configuracion/perfil', { preserveScroll: true });
const savePassword = () =>
  passwordForm.put('/configuracion/contrasena', {
    preserveScroll: true,
    onSuccess: () => passwordForm.reset(),
  });

// ---- Tarjeta Región ----
const regionForm = useForm({
  country: props.region.country ?? 'MX',
  language: props.region.language ?? 'es',
});
const COUNTRIES = [
  { code: 'MX', name: 'México' },
  { code: 'US', name: 'Estados Unidos' },
  { code: 'CO', name: 'Colombia' },
  { code: 'AR', name: 'Argentina' },
  { code: 'ES', name: 'España' },
];
const LANGUAGES = [
  { code: 'es', name: 'Español' },
  { code: 'en', name: 'English' },
];
const saveRegion = () => regionForm.put('/configuracion/region', { preserveScroll: true });

// ---- Tarjeta Configuración del Sistema ----
const worklistEnabled = ref(props.system.worklist_enabled ?? true);
const quirofanoEnabled = ref(props.system.quirofano_enabled ?? false);
const expedienteQxEnabled = ref(props.system.expediente_qx_enabled ?? false);
const inventarioAvanzadoEnabled = ref(props.system.inventario_avanzado_enabled ?? false);
const residenteIaEnabled = ref(props.system.residente_ia_enabled ?? false);
const personalEnabled = ref(props.system.personal_enabled ?? false);
const systemForm = useForm({
  worklist_enabled: worklistEnabled.value,
  quirofano_enabled: quirofanoEnabled.value,
  expediente_qx_enabled: expedienteQxEnabled.value,
  inventario_avanzado_enabled: inventarioAvanzadoEnabled.value,
  residente_ia_enabled: residenteIaEnabled.value,
  personal_enabled: personalEnabled.value,
});

function submitSystem(onError) {
  systemForm.worklist_enabled = worklistEnabled.value;
  systemForm.quirofano_enabled = quirofanoEnabled.value;
  systemForm.expediente_qx_enabled = expedienteQxEnabled.value;
  systemForm.inventario_avanzado_enabled = inventarioAvanzadoEnabled.value;
  systemForm.residente_ia_enabled = residenteIaEnabled.value;
  systemForm.personal_enabled = personalEnabled.value;
  systemForm.put('/configuracion/sistema', { preserveScroll: true, onError });
}
function togglePersonal() {
  personalEnabled.value = !personalEnabled.value;
  submitSystem(() => { personalEnabled.value = !personalEnabled.value; });
}
function toggleResidenteIa() {
  residenteIaEnabled.value = !residenteIaEnabled.value;
  submitSystem(() => { residenteIaEnabled.value = !residenteIaEnabled.value; });
}
function toggleWorklist() {
  worklistEnabled.value = !worklistEnabled.value;
  submitSystem(() => { worklistEnabled.value = !worklistEnabled.value; });
}
function toggleQuirofano() {
  quirofanoEnabled.value = !quirofanoEnabled.value;
  submitSystem(() => { quirofanoEnabled.value = !quirofanoEnabled.value; });
}
function toggleExpedienteQx() {
  expedienteQxEnabled.value = !expedienteQxEnabled.value;
  submitSystem(() => { expedienteQxEnabled.value = !expedienteQxEnabled.value; });
}
function toggleInventarioAvanzado() {
  inventarioAvanzadoEnabled.value = !inventarioAvanzadoEnabled.value;
  submitSystem(() => { inventarioAvanzadoEnabled.value = !inventarioAvanzadoEnabled.value; });
}

// ---- Tarjeta App Procedimientos (perfil de tabs: Radiología / Hospitalario) ----
const procRadiologia = ref(props.procedures.proc_radiologia ?? true);
const procHospitalario = ref(props.procedures.proc_hospitalario ?? false);
const procForm = useForm({ proc_radiologia: procRadiologia.value, proc_hospitalario: procHospitalario.value });

function saveProcedures(revert) {
  procForm.proc_radiologia = procRadiologia.value;
  procForm.proc_hospitalario = procHospitalario.value;
  procForm.put('/configuracion/procedimientos', { preserveScroll: true, onError: revert });
}
function toggleProcRadiologia() {
  procRadiologia.value = !procRadiologia.value;
  saveProcedures(() => { procRadiologia.value = !procRadiologia.value; });
}
function toggleProcHospitalario() {
  procHospitalario.value = !procHospitalario.value;
  saveProcedures(() => { procHospitalario.value = !procHospitalario.value; });
}

// ---- «Imprimir ficha» (21-oct-2026): impresos que firma el paciente, en orden ----
// La elige la clínica. Vacía = el botón de Procedimientos queda deshabilitado.
const fileLabels = Object.fromEntries((props.patientFile.catalog || []).map((d) => [d.slug, d.label]));
const fileForm = useForm({ impresos: [...(props.patientFile.selected || [])] });
const fileAvailable = computed(() => (props.patientFile.catalog || []).filter((d) => !fileForm.impresos.includes(d.slug)));
const fileToAdd = ref('');
function addFileDoc() {
  if (fileToAdd.value && !fileForm.impresos.includes(fileToAdd.value)) fileForm.impresos.push(fileToAdd.value);
  fileToAdd.value = '';
}
function moveFileDoc(i, delta) {
  const j = i + delta;
  if (j < 0 || j >= fileForm.impresos.length) return;
  const list = fileForm.impresos;
  [list[i], list[j]] = [list[j], list[i]];
}
function removeFileDoc(i) { fileForm.impresos.splice(i, 1); }
function savePatientFile() { fileForm.put('/configuracion/ficha-paciente', { preserveScroll: true }); }

// ---- Empresa (identidad COMERCIAL: el membrete de todos los impresos) ----
// El domicilio se captura por PARTES: en papel se lee por renglones, y el interior
// («local 1») escrito en un campo libre se perdía al armar el membrete.
const companyForm = useForm({
  name: props.company.name ?? '',
  rfc: props.company.rfc ?? '',
  address_ref: props.company.address_ref ?? '',
  // Migración suave: si esta instalación solo tenía el domicilio libre viejo, se
  // precarga ahí para que el admin lo confirme en vez de teclearlo de nuevo.
  street: props.company.street || props.company.address || '',
  colonia: props.company.colonia ?? '',
  zip: props.company.zip ?? '',
  city: props.company.city ?? '',
  state: props.company.state ?? '',
  phone: props.company.phone ?? '',
  email: props.company.email ?? '',
  license: props.company.license ?? '',
  billing_from_email: props.company.billing_from_email ?? '',
  logo: null,
});
const saveCompany = () => companyForm.post('/configuracion/empresa', { preserveScroll: true, forceFormData: true });

// ---- F2 · IVA por concepto: lo define el contador; solo se captura aquí ----
const ivaForm = useForm({ ...(props.iva?.values || {}) });
const saveIva = () => ivaForm.put('/configuracion/iva', { preserveScroll: true });

// ---- Documentos de la empresa (CSF, cuenta bancaria, licencias, permisos) ----
const docForm = useForm({ type: 'csf', name: '', file: null, issued_on: '', expires_on: '', notes: '' });
function saveDocument() {
  docForm.post('/configuracion/documentos', {
    preserveScroll: true,
    forceFormData: true,
    onSuccess: () => docForm.reset(),
  });
}
function deleteDocument(d) {
  if (!window.confirm(`¿Eliminar «${d.name}»? El archivo se borra del servidor.`)) return;
  router.delete(`/configuracion/documentos/${d.id}`, { preserveScroll: true });
}

// ---- Usuarios y permisos ----
const userSearch = ref('');
const filteredUsers = computed(() => {
  const q = userSearch.value.toLowerCase();
  if (!q) return props.users;
  return props.users.filter((u) => u.name.toLowerCase().includes(q) || (u.email ?? '').toLowerCase().includes(q));
});
const roleLabel = (val) => props.roles.find((r) => r.value === val)?.label ?? val;

// -- Modal de usuario (alta/edición) --
const userModal = ref(false);
const userForm = useForm({
  id: null, name: '', email: '', password: '', role: 8, branch_id: null,
  show_kpis: false, active: true, professional_id: '',
});
function openUserModal(u = null) {
  if (u) {
    userForm.id = u.id; userForm.name = u.name; userForm.email = u.email; userForm.password = '';
    userForm.role = u.role; userForm.branch_id = u.branch_id; userForm.show_kpis = u.show_kpis;
    userForm.active = u.active; userForm.professional_id = u.professional_id ?? '';
  } else {
    userForm.reset(); userForm.role = 8; userForm.active = true;
  }
  userModal.value = true;
}
const saveUser = () => userForm.post('/configuracion/usuarios', { preserveScroll: true, onSuccess: () => { userModal.value = false; } });

// -- Enlace para nueva contraseña (28-oct-2026) --
// Sin correo saliente en producción, el administrador genera el enlace y se lo hace llegar a
// la persona. Se muestra una sola vez; se puede copiar o abrir un correo ya redactado.
const enlace = ref(null);
const enlaceError = ref('');
const enlaceCopiado = ref(false);
async function pedirEnlace(u) {
  enlaceError.value = ''; enlaceCopiado.value = false; enlace.value = { name: u.name, email: u.email, cargando: true };
  const xsrf = decodeURIComponent((document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/) || [])[1] || '');
  try {
    const r = await fetch(`/configuracion/usuarios/${u.id}/enlace-contrasena`, {
      method: 'POST', credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) { enlaceError.value = data.message || 'No se pudo generar el enlace.'; enlace.value = { ...enlace.value, cargando: false }; return; }
    enlace.value = { ...data, cargando: false };
  } catch {
    enlaceError.value = 'Error de red al generar el enlace.'; enlace.value = { ...enlace.value, cargando: false };
  }
}
async function copiarEnlace() {
  try { await navigator.clipboard.writeText(enlace.value.url); enlaceCopiado.value = true; } catch { enlaceCopiado.value = false; }
}
const correoEnlace = computed(() => {
  const e = enlace.value;
  if (!e?.url) return '';
  const clinica = page.props.settings?.clinic_name || page.props.brand?.product || '';
  const sistema = clinica ? `el sistema de ${clinica}` : 'el sistema';
  const cuerpo = `Hola ${e.name}:\n\nPara entrar a ${sistema}, abre este enlace y escribe tu contraseña nueva (si quieres, puede ser la misma de antes):\n\n${e.url}\n\nEl enlace sirve una sola vez y vence el ${e.vence}. Después entras en ${window.location.origin} con tu correo ${e.email}.`;
  return `mailto:${e.email}?subject=${encodeURIComponent(clinica ? `Acceso al sistema ${clinica}` : 'Acceso al sistema')}&body=${encodeURIComponent(cuerpo)}`;
});

const CAP_LABEL = { ver: 'Ver', crear: 'Crear', editar: 'Editar', eliminar: 'Eliminar' };
const capShort = (c) => ({ ver: 'Ver', crear: 'Crear', editar: 'Editar', eliminar: 'Elim.' }[c] ?? c);
const ck = (view, cap) => `${view}|${cap}`;

// Sub-pestaña de la zona Usuarios y permisos (Usuarios / Roles).
const permTab = ref('lista');

// -- Editor de permisos por usuario (modal; 3 estados por capacidad) --
const permUser = ref(null);
const permModal = ref(false);
const permState = reactive({});
const permSearch = ref('');
function openPermissions(u) {
  permUser.value = u;
  permSearch.value = '';
  const ov = props.userViewOverrides[u.id] ?? {};
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((cap) => {
    const k = ck(v.key, cap);
    permState[k] = Object.prototype.hasOwnProperty.call(ov, k) ? (ov[k] ? 'on' : 'off') : 'inherit';
  })));
  permModal.value = true;
}
function savePermissions() {
  router.put(`/configuracion/usuarios/${permUser.value.id}/permisos`, { overrides: { ...permState } }, {
    preserveScroll: true, onSuccess: () => { permModal.value = false; },
  });
}
// Lo que HEREDA el usuario por su rol (plantilla del rol ?? línea base del rol), por capacidad.
function inheritedFor(roleVal, view, cap) {
  const k = ck(view, cap);
  const tpl = props.roleViewSettings[roleVal] ?? {};
  if (Object.prototype.hasOwnProperty.call(tpl, k)) return !!tpl[k];
  return !!(props.roleBaselines[roleVal]?.[k]);
}
// Valor efectivo (✓/✕) de una capacidad de la vista para el usuario seleccionado.
function effectiveCap(v, cap) {
  const st = permState[ck(v.key, cap)];
  let on = st === 'on' ? true : st === 'off' ? false : inheritedFor(permUser.value.role, v.key, cap);
  if (v.sensitive && !props.roleBaselines[permUser.value.role]?.[ck(v.key, 'ver')]) on = false; // no escala
  if (cap !== 'ver') {
    const verOn = (permState[ck(v.key, 'ver')] === 'on') || (permState[ck(v.key, 'ver')] !== 'off' && inheritedFor(permUser.value.role, v.key, 'ver'));
    on = on && verOn; // no puede crear/editar/eliminar lo que no ve
  }
  return on;
}
function bulkPerm(state, onlyGroup = null) {
  props.viewGroups.forEach((g) => {
    if (onlyGroup && g.group !== onlyGroup) return;
    g.views.forEach((v) => v.caps.forEach((cap) => { permState[ck(v.key, cap)] = state; }));
  });
}
function copyFromRole(roleVal) {
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((cap) => {
    permState[ck(v.key, cap)] = inheritedFor(roleVal, v.key, cap) ? 'on' : 'off';
  })));
}
const copyRole = ref(props.roles[0]?.value ?? 1);
const filteredGroups = computed(() => {
  const q = permSearch.value.toLowerCase();
  if (!q) return props.viewGroups;
  return props.viewGroups
    .map((g) => ({ ...g, views: g.views.filter((v) => v.label.toLowerCase().includes(q)) }))
    .filter((g) => g.views.length);
});

// Presets de App Procedimientos para plantillas por rol (afectan la capacidad 'ver').
const PROC_RADIOLOGIA = ['proc.interpretacion', 'proc.residente', 'proc.imagenes', 'proc.materiales', 'proc.solicitud', 'proc.anestesia'];
function applyProcPreset(preset) {
  props.viewGroups.forEach((g) => {
    if (g.group !== 'Procedimientos') return;
    g.views.forEach((v) => {
      tplState[ck(v.key, 'ver')] = preset === 'hospitalario' ? 'on' : (PROC_RADIOLOGIA.includes(v.key) ? 'on' : 'off');
    });
  });
}
function bulkTpl(state, onlyGroup = null) {
  props.viewGroups.forEach((g) => {
    if (onlyGroup && g.group !== onlyGroup) return;
    g.views.forEach((v) => v.caps.forEach((cap) => { tplState[ck(v.key, cap)] = state; }));
  });
}

// -- Editor de plantilla por rol (3 estados por capacidad: default/on/off) --
const tplRole = ref(props.roles[0]?.value ?? 1);
const tplState = reactive({});
function loadRoleTemplate() {
  const rs = props.roleViewSettings[tplRole.value] ?? {};
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((cap) => {
    const k = ck(v.key, cap);
    tplState[k] = Object.prototype.hasOwnProperty.call(rs, k) ? (rs[k] ? 'on' : 'off') : 'default';
  })));
}
function saveRoleTemplate() {
  router.put('/configuracion/roles/permisos', { role: tplRole.value, settings: { ...tplState } }, { preserveScroll: true });
}
if (props.isAdmin) loadRoleTemplate();
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-6">
      <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
        <SettingsIcon class="h-[18px] w-[18px] text-primary" /> Configuración
      </h2>

      <!-- Flash de éxito -->
      <div
        v-if="page.props.flash?.success"
        class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      >
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash.success }}
      </div>

      <Tabs v-model="activeTab">
        <div class="overflow-x-auto [&::-webkit-scrollbar]:hidden" style="scrollbar-width:none">
          <TabsList class="w-max flex-nowrap">
            <!-- Empresa, Región y Módulos son de administración: sus escrituras ya exigían
                 admin, pero se le enseñaban a todo el mundo en modo mirar-y-no-tocar.
                 «Mi cuenta» se queda para TODOS: es donde uno cambia su propia contraseña. -->
            <TabsTrigger v-if="isAdmin" value="empresa"><Building2 class="h-4 w-4" /> Empresa</TabsTrigger>
            <TabsTrigger value="cuenta"><UserCog class="h-4 w-4" /> Mi cuenta</TabsTrigger>
            <TabsTrigger v-if="isAdmin" value="region"><Globe class="h-4 w-4" /> Región</TabsTrigger>
            <TabsTrigger v-if="isAdmin" value="sistema"><SlidersHorizontal class="h-4 w-4" /> Módulos del sistema</TabsTrigger>
            <TabsTrigger v-if="isAdmin" value="usuarios"><Users class="h-4 w-4" /> Usuarios y permisos</TabsTrigger>
            <TabsTrigger v-if="isAdmin" value="cumplimiento"><ShieldCheck class="h-4 w-4" /> Cumplimiento</TabsTrigger>
          </TabsList>
        </div>

        <!-- ===== Empresa ===== -->
        <TabsContent value="empresa">
          <Card class="cr-rise">
            <CardHeader><CardTitle class="flex items-center gap-2"><Building2 class="h-[18px] w-[18px] text-primary" /> Datos de la empresa</CardTitle></CardHeader>
            <CardContent class="space-y-4">
              <p v-if="!isAdmin" class="text-xs text-muted-foreground">Solo un administrador puede editar estos datos.</p>
              <div class="flex items-center gap-4">
                <div class="flex h-16 w-16 items-center justify-center overflow-hidden rounded-md border border-border bg-muted/40">
                  <img v-if="company.logo_url" :src="company.logo_url" alt="logo" class="h-full w-full object-contain" />
                  <Building2 v-else class="h-6 w-6 text-muted-foreground" />
                </div>
                <div class="space-y-1">
                  <Label>Logo</Label>
                  <label v-if="isAdmin" class="inline-flex cursor-pointer items-center gap-2 rounded-md border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground transition-colors hover:bg-muted">
                    <FileSignature class="h-3.5 w-3.5" /> Elegir imagen…
                    <input type="file" accept="image/*" class="hidden" @change="companyForm.logo = $event.target.files[0]" />
                  </label>
                  <p class="text-[11px] text-muted-foreground">{{ companyForm.logo ? companyForm.logo.name : 'PNG/JPG, máx 2 MB' }}</p>
                </div>
              </div>
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5"><Label>Nombre comercial</Label><Input v-model="companyForm.name" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>RFC</Label><Input v-model="companyForm.rfc" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5 sm:col-span-2"><Label>Referencia (plaza, edificio)</Label><Input v-model="companyForm.address_ref" :disabled="!isAdmin" placeholder="ej. Plaza Comercial…" /></div>
                <div class="space-y-1.5 sm:col-span-2"><Label>Calle, número e interior</Label><Input v-model="companyForm.street" :disabled="!isAdmin" placeholder="ej. Av. … #100, local 5" /></div>
                <div class="space-y-1.5"><Label>Colonia</Label><Input v-model="companyForm.colonia" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>C.P.</Label><Input v-model="companyForm.zip" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Ciudad</Label><Input v-model="companyForm.city" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Estado</Label><Input v-model="companyForm.state" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="companyForm.phone" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Correo</Label><Input v-model="companyForm.email" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Licencia sanitaria COFEPRIS</Label><Input v-model="companyForm.license" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5">
                  <Label>Correo de salida de facturación</Label>
                  <Input v-model="companyForm.billing_from_email" :disabled="!isAdmin" placeholder="facturacion@…" />
                </div>
              </div>
              <!--
                Vista previa del MEMBRETE tal como lo resuelve el servidor. Existe porque el
                defecto que originó esta pantalla fue justo ese: se editaban datos que ningún
                impreso leía. Aquí se ve lo que se va a imprimir, no lo que uno cree.
              -->
              <div class="rounded-md border border-border bg-muted/30 p-3">
                <div class="mb-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Así sale en los impresos</div>
                <div class="text-sm font-semibold text-foreground">{{ letterhead.name || '— sin nombre —' }}</div>
                <div v-for="(line, i) in letterhead.address_lines" :key="i" class="text-xs text-muted-foreground">{{ line }}</div>
                <div v-if="letterhead.phone || letterhead.email" class="text-xs text-muted-foreground">
                  {{ [letterhead.phone ? 'Tel. ' + letterhead.phone : null, letterhead.email].filter(Boolean).join(' · ') }}
                </div>
                <div v-if="letterhead.license" class="text-xs font-medium text-foreground">COFEPRIS Licencia Sanitaria No. {{ letterhead.license }}</div>
              </div>
              <Button v-if="isAdmin" :disabled="companyForm.processing" @click="saveCompany"><Building2 class="h-4 w-4" /> Guardar empresa</Button>
            </CardContent>
          </Card>

          <!-- Datos de facturación: la identidad FISCAL, que puede diferir de la comercial. -->
          <Card v-if="fiscal" class="cr-rise mt-4">
            <CardHeader><CardTitle class="flex items-center gap-2"><ReceiptText class="h-[18px] w-[18px] text-primary" /> Datos de facturación</CardTitle></CardHeader>
            <CardContent class="space-y-3">
              <p class="text-xs text-muted-foreground">
                Es la persona moral que timbra el CFDI y puede tener nombre y domicilio distintos
                a los comerciales. Se edita en <span class="font-medium">Config. Facturación</span>, donde además se sube el CSD.
              </p>
              <div class="grid gap-3 text-sm sm:grid-cols-2">
                <div><div class="text-[11px] uppercase tracking-wide text-muted-foreground">Razón social</div><div>{{ fiscal.razon_social || fiscal.name || '—' }}</div></div>
                <div><div class="text-[11px] uppercase tracking-wide text-muted-foreground">RFC</div><div class="font-mono">{{ fiscal.rfc || '—' }}</div></div>
                <div><div class="text-[11px] uppercase tracking-wide text-muted-foreground">Régimen fiscal</div><div>{{ fiscal.regimen_fiscal || '—' }}</div></div>
                <div><div class="text-[11px] uppercase tracking-wide text-muted-foreground">C.P. fiscal</div><div>{{ fiscal.codigo_postal || '—' }}</div></div>
                <div class="sm:col-span-2"><div class="text-[11px] uppercase tracking-wide text-muted-foreground">Domicilio fiscal</div><div>{{ fiscal.domicilio || '—' }}</div></div>
              </div>
              <p v-if="!fiscal.has_csd" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                <strong>Sin CSD.</strong> No se ha cargado el Certificado de Sello Digital (.cer/.key): sin él no se puede timbrar.
                Se sube en Config. Facturación cuando lo entregue el contador.
              </p>
            </CardContent>
          </Card>

          <!-- F2 · IVA POR CONCEPTO. Cambiarlo afecta lo que se cargue o cobre DESPUÉS: la cuenta
               ya cargada guarda su tasa y los cobros hechos no se tocan. -->
          <Card v-if="isAdmin" class="cr-rise mt-4">
            <CardHeader><CardTitle class="flex items-center gap-2"><ReceiptText class="h-[18px] w-[18px] text-primary" /> IVA por concepto</CardTitle></CardHeader>
            <CardContent class="space-y-3">
              <p class="text-xs text-muted-foreground">
                <strong>Lo define su contador.</strong> Se aplica en caja, cotizaciones, estado de cuenta y CFDI.
                Los cargos hospitalarios llevan su propia tasa en el catálogo. Tasa 0 % no es «exento»: en el CFDI sale como tasa 0.
              </p>
              <div class="grid gap-3 sm:grid-cols-2">
                <div v-for="(label, key) in iva.labels" :key="key" class="space-y-1.5">
                  <Label :for="`iva-${key}`">{{ label }}</Label>
                  <Select :id="`iva-${key}`" v-model="ivaForm[key]">
                    <option v-for="r in iva.rates" :key="r" :value="r">{{ Math.round(r * 100) }} %</option>
                  </Select>
                  <p v-if="ivaForm.errors[key]" class="text-xs text-destructive">{{ ivaForm.errors[key] }}</p>
                </div>
              </div>
              <div class="flex justify-end">
                <Button variant="primary" :disabled="ivaForm.processing" @click="saveIva"><Save class="h-4 w-4" /> Guardar tasas</Button>
              </div>
            </CardContent>
          </Card>

          <!-- Carga de documentos de la empresa (§3): CSF, cuenta bancaria, licencias, permisos. -->
          <Card v-if="isAdmin" class="cr-rise mt-4">
            <CardHeader><CardTitle class="flex items-center gap-2"><FileSignature class="h-[18px] w-[18px] text-primary" /> Documentos de la empresa</CardTitle></CardHeader>
            <CardContent class="space-y-4">
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5">
                  <Label>Tipo</Label>
                  <select v-model="docForm.type" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm">
                    <option v-for="t in companyDocumentTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                  </select>
                </div>
                <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="docForm.name" placeholder="ej. Constancia de situación fiscal 2026" /></div>
                <div class="space-y-1.5"><Label>Fecha del documento</Label><Input v-model="docForm.issued_on" type="date" /></div>
                <div class="space-y-1.5"><Label>Vence</Label><Input v-model="docForm.expires_on" type="date" /></div>
                <div class="space-y-1.5 sm:col-span-2">
                  <Label>Archivo</Label>
                  <label class="inline-flex cursor-pointer items-center gap-2 rounded-md border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground transition-colors hover:bg-muted">
                    <FileSignature class="h-3.5 w-3.5" /> Elegir archivo…
                    <input type="file" accept=".pdf,.png,.jpg,.jpeg,.webp,.xml" class="hidden" @change="docForm.file = $event.target.files[0]" />
                  </label>
                  <p class="text-[11px] text-muted-foreground">{{ docForm.file ? docForm.file.name : 'PDF o imagen, máx 10 MB' }}</p>
                </div>
              </div>
              <p v-if="docForm.errors.file || docForm.errors.name" class="text-xs text-rose-600">{{ docForm.errors.file || docForm.errors.name }}</p>
              <Button :disabled="docForm.processing || !docForm.file" @click="saveDocument"><FileSignature class="h-4 w-4" /> Cargar documento</Button>

              <table v-if="companyDocuments.length" class="w-full text-sm">
                <thead>
                  <tr class="border-b border-border text-left text-[11px] uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Tipo</th>
                    <th class="pb-2 font-medium">Documento</th>
                    <th class="pb-2 font-medium">Vence</th>
                    <th class="pb-2 text-right font-medium">Acciones</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="d in companyDocuments" :key="d.id" class="border-b border-border/60 last:border-0">
                    <td class="py-2 text-xs text-muted-foreground">{{ d.type_label }}</td>
                    <td class="py-2">
                      <div class="text-foreground">{{ d.name }}</div>
                      <div class="text-[11px] text-muted-foreground">{{ d.original_name }} · {{ d.uploaded_by || '—' }} · {{ d.uploaded_at }}</div>
                    </td>
                    <!-- Vencido / por vencer los decide el SERVIDOR (zona horaria de la
                         clínica), no `new Date()` del navegador. -->
                    <td class="py-2 text-xs" :class="d.vencido ? 'font-semibold text-rose-600' : 'text-muted-foreground'">
                      {{ d.expires_on || '—' }}
                      <span v-if="d.vencido" class="ml-1 font-semibold">· Vencido</span>
                      <span
                        v-else-if="d.dias_para_vencer !== null && d.dias_para_vencer <= 60"
                        class="ml-1 font-semibold text-amber-600"
                      >· Vence en {{ d.dias_para_vencer }} día(s)</span>
                    </td>
                    <td class="py-2 text-right">
                      <a :href="`/configuracion/documentos/${d.id}`" class="mr-2 text-xs font-medium text-primary hover:underline">Descargar</a>
                      <button class="text-xs font-medium text-rose-600 hover:underline" @click="deleteDocument(d)">Eliminar</button>
                    </td>
                  </tr>
                </tbody>
              </table>
              <p v-else class="text-xs text-muted-foreground">Aún no hay documentos cargados.</p>
            </CardContent>
          </Card>

          <!-- «Imprimir ficha» (21-oct-2026): la clínica elige qué impresos firma el paciente
               y en qué orden. Mientras la lista esté vacía, el botón de Procedimientos no se habilita. -->
          <Card v-if="isAdmin" class="cr-rise mt-4">
            <CardHeader><CardTitle class="flex items-center gap-2"><Printer class="h-[18px] w-[18px] text-primary" /> Ficha del paciente</CardTitle></CardHeader>
            <CardContent class="space-y-3">
              <p class="text-xs text-muted-foreground">
                Impresos que salen juntos con <strong>«Imprimir ficha»</strong> en Procedimientos, en este orden. Cada uno respeta
                los permisos de quien imprime: lo que su perfil no ve, no sale. Con la lista vacía el botón queda deshabilitado.
              </p>
              <ol v-if="fileForm.impresos.length" class="divide-y divide-border rounded-md border border-border">
                <li v-for="(slug, i) in fileForm.impresos" :key="slug" class="flex items-center gap-2 px-3 py-1.5 text-sm">
                  <span class="w-6 text-right font-mono text-xs tabular-nums text-muted-foreground">{{ i + 1 }}</span>
                  <span class="flex-1 text-foreground">{{ fileLabels[slug] || slug }}</span>
                  <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted disabled:opacity-30" :disabled="i === 0" title="Subir" @click="moveFileDoc(i, -1)"><ArrowUp class="h-3.5 w-3.5" /></button>
                  <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted disabled:opacity-30" :disabled="i === fileForm.impresos.length - 1" title="Bajar" @click="moveFileDoc(i, 1)"><ArrowDown class="h-3.5 w-3.5" /></button>
                  <button type="button" class="rounded p-1 text-rose-600 hover:bg-rose-50" title="Quitar" @click="removeFileDoc(i)"><X class="h-3.5 w-3.5" /></button>
                </li>
              </ol>
              <p v-else class="rounded-md border border-dashed border-border px-3 py-2 text-xs text-muted-foreground">
                Aún no hay impresos en la ficha.
              </p>
              <div class="flex flex-wrap items-end gap-2">
                <div class="min-w-[16rem] flex-1 space-y-1.5">
                  <Label for="file-add">Agregar impreso</Label>
                  <select id="file-add" v-model="fileToAdd" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm">
                    <option value="">Elige un impreso…</option>
                    <option v-for="d in fileAvailable" :key="d.slug" :value="d.slug">{{ d.label }}</option>
                  </select>
                </div>
                <Button variant="secondary" :disabled="!fileToAdd" @click="addFileDoc"><Plus class="h-4 w-4" /> Agregar</Button>
                <Button variant="primary" :disabled="fileForm.processing || !fileForm.isDirty" @click="savePatientFile"><Save class="h-4 w-4" /> Guardar ficha</Button>
              </div>
              <p v-if="fileForm.errors.impresos" class="text-xs text-destructive">{{ fileForm.errors.impresos }}</p>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ===== Mi cuenta ===== -->
        <TabsContent value="cuenta">
        <!-- ===== Tarjeta Usuario ===== -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <UserCog class="h-[18px] w-[18px] text-primary" /> Usuario
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-5">
            <!-- Datos de cuenta -->
            <div class="space-y-1">
              <span class="block text-xs font-medium text-muted-foreground">Nombre</span>
              <div class="text-sm font-medium text-foreground">{{ profile.name }}</div>
            </div>

            <div class="flex items-center justify-between gap-3">
              <div>
                <span class="block text-xs font-medium text-muted-foreground">Rol de usuario</span>
                <Badge tone="teal" class="mt-1 inline-flex items-center gap-1">
                  <ShieldCheck class="h-3 w-3" /> {{ profile.role_label }}
                </Badge>
              </div>
            </div>

            <!-- Correo -->
            <form @submit.prevent="saveProfile" class="space-y-2 border-t border-border pt-4">
              <label class="block">
                <span class="mb-0.5 flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
                  <Mail class="h-3.5 w-3.5" /> Cuenta de correo
                </span>
                <input
                  v-model="profileForm.email"
                  type="email"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
              </label>
              <p v-if="profileForm.errors.email" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ profileForm.errors.email }}
              </p>
              <div class="flex justify-end">
                <Button type="submit" size="sm" :disabled="profileForm.processing">Guardar correo</Button>
              </div>
            </form>

            <!-- Cambio de contraseña -->
            <form @submit.prevent="savePassword" class="space-y-2 border-t border-border pt-4">
              <span class="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                <KeyRound class="h-3.5 w-3.5" /> Cambiar contraseña
              </span>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Contraseña actual</span>
                <input
                  v-model="passwordForm.current_password"
                  type="password"
                  autocomplete="current-password"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
              </label>
              <p v-if="passwordForm.errors.current_password" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ passwordForm.errors.current_password }}
              </p>
              <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Nueva contraseña</span>
                  <input
                    v-model="passwordForm.password"
                    type="password"
                    autocomplete="new-password"
                    class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Confirmar</span>
                  <input
                    v-model="passwordForm.password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  />
                </label>
              </div>
              <p v-if="passwordForm.errors.password" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ passwordForm.errors.password }}
              </p>
              <div class="flex justify-end">
                <Button type="submit" size="sm" variant="secondary" :disabled="passwordForm.processing">
                  Actualizar contraseña
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
        </TabsContent>

        <!-- ===== Región ===== -->
        <TabsContent value="region">
        <!-- ===== Tarjeta Región ===== -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <Globe class="h-[18px] w-[18px] text-primary" /> Región
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-4">
            <p class="text-xs text-muted-foreground">
              País e idioma de la instalación.
              <span v-if="!isAdmin">Solo un administrador puede modificarlos.</span>
            </p>
            <form @submit.prevent="saveRegion" class="space-y-3">
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">País</span>
                <select
                  v-model="regionForm.country"
                  :disabled="!isAdmin"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <option v-for="c in COUNTRIES" :key="c.code" :value="c.code">{{ c.name }}</option>
                </select>
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Idioma</span>
                <select
                  v-model="regionForm.language"
                  :disabled="!isAdmin"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <option v-for="l in LANGUAGES" :key="l.code" :value="l.code">{{ l.name }}</option>
                </select>
              </label>
              <div v-if="isAdmin" class="flex justify-end">
                <Button type="submit" size="sm" :disabled="regionForm.processing">Guardar región</Button>
              </div>
            </form>
          </CardContent>
        </Card>
        </TabsContent>

        <!-- ===== Módulos del sistema ===== -->
        <TabsContent value="sistema">
        <!-- ===== Tarjeta Configuración del Sistema ===== -->
        <Card class="cr-rise lg:col-span-2">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <SlidersHorizontal class="h-[18px] w-[18px] text-primary" /> Configuración del Sistema
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-4">
            <p class="text-xs text-muted-foreground">
              Controla qué módulos ve el usuario en el sistema.
              <span v-if="!isAdmin">Solo un administrador puede modificarlos.</span>
            </p>

            <!-- Toggle Worklist -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Network class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">DICOM / Worklist</div>
                  <p class="text-xs text-muted-foreground">
                    Módulo de radiología (Modality Worklist). Si lo desactivas, se oculta del menú lateral.
                  </p>
                  <span
                    class="mt-1 inline-block text-xs font-medium"
                    :class="worklistEnabled ? 'text-emerald-600' : 'text-muted-foreground'"
                  >
                    {{ worklistEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>

              <!-- Switch -->
              <button
                type="button"
                role="switch"
                :aria-checked="worklistEnabled"
                :disabled="!isAdmin || systemForm.processing"
                @click="toggleWorklist"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  worklistEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span
                  :class="cn(
                    'inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150',
                    worklistEnabled ? 'translate-x-5' : 'translate-x-0.5',
                  )"
                />
              </button>
            </div>

            <!-- Toggle Quirófanos (catálogo de quirófanos + AgendaQX) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Scissors class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Quirófanos / AgendaQX</div>
                  <p class="text-xs text-muted-foreground">
                    Módulo quirúrgico: catálogo de quirófanos y agenda exclusiva de cirugías. Si lo desactivas, se oculta del menú.
                  </p>
                  <span
                    class="mt-1 inline-block text-xs font-medium"
                    :class="quirofanoEnabled ? 'text-emerald-600' : 'text-muted-foreground'"
                  >
                    {{ quirofanoEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>

              <button
                type="button"
                role="switch"
                :aria-checked="quirofanoEnabled"
                :disabled="!isAdmin || systemForm.processing"
                @click="toggleQuirofano"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  quirofanoEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span
                  :class="cn(
                    'inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150',
                    quirofanoEnabled ? 'translate-x-5' : 'translate-x-0.5',
                  )"
                />
              </button>
            </div>

            <!-- Toggle Expediente Quirúrgico (notas Qx + recetas en Procedimientos) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <FileSignature class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Expediente Quirúrgico</div>
                  <p class="text-xs text-muted-foreground">
                    Notas de ingreso/preop/postop, evoluciones y recetas (NOM-004) dentro de Procedimientos. Si lo desactivas, se ocultan sus pestañas.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="expedienteQxEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ expedienteQxEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="expedienteQxEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="toggleExpedienteQx"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  expedienteQxEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', expedienteQxEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>

            <!-- Toggle Inventario avanzado (almacenes, lotes, caducidades, OC, proveedores) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Boxes class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Inventario avanzado</div>
                  <p class="text-xs text-muted-foreground">
                    Almacenes, lotes y caducidades, órdenes de compra y proveedores en Inventario. Si lo desactivas, se ocultan esas pestañas.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="inventarioAvanzadoEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ inventarioAvanzadoEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="inventarioAvanzadoEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="toggleInventarioAvanzado"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  inventarioAvanzadoEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', inventarioAvanzadoEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>

            <!-- Toggle Personal + checador (art. 132 LFT). Apagado = las rutas devuelven
                 404 en backend, incluido el kiosco PÚBLICO /checador. Nace apagado y
                 ningún seeder lo enciende: se prende aquí, a mano, el día que se instale
                 la tablet en el mostrador. -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Fingerprint class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Personal y checador</div>
                  <p class="text-xs text-muted-foreground">
                    Expediente laboral, asistencia, horas de la semana y el registro de jornada del art. 132 LFT,
                    más el kiosco de checado <code>/checador</code>. Desactivado, esas rutas devuelven 404 (no solo se ocultan).
                  </p>
                  <p class="mt-1 text-xs text-amber-700">
                    Actívalo solo cuando la tablet esté instalada: mientras esté encendido, <code>/checador</code>
                    es una página pública que acepta PINes.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="personalEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ personalEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="personalEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="togglePersonal"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  personalEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', personalEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>

            <!-- Toggle Residente IA (asistente clínico que revisa el histórico del paciente) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Bot class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Residente IA</div>
                  <p class="text-xs text-muted-foreground">
                    Pestaña de asistente clínico (IA) que revisa el histórico del paciente en Procedimientos. Si lo desactivas, se oculta la pestaña.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="residenteIaEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ residenteIaEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="residenteIaEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="toggleResidenteIa"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  residenteIaEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', residenteIaEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>
          </CardContent>
        </Card>
        </TabsContent>

        <!-- ===== Cumplimiento COFEPRIS ===== -->
        <TabsContent v-if="isAdmin" value="cumplimiento">
          <Card>
            <CardContent class="p-5">
              <div class="mb-4 flex items-start justify-between gap-4">
                <div>
                  <h3 class="text-base font-semibold text-foreground">Cumplimiento regulatorio (COFEPRIS)</h3>
                  <p class="mt-1 text-sm text-muted-foreground">Alta Directiva Sanitaria para establecimientos con procedimientos quirúrgicos estéticos: licencias, personal, convenios, comités y NOMs, con vigencias.</p>
                </div>
                <Button variant="primary" size="sm" @click="complianceModal = true"><Plus class="h-4 w-4" /> Requisito</Button>
              </div>

              <div class="mb-4 grid grid-cols-3 gap-2">
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-center"><div class="text-lg font-semibold text-emerald-700">{{ complianceCount.vigente }}</div><div class="text-xs text-emerald-700">Vigentes</div></div>
                <div class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-center"><div class="text-lg font-semibold text-amber-700">{{ complianceCount.pendiente }}</div><div class="text-xs text-amber-700">Pendientes</div></div>
                <div class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-center"><div class="text-lg font-semibold text-rose-700">{{ complianceCount.vencido }}</div><div class="text-xs text-rose-700">Vencidos</div></div>
              </div>

              <table v-if="complianceItems.length" class="w-full text-sm">
                <thead><tr class="border-b border-border text-left text-xs text-muted-foreground">
                  <th class="py-2">Requisito</th><th>Categoría</th><th>Documento</th><th>Vence</th><th>Estado</th><th></th>
                </tr></thead>
                <tbody>
                  <tr v-for="c in complianceItems" :key="c.id" class="border-b border-border/60">
                    <td class="py-2 text-foreground">{{ c.name }}<div v-if="c.notes" class="text-xs text-muted-foreground">{{ c.notes }}</div></td>
                    <td class="text-muted-foreground">{{ c.category }}</td>
                    <td class="font-mono text-xs">{{ c.doc_ref || '—' }}</td>
                    <td class="font-mono text-xs tabular-nums">{{ (c.expires_at || '').slice(0, 10) || '—' }}</td>
                    <td>
                      <select :value="c.status" class="rounded border border-border bg-background px-2 py-1 text-xs" @change="updateCompliance(c, $event.target.value)">
                        <option value="vigente">Vigente</option><option value="pendiente">Pendiente</option><option value="vencido">Vencido</option>
                      </select>
                    </td>
                    <td class="text-right"><Button variant="ghost" size="icon" class="h-7 w-7 text-destructive" @click="deleteCompliance(c)"><Trash2 class="h-3.5 w-3.5" /></Button></td>
                  </tr>
                </tbody>
              </table>
              <p v-else class="py-6 text-center text-sm text-muted-foreground">Sin requisitos cargados. Agregue el primero (licencia de actos quirúrgicos, farmacia hospitalaria, convenio de traslado, cédulas del personal…).</p>
            </CardContent>
          </Card>

          <Dialog v-model:open="complianceModal" variant="modal" title="Nuevo requisito" content-class="max-w-md">
            <template #default="{ close }">
              <div class="flex flex-col">
                <div class="shrink-0 border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">Nuevo requisito de cumplimiento</h2></div>
                <div class="flex-1 space-y-4 px-6 py-5">
                  <div class="space-y-1.5"><Label>Categoría</Label>
                    <select v-model="complianceForm.category" class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm">
                      <option>Licencias</option><option>Personal</option><option>Convenios</option><option>Comités</option><option>NOM</option><option>Tecnovigilancia</option>
                    </select>
                  </div>
                  <div class="space-y-1.5"><Label>Requisito*</Label><Input v-model="complianceForm.name" placeholder="ej. Licencia sanitaria de actos quirúrgicos" /></div>
                  <div class="grid grid-cols-2 gap-3">
                    <div class="space-y-1.5"><Label>Documento / folio</Label><Input v-model="complianceForm.doc_ref" /></div>
                    <div class="space-y-1.5"><Label>Vence</Label><Input v-model="complianceForm.expires_at" type="date" /></div>
                  </div>
                  <div class="space-y-1.5"><Label>Estado</Label>
                    <select v-model="complianceForm.status" class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm">
                      <option value="vigente">Vigente</option><option value="pendiente">Pendiente</option><option value="vencido">Vencido</option>
                    </select>
                  </div>
                  <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="complianceForm.notes" rows="2" /></div>
                </div>
                <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
                  <Button variant="secondary" @click="close">Cancelar</Button>
                  <Button variant="primary" :disabled="!complianceForm.name" @click="saveCompliance(close)"><Save class="h-4 w-4" /> Guardar</Button>
                </div>
              </div>
            </template>
          </Dialog>
        </TabsContent>

        <!-- ===== Usuarios y permisos ===== -->
        <TabsContent v-if="isAdmin" value="usuarios">
          <Tabs v-model="permTab">
            <TabsList class="mb-4">
              <TabsTrigger value="lista"><Users class="h-4 w-4" /> Usuarios</TabsTrigger>
              <TabsTrigger value="roles"><ShieldCheck class="h-4 w-4" /> Roles y plantillas</TabsTrigger>
            </TabsList>

            <!-- Sub-pestaña: Usuarios -->
            <TabsContent value="lista">
            <!-- Lista de usuarios -->
            <Card class="cr-rise">
              <CardHeader>
                <CardTitle class="flex flex-wrap items-center justify-between gap-2">
                  <span class="flex items-center gap-2"><Users class="h-[18px] w-[18px] text-primary" /> Usuarios</span>
                  <Button size="sm" @click="openUserModal()"><Plus class="h-4 w-4" /> Nuevo usuario</Button>
                </CardTitle>
              </CardHeader>
              <CardContent class="space-y-3">
                <div class="relative max-w-sm">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="userSearch" class="pl-9" placeholder="Buscar usuario…" />
                </div>
                <div class="overflow-x-auto rounded-md border border-border">
                  <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-xs text-muted-foreground">
                      <tr>
                        <th class="px-3 py-2 text-left font-medium">Nombre</th>
                        <th class="px-3 py-2 text-left font-medium">Correo</th>
                        <th class="px-3 py-2 text-left font-medium">Rol</th>
                        <th class="px-3 py-2 text-left font-medium">Unidad</th>
                        <th class="px-3 py-2 text-left font-medium">PIN</th>
                        <th class="px-3 py-2 text-left font-medium">Estado</th>
                        <th class="px-3 py-2"></th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="u in filteredUsers" :key="u.id" class="border-t border-border">
                        <td class="px-3 py-2 font-medium">{{ u.name }}</td>
                        <td class="px-3 py-2 text-muted-foreground">{{ u.email }}</td>
                        <td class="px-3 py-2"><Badge tone="teal">{{ u.role_label }}</Badge></td>
                        <td class="px-3 py-2">{{ u.branch ?? '—' }}</td>
                        <td class="px-3 py-2 font-mono tabular-nums">{{ u.pin ?? '—' }}</td>
                        <td class="px-3 py-2"><Badge :tone="u.active ? 'emerald' : 'neutral'">{{ u.active ? 'Activo' : 'Inactivo' }}</Badge></td>
                        <td class="px-3 py-2">
                          <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" title="Editar" @click="openUserModal(u)"><Pencil class="h-3.5 w-3.5" /></Button>
                            <Button v-if="u.active" variant="ghost" size="sm" title="Enlace para nueva contraseña" @click="pedirEnlace(u)"><KeyRound class="h-3.5 w-3.5" /></Button>
                            <Button variant="secondary" size="sm" @click="openPermissions(u)"><ShieldHalf class="h-3.5 w-3.5" /> Permisos</Button>
                          </div>
                        </td>
                      </tr>
                      <tr v-if="!filteredUsers.length"><td colspan="7" class="px-3 py-4 text-center text-xs text-muted-foreground">Sin usuarios.</td></tr>
                    </tbody>
                  </table>
                </div>
              </CardContent>
            </Card>

            </TabsContent>

            <!-- Sub-pestaña: Roles y plantillas -->
            <TabsContent value="roles">
            <!-- Plantillas por rol -->
            <Card class="cr-rise">
              <CardHeader>
                <CardTitle class="flex flex-wrap items-center justify-between gap-2">
                  <span class="flex items-center gap-2"><ShieldCheck class="h-[18px] w-[18px] text-primary" /> Plantillas por rol</span>
                  <span class="flex items-center gap-2">
                    <Select v-model="tplRole" class="w-48" @change="loadRoleTemplate">
                      <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                    </Select>
                    <Button size="sm" @click="saveRoleTemplate"><CheckCircle2 class="h-4 w-4" /> Guardar</Button>
                  </span>
                </CardTitle>
              </CardHeader>
              <CardContent class="space-y-4">
                <p class="text-xs text-muted-foreground">Default que heredan los usuarios de ese rol. <strong>Default</strong> = comportamiento actual por rol; o fuerza visible/oculta para todo el rol.</p>
                <div class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/20 p-2">
                  <span class="text-[11px] text-muted-foreground">Preset Procedimientos:</span>
                  <Button variant="secondary" size="sm" @click="applyProcPreset('radiologia')">Básico</Button>
                  <Button variant="secondary" size="sm" @click="applyProcPreset('hospitalario')">Hospitalario</Button>
                  <span class="ml-auto flex items-center gap-1.5">
                    <span class="text-[11px] text-muted-foreground">Todo:</span>
                    <Button variant="ghost" size="sm" @click="bulkTpl('default')">Default</Button>
                    <Button variant="ghost" size="sm" @click="bulkTpl('on')">Visible</Button>
                    <Button variant="ghost" size="sm" @click="bulkTpl('off')">Oculta</Button>
                  </span>
                </div>
                <div v-for="g in viewGroups" :key="g.group" class="space-y-1.5">
                  <h4 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ g.group }}</h4>
                  <div class="space-y-1.5">
                    <div v-for="v in g.views" :key="v.key" class="rounded-md border border-border px-2 py-1.5">
                      <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                        <span class="min-w-[8rem] flex-1 truncate text-sm">{{ v.label }}
                          <span v-if="v.sensitive" title="Sensible: el rol manda">🔒</span>
                          <span v-if="v.feature" class="ml-0.5 text-[10px] text-amber-600" title="Depende de un módulo global">⚑</span>
                        </span>
                        <div v-for="cap in v.caps" :key="cap" class="flex items-center gap-1">
                          <span class="text-[10px] font-medium text-muted-foreground">{{ capShort(cap) }}</span>
                          <Select v-model="tplState[ck(v.key, cap)]" class="h-7 w-[4.5rem] text-xs">
                            <option value="default">Default</option>
                            <option value="on">Sí</option>
                            <option value="off">No</option>
                          </Select>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </CardContent>
            </Card>
            </TabsContent>
          </Tabs>

          <!-- Modal (lightbox): permisos por usuario -->
          <Dialog v-model:open="permModal" variant="modal" title="Permisos de usuario" content-class="max-w-4xl">
            <template #default="{ close }">
              <div v-if="permUser" class="flex max-h-[90vh] flex-col">
                <div class="shrink-0 border-b border-border px-6 py-4">
                  <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
                    <ShieldHalf class="h-[18px] w-[18px] text-primary" /> Vistas de {{ permUser.name }}
                    <Badge tone="teal">{{ permUser.role_label }}</Badge>
                  </h2>
                </div>
                <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                  <p class="text-xs text-muted-foreground">Por vista defines <strong>Ver / Crear / Editar / Eliminar</strong>: cada uno <strong>Hereda</strong> del rol o lo fuerzas <strong>Sí/No</strong>. El ✓/✕ es el resultado efectivo. Lo global manda por encima; las vistas 🔒 (sensibles) solo se pueden restringir.</p>
                  <div class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/20 p-2">
                    <div class="relative w-44">
                      <Search class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
                      <Input v-model="permSearch" class="h-8 pl-8 text-xs" placeholder="Buscar vista…" />
                    </div>
                    <span class="text-[11px] text-muted-foreground">Todo:</span>
                    <Button variant="ghost" size="sm" @click="bulkPerm('inherit')">Hereda</Button>
                    <Button variant="ghost" size="sm" @click="bulkPerm('on')">Sí</Button>
                    <Button variant="ghost" size="sm" @click="bulkPerm('off')">No</Button>
                    <span class="ml-auto flex items-center gap-1.5">
                      <span class="text-[11px] text-muted-foreground">Copiar de rol:</span>
                      <Select v-model="copyRole" class="h-8 w-40 text-xs"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option></Select>
                      <Button variant="secondary" size="sm" @click="copyFromRole(copyRole)">Aplicar</Button>
                    </span>
                  </div>
                  <div v-for="g in filteredGroups" :key="g.group" class="space-y-1.5">
                    <div class="flex items-center gap-2">
                      <h4 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ g.group }}</h4>
                      <span class="text-[10px] text-muted-foreground/70">
                        <button type="button" class="hover:text-foreground" @click="bulkPerm('inherit', g.group)">hereda</button> ·
                        <button type="button" class="hover:text-foreground" @click="bulkPerm('on', g.group)">sí</button> ·
                        <button type="button" class="hover:text-foreground" @click="bulkPerm('off', g.group)">no</button>
                      </span>
                    </div>
                    <div class="space-y-1.5">
                      <div v-for="v in g.views" :key="v.key" class="rounded-md border border-border px-2 py-1.5">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                          <span class="min-w-[8rem] flex-1 truncate text-sm">{{ v.label }}
                            <span v-if="v.sensitive" title="Sensible: no se puede dar de más">🔒</span>
                            <span v-if="v.feature" class="ml-0.5 text-[10px] text-amber-600" title="Depende de un módulo global">⚑</span>
                          </span>
                          <div v-for="cap in v.caps" :key="cap" class="flex items-center gap-1">
                            <span class="text-[10px] font-medium text-muted-foreground">{{ capShort(cap) }}</span>
                            <Select v-model="permState[ck(v.key, cap)]" class="h-7 w-[4.5rem] text-xs">
                              <option value="inherit">Hereda</option>
                              <option value="on">Sí</option>
                              <option value="off">No</option>
                            </Select>
                            <span class="w-3 text-[11px]" :class="effectiveCap(v, cap) ? 'text-emerald-600' : 'text-muted-foreground/40'">{{ effectiveCap(v, cap) ? '✓' : '✕' }}</span>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
                <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
                  <Button variant="secondary" @click="close">Cerrar</Button>
                  <Button @click="savePermissions"><CheckCircle2 class="h-4 w-4" /> Guardar</Button>
                </div>
              </div>
            </template>
          </Dialog>
        </TabsContent>
      </Tabs>

      <!-- Modal: alta/edición de usuario -->
      <!-- Enlace para nueva contraseña (28-oct-2026) -->
      <Dialog :open="!!enlace" variant="modal" title="Enlace para nueva contraseña" content-class="max-w-lg" @update:open="(v) => { if (!v) enlace = null; }">
        <div v-if="enlace" class="space-y-3 p-5">
          <h2 class="text-base font-semibold text-foreground">Enlace para nueva contraseña</h2>
          <p class="text-sm text-muted-foreground">
            Para <b class="text-foreground">{{ enlace.name }}</b> ({{ enlace.email }}). Envíaselo tú: por ahora el sistema no manda correos.
          </p>
          <p v-if="enlace.cargando" class="text-sm text-muted-foreground">Generando…</p>
          <p v-else-if="enlaceError" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ enlaceError }}</p>
          <template v-else>
            <Input :model-value="enlace.url" readonly class="font-mono text-xs" @focus="(e) => e.target.select()" />
            <ul class="list-disc space-y-1 pl-5 text-xs text-muted-foreground">
              <li>Sirve <b>una sola vez</b> y vence el <b>{{ enlace.vence }}</b>.</li>
              <li>Su contraseña actual no cambia hasta que lo use. Si escribe la misma de antes, se queda la misma.</li>
              <li>Mándalo sólo a esa persona: quien tenga el enlace puede poner la contraseña.</li>
            </ul>
            <div class="flex flex-wrap justify-end gap-2">
              <Button variant="secondary" size="sm" @click="copiarEnlace"><ClipboardList class="h-3.5 w-3.5" /> {{ enlaceCopiado ? 'Copiado' : 'Copiar enlace' }}</Button>
              <Button as="a" :href="correoEnlace" variant="primary" size="sm"><Mail class="h-3.5 w-3.5" /> Abrir correo ya redactado</Button>
            </div>
          </template>
        </div>
      </Dialog>

      <Dialog v-model:open="userModal" variant="modal" title="Usuario">
        <template #default="{ close }">
          <div class="flex max-h-[92vh] flex-col">
            <div class="shrink-0 border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">{{ userForm.id ? 'Editar usuario' : 'Nuevo usuario' }}</h2></div>
            <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="userForm.name" /></div>
                <div class="space-y-1.5"><Label>Correo</Label><Input v-model="userForm.email" type="email" /></div>
                <div class="space-y-1.5"><Label>{{ userForm.id ? 'Nueva contraseña (opcional)' : 'Contraseña' }}</Label><Input v-model="userForm.password" type="password" /></div>
                <div class="space-y-1.5">
                  <Label>Rol</Label>
                  <Select v-model="userForm.role"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option></Select>
                </div>
                <div class="space-y-1.5">
                  <Label>Unidad</Label>
                  <Select v-model="userForm.branch_id"><option :value="null">—</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
                </div>
                <div class="space-y-1.5"><Label>Cédula profesional</Label><Input v-model="userForm.professional_id" /></div>
              </div>
              <div class="flex flex-wrap gap-4">
                <label class="flex items-center gap-2 text-sm"><input v-model="userForm.show_kpis" type="checkbox" class="h-4 w-4 accent-[var(--primary)]" /> Recibe KPIs</label>
                <label class="flex items-center gap-2 text-sm"><input v-model="userForm.active" type="checkbox" class="h-4 w-4 accent-[var(--primary)]" /> Activo</label>
              </div>
            </div>
            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="userForm.processing || !userForm.name || !userForm.email" @click="saveUser">Guardar</Button>
            </div>
          </div>
        </template>
      </Dialog>
    </div>
  </AppLayout>
</template>
