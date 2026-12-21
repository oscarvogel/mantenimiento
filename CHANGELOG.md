# Changelog

Todos los cambios relevantes del proyecto se documentan en este archivo.
El formato sigue [Keep a Changelog](https://keepachangelog.com/es/1.1.0/) y
el proyecto adhiere a [Semantic Versioning](https://semver.org/lang/es/) para
la especificación funcional.

## [No publicado]

### Agregado
- **Armado de neumáticos del camión y sus semis** (`Neumáticos → Armado`): configuración de ejes por equipo (`neumatico_armado_ejes`), grilla de posiciones ocupadas y libres, y asignación en posiciones libres reutilizando `MountNeumatic`; cuando el semirremolque no controla km, la lectura se registra en el camión/tractor; guardar una configuración que deje un neumático afuera se rechaza nombrando el neumático y la posición. Incluye la guía de uso del asistente `neumaticos.armado`.

## [1.4] - 2026-12-17

### Agregado
- **Visión estratégica Vogel-Flotas** en `VISION.md`: plataforma de gestión de flotas nativamente agéntica, Centro de Operaciones IA, autonomía controlada, multimodalidad y evolución progresiva.
- **Criterio obligatorio Agentic First** en `AGENTS.md`: una sola lógica de negocio, casos de uso reutilizables, catálogo de capacidades, parámetros estructurados, resolución de entidades, confirmaciones persistidas, idempotencia, auditoría, paridad funcional y Definition of Done específica.
- **Auditoría funcional y agéntica** en `docs/architecture/AGENTIC_SYSTEM_AUDIT.md`: inventario real de operaciones, cobertura calculada desde el inventario, riesgos P0 de confirmación de herramientas, deuda técnica e issues/PR relacionados.
- **Arquitectura agéntica objetivo** (`docs/architecture/AGENTIC_ARCHITECTURE.md`), **diseño del Centro de Operaciones IA** (`docs/architecture/AGENTIC_WORKSPACE_UX.md`) y **roadmap por fases** (`docs/architecture/AGENTIC_ROADMAP.md`) con control de cobertura en CI propuesto.
- Especificación 5.15 «Interfaz agéntica (Agentic First)» y referencia en criterios de aceptación y Definition of Done. No se modifican reglas de negocio vigentes ni se implementa código en esta versión documental.

## [1.1] - 2026-08-05

### Agregado
- **Solicitudes de mantenimiento separadas de las órdenes de trabajo.**
  Circuitos independientes: una falla, inspección o necesidad se registra como
  `solicitud_mantenimiento` y un responsable la revisa antes de generar una
  orden. Tablas nuevas: `solicitudes_mantenimiento`, `solicitud_adjuntos`,
  `solicitud_comentarios`, `avisos_plan`, `orden_solicitudes`.
- Nuevo rol **Solicitante** y reorganización del rol técnico a
  **Técnico u operador**.
- Pantalla **Bandeja personal (`Mi trabajo`)** con vista por técnico de sus
  órdenes asignadas, vencidas, de hoy, próximas y en espera.
- Carga rápida de fallas desde el teléfono: equipo por búsqueda o **QR**,
  descripción breve, condición operativa y fotografía opcional, con aviso
  de posibles duplicados abiertos antes de confirmar.
- Diagrama ER de relaciones centrales del mantenimiento.
- Flujos visuales (`mermaid`) para circuito funcional completo, carga de
  lectura, decisión del estado de un plan, revisión de solicitudes, origen
  y autorización de la orden, cierre consistente, importación y proceso
  diario de alertas.
- Código **QR imprimible por equipo** para abrir la ficha o informar una
  falla rápidamente.
- Inicio adaptado al rol (el técnico no debe atravesar paneles
  administrativos para llegar a su trabajo).
- Estados de espera con **motivo obligatorio**: repuesto, proveedor,
  autorización, disponibilidad del equipo u otro.
- Cierre de orden correctiva con **causa, acción realizada y resultado**;
  se rechazan cierres con texto genérico como "listo" o "reparado".
- Indicadores de panel para solicitudes sin revisar, órdenes bloqueadas y
  cierres con datos de baja calidad.
- Reportes 9 a 12: solicitudes por estado/edad/equipo, tiempo de
  respuesta y aprobación a cierre, motivos de espera, calidad de datos.
- Definiciones explícitas de `MTTR`, cumplimiento preventivo y tiempo de
  respuesta, con regla de mostrar `sin datos suficientes` cuando falten
  datos mínimos.
- Pruebas críticas 19 a 26 (solicitudes, QR, Mi trabajo, motivo de
  espera, tormenta de notificaciones, etc.).
- Sección **Estrategia de adopción y puesta en marcha**: piloto
  controlado con 5 a 10 equipos representativos antes del despliegue
  general.

### Cambiado
- "Aplicación móvil nativa" deja de figurar como fuera de alcance y se
  reemplaza por **Trabajo sin conexión u operación offline**. La primera
  versión se entrega como aplicación web responsive accesible desde el
  teléfono, no como app nativa.
- El campo `ordenes_trabajo` incorpora `prioridad`, `criticidad`,
  `responsable_usuario_id`, `fecha_objetivo`, `causa_codigo`,
  `resultado_codigo`, `motivo_espera`, `equipo_fuera_servicio`,
  `inicio_detencion` y `fin_detencion`.
- Etapa 4 de desarrollo se renombra y suma explícitamente solicitudes,
  avisos, revisión y agrupación.
- Numeración de pantallas reordenada: nueva sección 6.2 (Bandeja
  personal y carga rápida) y 6.6 (Solicitudes y avisos); las demás
  pantallas se renumeran en consecuencia.
- Alertas por correo: se permite preferencias por destinatario o rol y se
  separan los resúmenes diarios de las alertas críticas. Los cambios
  menores no generan correo salvo suscripción explícita.
- Reglas generales de negocio 13 a 17: duplicados se agrupan, prioridad
  del solicitante es orientativa, motivo visible en espera, interfaz de
  campo mínima, indicadores honestos cuando faltan datos.
- Criterios de aceptación: se exige un **piloto con equipos, planes y
  órdenes reales** completado por usuarios finales antes del despliegue
  general.

## [0.3] - 5 de agosto de 2026

### Cambiado
- **Subdominio mantenimiento.vogelconsultoria.com.ar descartado.**
  La URL canonica del sistema pasa a ser unicamente
  `https://vogelconsultoria.com.ar/mantenimiento/`. El subdominio
  se habia creado apuntando via CNAME al apex, pero Ferozo no emitio el
  cert Let's Encrypt especifico mientras no se configure el vhost en el
  panel; mientras tanto servia el cert wildcard
  `CN=*.ferozo.com` (Sectigo), que los navegadores modernos
  rechazan con `NET::ERR_CERT_COMMON_NAME_INVALID`.
- `README.md`, `docs/DEPLOY_FEROZO.md` y `.env.example`
  actualizados para reflejar la URL unica y la leccion aprendida.
- Seccion 10 de `docs/DEPLOY_FEROZO.md` renombrada de
  Migracion futura a subdominio a Subdominio descartado.

### Agregado
- `docs/SUBDOMINIO_DESCARTADO.md` con el rationale completo,
  acciones de cleanup y leccion para futuras sesiones.

### Pendiente (manual)
- Oscar debe sacar los CNAMEs `mantenimiento` y
  `www.mantenimiento` desde el panel de NIC.ar para
  `vogelconsultoria.com.ar`.
- No configurar el vhost del subdominio en Ferozo: queda abandonado.

## [1.0] - 2026-08-04

### Agregado
- Primera versión pública de la especificación funcional y técnica del
  sistema de gestión de mantenimiento de equipos.
- Stack inicial: PHP 8.2+ / CodeIgniter 4 / MySQL o MariaDB / Bootstrap 5.
- Modelo de datos con 30+ tablas organizadas por dominios funcionales.
- Pantallas, reglas de negocio, pruebas mínimas obligatorias y
  entregables del proyecto.
## [0.1] - 5 de agosto de 2026

### Agregado
- Primera migracion de CodeIgniter: `CreateEmpresasTable` (tabla `empresas` con
  id, razon_social, nombre_fantasia, cuit, email, telefono, estado,
  created_at, updated_at, created_by, updated_by, deleted_at, segun la
  seccion 5.1 de la especificacion).
- Conexion a la base de datos `a0110632_mant` en Ferozo verificada: charset
  `utf8mb4`, MySQL 8.4.8-8, password en `.env` con `DBPrefix` vacio.

### Cambiado
- `.env` en el server: `database.default.DBPrefix` ahora vacio (estaba
  como `mantenimiento`, lo que producia nombres de tabla prefijados;
  se dejo limpio para que las tablas se llamen `usuarios`, `empresas`,
  etc.).
## [0.2] - 5 de agosto de 2026

### Agregado
- Pantalla basica de login con autenticacion contra la tabla `usuarios`
  (password_verify sobre `password_hash` con bcrypt).
- Sesiones de CodeIgniter para mantener al usuario logueado.
- Filtro `auth` que protege `/dashboard` y `/logout`; redirige a `/login`
  si no hay sesion.
- Modelo `UsuarioModel` con helpers:
  - `findByEmail($email)` para login
  - `roles($id)`, `sucursales($id)`, `permisos($id)` para hidratar la sesion
  - `hasPermission($id, $clave)` para chequeos futuros
  - `touchLastAccess($id)` en cada login exitoso
- Controlador `Login` con `index`, `authenticate`, `logout`.
- Controlador `Dashboard` como ejemplo de pagina protegida.
- Vistas `login.php` y `dashboard.php` con Bootstrap 5 (cargado por CDN).
- Sesion hidratada con `usuario_id`, `nombre`, `email`, `empresa_id`, `roles`,
  `permisos`, `sucursales` para uso futuro en filtros de autorizacion.
- Proteccion CSRF activa en todos los forms POST (el form de login incluye
  `csrf_field()` automaticamente).
- Credenciales de demo: `admin@mantenimiento.local` / `Admin1234`.

### Probado
- GET /login renderiza el form con CSRF token
- POST /login/authenticate con credenciales validas redirige (303) a /dashboard
- GET /dashboard con sesion muestra el usuario, roles, permisos (20) y sucursales
- GET /logout destruye la sesion y redirige a /login
- GET /dashboard sin sesion redirige a /login con mensaje