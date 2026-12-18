<script setup>
defineProps({ usage: Object, error: String })
const status = { ok: 'Completada', error: 'Error', pending: 'En curso' }
const money = value => Number(value).toLocaleString('es-AR', { maximumFractionDigits: 12 })
const date = value => new Date(value.replace(' ', 'T') + 'Z').toLocaleString('es-AR')
</script>

<template>
  <section class="min-w-0 overflow-auto p-5 text-sm" aria-labelledby="usage-title">
    <h2 id="usage-title" class="text-lg font-semibold">Consumo y proveedor</h2>
    <p v-if="!usage && !error" role="status">Consultando consumo…</p>
    <template v-if="usage">
      <p class="mt-3 font-medium">{{ usage.provider }} · {{ usage.model }}</p>
      <p>{{ usage.own_key ? 'Conexión de tu empresa' : 'Conexión de la plataforma' }}. Las credenciales se administran en el servidor.</p>
      <p class="my-4 text-ink-muted">Tus últimas 100 consultas. El costo es estimado según la tarifa configurada. Si faltan datos, se muestra «Sin calcular».</p>
      <p v-if="!usage.items.length">Todavía no registraste consultas.</p>
      <table v-else class="w-full text-left">
        <caption class="sr-only">Historial de consumo personal</caption>
        <thead><tr><th>Fecha</th><th>Proveedor y modelo</th><th>Tokens</th><th>Costo estimado</th><th>Estado</th></tr></thead>
        <tbody>
          <tr v-for="(item, i) in usage.items" :key="i" class="border-t border-border">
            <td>{{ date(item.created_at) }}</td>
            <td>{{ item.provider === 'local' ? 'Consulta local' : item.provider || '—' }} {{ item.model }}</td>
            <td>{{ item.tokens ?? '—' }}</td>
            <td>{{ item.cost == null ? 'Sin calcular' : [item.currency, money(item.cost)].join(' ') }}</td>
            <td>{{ status[item.status] }}</td>
          </tr>
        </tbody>
      </table>
    </template>
  </section>
</template>

<style scoped>
td, th { padding: .75rem .75rem .75rem 0; }
</style>
