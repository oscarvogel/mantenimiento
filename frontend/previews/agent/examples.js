// Datos ficticios exclusivos de la vista previa. Los importes llegan formateados.
const field = (key, label, value = '', options, type = 'text') => ({ key, label, value, options, type })
const truck = field('truck', 'Camión', 'Interno 12 · 430', ['Interno 12 · 430', 'Interno 08 · 460', 'Interno 16 · 380'])
const date = field('date', 'Fecha', '2026-12-17', null, 'date')
export const examples = [
  {
    id: 'reading', title: 'Registrar kilometraje', prompt: 'Quiero actualizar el kilometraje del interno 12.',
    reply: 'La última lectura fue de 123.800 km el 10 de diciembre.',
    fields: [truck, date, field('km', 'Nueva lectura (km)', '124350', null, 'number')],
  },
  {
    id: 'trip', title: 'Crear un viaje', prompt: 'Quiero crear un viaje de Posadas a Córdoba.',
    reply: 'Ya tengo el recorrido. Revisá la salida y elegí quién va a manejar.',
    fields: [
      field('from', 'Origen', 'Posadas'), field('to', 'Destino', 'Córdoba'),
      field('branch', 'Sucursal', 'Base Posadas', ['Base Posadas', 'Base Oberá']),
      field('customer', 'Cliente del tramo', 'Distribuidora Sur', ['Distribuidora Sur', 'Logística Norte']),
      truck, field('trailer', 'Acoplado', 'Sin acoplado', ['Sin acoplado', 'Semirremolque 04']),
      field('driver', 'Chofer', '', ['Martín R.', 'Silvia P.']), { ...date, label: 'Fecha de salida' },
      field('km', 'Km de salida', '124350', null, 'number'),
    ],
  },
  {
    id: 'repair', title: 'Registrar reparación', prompt: 'Necesito registrar la reparación del interno 12.',
    reply: 'Revisá los datos de la orden correctiva antes de continuar.',
    fields: [truck, field('order', 'Orden de trabajo', 'OT-2026-000042', ['OT-2026-000042']),
      field('cause', 'Causa', 'Desgaste de pastillas'), field('work', 'Trabajo realizado', 'Cambio de pastillas'),
      field('result', 'Resultado', 'Frenos verificados'), date],
  },
  {
    id: 'expense', title: 'Registrar un gasto', prompt: 'Quiero cargar un peaje al viaje a Córdoba.',
    reply: 'Completá el gasto y revisá a qué viaje corresponde.',
    fields: [field('trip', 'Viaje', '#184 · Posadas a Córdoba', ['#184 · Posadas a Córdoba', '#181 · Oberá a Rosario']),
      field('category', 'Categoría', 'Peaje', ['Peaje', 'Estacionamiento', 'Alojamiento']),
      date, field('amount', 'Importe (ARS)', '8500', null, 'number'), field('payer', 'Pagado por', 'Chofer', ['Chofer', 'Empresa'])],
  },
  {
    id: 'profit', title: 'Analizar rentabilidad', prompt: '¿Qué margen dejaron los viajes de diciembre?',
    reply: 'Margen operativo de viajes cerrados del 1 al 17 de diciembre, antes de mantenimiento.',
    metric: '$ 1.280.000', unit: 'ARS',
    bars: [{ label: '1 al 6 dic', value: '$ 320.000', width: 64 }, { label: '7 al 12 dic', value: '$ 500.000', width: 100 }, { label: '13 al 17 dic', value: '$ 460.000', width: 92 }],
    rows: [['Interno 12', '$ 740.000'], ['Interno 08', '$ 540.000']],
  },
  {
    id: 'help', title: 'Cómo utilizar el sistema', prompt: '¿Cómo cargo un viaje?',
    reply: 'Podés empezar desde el agente o desde Viajes.',
    steps: ['Elegí Crear un viaje e indicá el origen y el destino.', 'Seleccioná la sucursal, el cliente, el camión y el chofer.', 'Revisá la fecha y el kilometraje de salida. Los fletes pueden completarse después.'],
  },
]
export const pending = [
  { id: 'maintenance', title: '3 mantenimientos vencidos', action: 'repair', rows: [['Interno 12', 'Frenos · 6 días'], ['Interno 08', 'Aceite · 4 días'], ['Interno 16', 'Filtros · 2 días']] },
  { id: 'missing', title: '4 equipos sin lecturas recientes', action: 'reading', rows: [['Interno 08', '23 días'], ['Interno 16', '21 días'], ['Interno 21', '19 días'], ['Interno 09', '17 días']] },
  { id: 'closing', title: '2 viajes pendientes de cierre', action: 'trip', rows: [['Viaje #184', 'Posadas a Córdoba'], ['Viaje #181', 'Oberá a Rosario']] },
]
export const usage = [
  { date: '2026-12-17', time: '10:42', user: 'Oscar', model: 'Modelo A', request: examples[1].prompt, tokens: '1.820', cost: '0,0120' },
  { date: '2026-12-17', time: '09:16', user: 'Oscar', model: 'Modelo B', request: examples[4].prompt, tokens: '3.600', cost: '0,0210' },
  { date: '2026-12-16', time: '16:38', user: 'Ana', model: 'Modelo A', request: examples[0].prompt, tokens: '980', cost: '0,0060' },
]
export const preview = {
  name: 'Oscar', examples, pending, usage,
  conversations: [{ id: 'trip', title: 'Viaje a Córdoba' }, { id: 'profit', title: 'Margen de diciembre' }, { id: 'reading', title: 'Lectura del interno 12' }],
  totals: { period: 'Diciembre de 2026', cost: 'USD 0,0390', tokens: '6.400' },
  providers: [{ name: 'Vogel', models: ['Modelo A', 'Modelo B'] }, { name: 'Proveedor propio', models: ['Modelo del cliente'] }],
}
