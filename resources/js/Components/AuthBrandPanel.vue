<template>
  <!-- Panel de marca de la clínica (izquierda, solo desktop): navy sobre aqua, con el patrón
       de la marca de fondo si la instalación configuró uno (config/brand.php). -->
  <div class="relative hidden lg:flex flex-col justify-between overflow-hidden bg-teal-300 p-14 text-[#16213b]">
    <!-- Patrón de la marca, sutil (solo si la instalación lo configuró) -->
    <div
      v-if="pattern"
      class="pointer-events-none absolute inset-0 bg-cover bg-center opacity-[0.18] mix-blend-multiply"
      :style="{ backgroundImage: `url('${pattern}')` }"
    ></div>
    <!-- Velo aqua para calmar el patrón y asegurar contraste -->
    <div class="pointer-events-none absolute inset-0 bg-gradient-to-br from-teal-300/40 via-teal-300/10 to-teal-200/50"></div>

    <!-- Logo grande (oculto en modo demo sin marca) -->
    <div v-if="!hideBranding" class="relative">
      <BrandLogo class="h-32 w-auto object-contain" text-class="text-4xl text-[#16213b]" />
    </div>
    <div v-else class="relative h-32"></div>

    <!-- Promesa de marca -->
    <div class="relative max-w-md">
      <h2 class="font-display text-[2.6rem] font-bold leading-[1.1] tracking-tight">
        Su clínica, en orden.
      </h2>
      <p class="mt-5 text-[15px] leading-relaxed text-[#16213b]/75">
        <template v-if="!hideBranding">El sistema hospitalario de {{ clinicName }}: agenda quirúrgica, expediente clínico y
        cobro — en un solo lugar, rápido y ordenado.</template>
        <template v-else>Agenda quirúrgica, expediente clínico y cobro — en un solo lugar, rápido y ordenado.</template>
      </p>
      <ul class="mt-9 space-y-3.5 text-[15px] font-medium">
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#16213b]">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          AgendaQX y ocupación de quirófano
        </li>
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#16213b]">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Expediente y notas Qx (NOM-004)
        </li>
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#16213b]">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Cobro, caja y facturación CFDI
        </li>
      </ul>
    </div>

    <p v-if="!hideBranding" class="relative text-xs font-medium text-[#16213b]/60">© {{ clinicName }}</p>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Check } from 'lucide-vue-next';
import BrandLogo from '@/Components/BrandLogo.vue';

const page = usePage();
const hideBranding = computed(() => page.props.settings?.demo_hide_branding === true);
const pattern = computed(() => page.props.brand?.pattern || null);
const clinicName = computed(() => page.props.settings?.clinic_name || page.props.brand?.product || '');
</script>
