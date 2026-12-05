<script setup>
import { computed } from 'vue';
import { AlertTriangle } from 'lucide-vue-next';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { estadoConfirmar, responderConfirmar } from '@/composables/useConfirmar';

// El diálogo de `confirmar()` (ver composables/useConfirmar.js). Uno solo, montado en AppLayout.
const hayGraves = computed(() => estadoConfirmar.avisos.some((a) => a.grave));
const alCambiar = (abierto) => { if (!abierto) responderConfirmar(false); };
</script>

<template>
  <Dialog :open="estadoConfirmar.abierto" variant="modal" :title="estadoConfirmar.titulo" content-class="max-w-lg" @update:open="alCambiar">
    <div class="space-y-4 p-5" data-confirmar>
      <h2 class="pr-6 text-base font-semibold text-foreground">{{ estadoConfirmar.titulo }}</h2>
      <p v-if="estadoConfirmar.mensaje" class="text-sm text-foreground">{{ estadoConfirmar.mensaje }}</p>
      <div v-if="estadoConfirmar.avisos.length" class="rounded-md border px-3 py-2"
           :class="hayGraves ? 'border-rose-200 bg-rose-50' : 'border-amber-200 bg-amber-50'">
        <p class="mb-1 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide"
           :class="hayGraves ? 'text-rose-700' : 'text-amber-800'">
          <AlertTriangle class="h-3.5 w-3.5" /> Revisa antes de guardar
        </p>
        <ul class="list-disc space-y-0.5 pl-5 text-sm">
          <li v-for="(a, i) in estadoConfirmar.avisos" :key="i" :class="a.grave ? 'font-medium text-rose-700' : 'text-amber-900'">{{ a.texto }}</li>
        </ul>
      </div>
      <div class="flex justify-end gap-2">
        <Button type="button" variant="ghost" @click="responderConfirmar(false)">{{ estadoConfirmar.cancelar }}</Button>
        <Button type="button" variant="primary" @click="responderConfirmar(true)">{{ estadoConfirmar.aceptar }}</Button>
      </div>
    </div>
  </Dialog>
</template>
