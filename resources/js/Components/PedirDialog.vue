<script setup>
import { nextTick, ref, watch } from 'vue';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { estadoPedir, responderPedir } from '@/composables/usePedir';

// El diálogo de `pedir()` (ver composables/usePedir.js). Uno solo, montado en AppLayout.
const campo = ref(null);

watch(() => estadoPedir.abierto, async (abierto) => {
  if (!abierto) return;
  await nextTick();
  campo.value?.$el?.focus?.() ?? campo.value?.focus?.();
});

const aceptar = () => responderPedir(estadoPedir.valor);
const cancelar = () => responderPedir(null);
const alCambiar = (abierto) => { if (!abierto) cancelar(); };
</script>

<template>
  <Dialog :open="estadoPedir.abierto" variant="modal" title="Dato requerido" content-class="max-w-md" @update:open="alCambiar">
    <form class="space-y-4 p-5" @submit.prevent="aceptar">
      <p class="pr-6 text-sm font-medium text-foreground">{{ estadoPedir.mensaje }}</p>
      <Input ref="campo" v-model="estadoPedir.valor" data-pedir />
      <div class="flex justify-end gap-2">
        <Button type="button" variant="ghost" @click="cancelar">Cancelar</Button>
        <Button type="submit" variant="primary">Aceptar</Button>
      </div>
    </form>
  </Dialog>
</template>
