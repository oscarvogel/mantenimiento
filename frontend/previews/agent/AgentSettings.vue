<script setup>
import { ref } from 'vue'
import { fieldClass, primaryButton } from '../../src/ui/buttons.js'
const props = defineProps({ providers: { type: Array, required: true } })
const provider = ref(props.providers[0])
const model = ref(provider.value?.models[0])
</script>

<template>
  <section>
    <h1 class="text-2xl font-bold">Configuración de IA</h1>
    <div v-if="provider" class="mt-6 space-y-5 rounded-[22px] bg-surface-raised p-6 text-sm shadow-card">
      <h2 class="text-lg font-bold">Conexión de la empresa</h2>
      <label class="block">Proveedor
        <select v-model="provider" class="mt-2" :class="fieldClass" @change="model = provider.models[0]">
          <option v-for="item in providers" :key="item.name" :value="item">{{ item.name }}</option>
        </select>
      </label>
      <label class="block">Modelo
        <select v-model="model" class="mt-2" :class="fieldClass"><option v-for="item in provider.models" :key="item">{{ item }}</option></select>
      </label>
      <label class="block">Clave de API
        <input type="password" disabled placeholder="••••••••••••" autocomplete="off" :class="fieldClass" class="mt-2">
      </label>
      <p class="text-ink-muted">Sin conexión. La vista previa no admite credenciales ni genera cargos.</p>
      <button disabled :class="primaryButton">Probar conexión</button>
    </div>
  </section>
</template>
