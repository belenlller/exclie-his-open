<script setup>
// Registro de Procedimiento Trans-operatorio (formato de la clínica p. 14) dentro de la hoja de
// enfermería. Escribe en el objeto `intraop` del formulario padre. El TOTAL de la cuenta
// (inicio + intermedio) y si el final cuadra los calcula el servidor (NursingIntraop); aquí se
// adelanta solo como ayuda visual. Las llaves de MATERIALS espejan NursingIntraop::MATERIALS.
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Button } from '@/Components/ui/button';
import { INTRAOP_MATERIALS, intraopEsperado, intraopCuadra } from '@/lib/nursingForms';

const props = defineProps({
  intraop: { type: Object, required: true },
  pathologists: { type: Array, default: () => [] },
});

const MATERIALS = INTRAOP_MATERIALS;

// La cuenta (esperado y si cuadra) vive en lib/nursingForms: la misma regla alimenta los avisos
// que salen antes de guardar (simulacro 2, 18-nov-2026).
const total = intraopEsperado;
const cuadra = intraopCuadra;
const blankMed = () => ({ at: '', medicamento: '', dosis: '', via: '', administra: '' });
const addMed = () => props.intraop.medications.push(blankMed());
</script>

<template>
  <div class="space-y-3">
    <div>
      <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Cuenta de materiales y textiles</p>
      <table class="w-full text-xs">
        <thead><tr class="text-muted-foreground"><th class="text-left font-medium">Material</th><th>Inicio</th><th>Intermedio</th><th>Final</th><th>Total</th></tr></thead>
        <tbody>
          <tr v-for="[key, label] in MATERIALS" :key="key">
            <td class="py-0.5 pr-2 text-foreground">
              <template v-if="key === 'otras'"><Input v-model="intraop.otras_label" placeholder="Otras (¿cuáles?)" class="h-7 text-xs" /></template>
              <template v-else>{{ label }}</template>
            </td>
            <td class="px-0.5"><Input v-model="intraop.material_count[key].inicio" class="h-7 text-center font-mono tabular-nums" /></td>
            <td class="px-0.5"><Input v-model="intraop.material_count[key].intermedio" placeholder="ej. 10+10" class="h-7 text-center font-mono tabular-nums" /></td>
            <td class="px-0.5"><Input v-model="intraop.material_count[key].final" class="h-7 text-center font-mono tabular-nums" /></td>
            <td class="px-1 text-center font-mono tabular-nums" :class="cuadra(intraop.material_count[key]) === false ? 'font-semibold text-rose-600' : 'text-foreground'">
              {{ total(intraop.material_count[key]) }}<span v-if="cuadra(intraop.material_count[key]) === false" title="El final no cuadra con lo esperado"> ≠</span>
            </td>
          </tr>
        </tbody>
      </table>
      <p class="mt-1 text-[11px] text-muted-foreground">Intermedio es la cuenta corrida: si no se agregó material se deja igual al inicio; si se agregó, se escribe la suma (ej. 10+10). El final debe cuadrar con el total.</p>
    </div>

    <div class="grid grid-cols-3 gap-2">
      <div><p class="mb-1 text-xs text-muted-foreground">Conteo instrumental — tiempo</p><Input v-model="intraop.instrument_count.tiempo" /></div>
      <div><p class="mb-1 text-xs text-muted-foreground">Cuenta de instrumental</p><Input v-model="intraop.instrument_count.cuenta" /></div>
      <div><p class="mb-1 text-xs text-muted-foreground">Bulldogs</p><Input v-model="intraop.instrument_count.bulldogs" /></div>
    </div>
    <div class="flex items-center gap-3">
      <span class="text-xs text-muted-foreground">Validación de esterilización:</span>
      <label class="flex items-center gap-1 text-xs text-foreground"><input v-model="intraop.sterilization_validation" type="radio" value="positivo" /> Positivo</label>
      <label class="flex items-center gap-1 text-xs text-foreground"><input v-model="intraop.sterilization_validation" type="radio" value="negativo" /> Negativo</label>
    </div>

    <div>
      <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Medicamentos y soluciones administrados</p>
      <div v-for="(m, i) in intraop.medications" :key="i" class="mb-1 grid grid-cols-2 gap-1 sm:grid-cols-[9.5rem_1fr_5rem_4.5rem_1fr_auto]">
        <Input v-model="m.at" type="datetime-local" class="h-8 font-mono text-[11px] tabular-nums" />
        <Input v-model="m.medicamento" placeholder="Medicamento" class="h-8 text-xs" />
        <Input v-model="m.dosis" placeholder="Dosis" class="h-8 text-xs" />
        <Input v-model="m.via" placeholder="Vía" class="h-8 text-xs" />
        <Input v-model="m.administra" placeholder="Quién administra" class="h-8 text-xs" />
        <button type="button" class="text-xs text-muted-foreground hover:text-rose-600" @click="intraop.medications.splice(i, 1)">✕</button>
      </div>
      <Button type="button" size="sm" variant="ghost" @click="addMed">+ Medicamento / solución</Button>
    </div>

    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
      <div class="flex items-center gap-3 text-xs">
        <span class="text-muted-foreground">Muestras patológicas:</span>
        <label class="flex items-center gap-1"><input v-model="intraop.pathology.v" type="radio" value="si" /> Sí</label>
        <label class="flex items-center gap-1"><input v-model="intraop.pathology.v" type="radio" value="no" /> No</label>
      </div>
      <Input v-model="intraop.pathology.especimen" placeholder="Espécimen" />
      <div>
        <Input v-model="intraop.pathology.patologo" list="f3c-patologos" placeholder="Patólogo (directorio o nombre)" />
        <datalist id="f3c-patologos"><option v-for="n in pathologists" :key="n" :value="n" /></datalist>
      </div>
    </div>
    <div><p class="mb-1 text-xs text-muted-foreground">Servicio a transferir al paciente</p><Input v-model="intraop.transfer_service" /></div>
    <div class="space-y-1">
      <div class="flex items-center gap-3 text-xs">
        <span class="text-muted-foreground">Incidentes y accidentes:</span>
        <label class="flex items-center gap-1"><input v-model="intraop.incidents.v" type="radio" value="si" /> Sí</label>
        <label class="flex items-center gap-1"><input v-model="intraop.incidents.v" type="radio" value="no" /> No</label>
      </div>
      <Textarea v-if="intraop.incidents.v === 'si'" v-model="intraop.incidents.detail" rows="2" placeholder="Especifique" />
    </div>
    <div>
      <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Nota general de enfermería (quirófano)</p>
      <Textarea v-model="intraop.nota_general" rows="3" placeholder="Nota de enfermería del procedimiento en quirófano…" />
    </div>
  </div>
</template>
