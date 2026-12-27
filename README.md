# VeyraLife

Sistema operativo personal para **finanzas, inversiones, IA financiera y disciplina diaria**. Monorepo con backend Laravel (API REST en `/api/v1`) y frontend React + TypeScript.

La especificación de producto está en [`docs/product-spec-v2.md`](docs/product-spec-v2.md) (y la V1 en [`docs/product-spec.md`](docs/product-spec.md)). Este README describe las funciones disponibles y cómo está construido el sistema (diciembre 2026).

---

## 1. Funciones disponibles

| Módulo | Estado | Qué puedes hacer |
| --- | --- | --- |
| Autenticación | Listo | Registro, login, logout y sesión SPA con Laravel Sanctum. |
| Super admin | Listo | Crear usuarios, cambiar rol, activar/desactivar, restablecer contraseña y eliminar cuentas desde `/admin/users`. |
| Parametrización (`users.settings`) | Listo | Moneda, ciclo de ingresos, días de pago (`paydays`), estrategia de deuda, presupuesto de bolsillo, puntos, rachas, ventana de gracia, idioma y motor de deuda. |
| Motor financiero | Listo | Cuentas, presupuestos, deudas, transacciones, pagos recurrentes, compras con tarjeta en cuotas, chequeo mensual y protocolo de cierre de deuda. Si el pago es quincenal, cada pago recurrente se asigna obligatoriamente a la primera o segunda quincena y el chequeo se agrupa por quincena. |
| Deudas V2 | Listo | Proyección con 5 métodos: bola de nieve, avalancha, tsunami, índice de flujo de caja y consolidación estratégica. Las cuotas mínimas de deudas pagadas se liberan y se suman automáticamente al poder de ataque mensual; el simulador muestra la liquidez liberada en el tiempo. |
| Asistente IA en Resumen | Listo | Chat con acciones reales: registrar ingresos/gastos/pagos, pagar recibos y cuotas, crear/actualizar cuentas, deudas, presupuestos y configuración. |
| Memoria vectorial IA | Listo | Historial del chat con vectores locales para recuperar contexto relevante; cada consulta incluye el estado financiero actual del usuario. |
| Guía con IA | Listo | Onboarding por pasos con extracción de ingresos, gastos, deudas, cuentas y pagos; captura si el pago es mensual o quincenal y los días de pago editables, asigna cada pago a una quincena, guarda contexto e historial por sección, pregunta campos faltantes (incluidas primas/bonos) y recomienda método de deuda. Al cargar el perfil, la Guía queda bloqueada automáticamente. |
| Acerca de VeyraLife | Listo | Sección `/about` con guía de inicio y explicación de cada módulo: Resumen, Finanzas, Simulador, Agenda, Recompensas, Configuración, Guía y Administración. |
| Recomendaciones dinámicas | Listo | Reporte en vivo que cambia con saldos, deudas, presupuestos e inversiones. |
| Inversiones | Listo | Submenú dentro de Finanzas para CDT, Acciones y ETF con cálculos de rendimiento anual y proyecciones. |
| Calendario y rachas | Listo | Plantilla semanal por pilares, tareas diarias, check-in, ventana de gracia, puntos y multiplicadores. |
| Recompensas | Listo | Catálogo por niveles y canje validado contra puntos y presupuesto de ocio. |
| Tema claro/oscuro | Listo | Paleta `#091d36`, `#3a4e7a`, `#5e83ba`, `#c2d2e9`, `#f1f1f0`, preferencia guardada y respeto por el tema del sistema. |
| Idiomas | Listo | Selector English / Español / Português en toda la interfaz; preferencia local y en `users.settings.language`. |
| Diseño móvil | Listo | Navegación y formularios adaptados a celular, tarjetas en lugar de tablas, modales con scroll, botones táctiles y safe areas. |
| Caché Valkey | Listo | Dashboard, proyecciones, calendario, recompensas y candados anti-duplicado con invalidación al escribir. |
| VeyraLife Auto | Listo | Módulo vehicular: tanqueadas con rendimiento full-to-full, odómetro maestro, mantenimiento con repuestos y reglas, bóveda legal, llantas, hoja de vida en PDF, checklist y alertas. Integra bot de Telegram con confirmación inline, correo con Resend y OCR de facturas con NVIDIA NIM. |

---

## 2. Stack

| Capa | Tecnología |
| --- | --- |
| Backend | PHP 8.4, Laravel, Laravel Sanctum, PHPUnit, Pint |
| Base de datos | PostgreSQL 17 (`NUMERIC(15,2)` para dinero, `JSONB` para settings) |
| Caché / colas / sesiones | Valkey 8 (cliente `phpredis`) |
| Frontend | React 19, TypeScript, Vite, Tailwind CSS 4 |
| Datos en cliente | TanStack Query 5, Axios, React Router 7, Zod |
| IA | NVIDIA Build API compatible con OpenAI; modelo configurable con `NVIDIA_MODEL` |
| Infraestructura | Docker Compose (Alpine), Nginx 1.27, CI con GitHub Actions |

---

## 3. Arquitectura y entorno

```text
Navegador :5174 ── Vite (dev) ──proxy /api, /sanctum──► Nginx :8001 ──► PHP-FPM (app)
                                                              │
                                                              ├── PostgreSQL :5432
                                                              ├── Valkey :6379
                                                              └── worker (queue:work)
```

| Servicio | Puerto host | Variable |
| --- | --- | --- |
| API Laravel (Nginx) | `8001` | `APP_PORT` |
| Frontend Vite | `5174` | `VITE_PORT` |
| PostgreSQL | `5432` | `DB_PORT` |
| Valkey | `6379` | `VALKEY_PORT` |

> `8000` y `5173` están reservados para otra aplicación del host: no usarlos.

### Presupuesto de memoria (< 2 GB)

| Servicio | Límite por defecto | Variable |
| --- | --- | --- |
| `app` (PHP-FPM) | 512 MiB | `APP_MEM_LIMIT` |
| `worker` | 256 MiB | `WORKER_MEM_LIMIT` |
| `nginx` | 64 MiB | `NGINX_MEM_LIMIT` |
| `postgres` | 512 MiB | `POSTGRES_MEM_LIMIT` |
| `valkey` | 128 MiB | `VALKEY_MEM_LIMIT` |
| `node` (perfil `dev`) | 512 MiB | `NODE_MEM_LIMIT` |

Total por defecto: **1.984 MiB**. PHP-FPM usa máximo 5 workers (`docker/php/www.conf`), PHP `memory_limit = 256M`, PostgreSQL `shared_buffers=128MB` y Valkey `maxmemory 96mb` con `volatile-lru`.

---

## 4. Backend

```text
backend/
├── app/
│   ├── Http/Controllers/Api/V1/   # Auth, Settings, Finance, Investment, MonthlyPayment, Schedule, Rewards, Ai, AdminUser
│   ├── Models/                    # User + modelos de dominio
│   ├── Services/                  # Finance, DebtProjection, FinancialAdvisorAi, AiAssistant, InvestmentCalculation, FinanceRecommendation, CheckIn
│   └── Support/                   # Money, CacheKeys, SettingsDefaults, TextVectorizer
├── database/migrations/          # users + tablas de dominio
├── database/seeders/             # DatabaseSeeder, PersonalDataSeeder
├── routes/api.php                # API versionada en /api/v1
└── tests/                        # Feature + Unit
```

### API (`/api/v1`)

| Método | Ruta | Auth | Descripción |
| --- | --- | --- | --- |
| GET | `/health` | — | Healthcheck (`status`, `version`). |
| POST | `/auth/register`, `/auth/login` | — | Crear cuenta o iniciar sesión. |
| POST | `/auth/logout` | Sí | Cerrar sesión. |
| GET | `/me` | Sí | Usuario actual, rol, puntos, rachas y settings resueltos. |
| GET/PATCH | `/settings` | Sí | Leer y actualizar configuración validada. |
| GET | `/finance/dashboard` | Sí | Liquidez, flujo, deuda, presupuestos y cuentas (cacheado 300 s). |
| GET | `/finance/recommendations` | Sí | Reporte de recomendaciones calculado en vivo. |
| GET/POST | `/finance/accounts`, `/finance/budgets` | Sí | Alta de cuentas y categorías de presupuesto. |
| GET/POST | `/finance/debts` | Sí | Lista de deudas y alta de deuda. |
| PATCH/DELETE | `/finance/debts/{id}` | Sí | Actualizar o eliminar deuda. |
| GET | `/finance/debts/projection` | Sí | Proyección con los 5 métodos de deuda; incluye `freed_minimums` y `attack_pool` por mes. |
| PATCH | `/finance/debts/{id}/close-protocol` | Sí | Cerrar producto pagado y agendar tarea. |
| GET/POST | `/finance/transactions` | Sí | Historial y registro atómico de ingresos, gastos y pagos. |
| GET | `/finance/payment-methods` | Sí | Cuentas activas y tarjetas con crédito disponible. |
| GET | `/finance/monthly-check` | Sí | Chequeo de pagos recurrentes y cuotas; incluye `income_cycle`, `paydays` y la quincena (`paycheck`) de cada pago. |
| POST/PATCH/DELETE | `/finance/recurring-payments`, `/finance/recurring-payments/{id}` | Sí | Crear, actualizar o eliminar pagos recurrentes. En modo quincenal `paycheck` es obligatorio (`1` o `2`); en modo mensual queda nulo. |
| POST | `/finance/monthly-check/{id}/pay` | Sí | Pagar recurrente; con tarjeta crea plan de cuotas. |
| POST | `/finance/installment-plans/{id}/pay` | Sí | Pagar una cuota del plan. |
| GET/POST | `/finance/investments` | Sí | Listar o crear inversiones CDT, Acciones y ETF. |
| PATCH/DELETE | `/finance/investments/{id}` | Sí | Actualizar o eliminar una inversión. |
| POST | `/ai/onboarding/analyze`, `/ai/onboarding/commit` | Sí | Análisis y carga del perfil de onboarding. |
| POST | `/ai/guide/extract`, `/ai/guide/recommend` | Sí | Extracción por sección y recomendación de la Guía. |
| POST | `/ai/assistant` | Sí | Asistente operativo del dashboard: responde y aplica acciones. |
| GET | `/ai/assistant/history` | Sí | Historial del asistente del usuario. |
| GET | `/ai/history` | Sí | Últimos análisis de IA. |
| GET/POST | `/schedule/week-template` | Sí | Plantilla semanal. |
| GET | `/schedule/daily/{date}` | Sí | Tareas del día, puntos y racha. |
| POST | `/schedule/daily/{taskId}/toggle-check` | Sí | Check-in con Optimistic UI y candado. |
| GET/POST | `/schedule/pillars` | Sí | Pilares de vida. |
| GET | `/rewards/catalog` | Sí | Catálogo y elegibilidad de recompensas. |
| POST | `/rewards/redeem/{rewardId}` | Sí | Canje validado por puntos y presupuesto de ocio. |
| GET/POST | `/admin/users` | Super admin | Gestión de usuarios. |
| GET/PATCH/DELETE | `/admin/users/{user}` | Super admin | Detalle, edición y borrado. |
| POST | `/admin/users/{user}/reset-password` | Super admin | Restablecer contraseña. |
| POST | `/admin/users/{user}/toggle-active` | Super admin | Activar o desactivar usuario. |

### Configuración del usuario (`users.settings`)

```json
{
  "language": "es",
  "currency": "COP",
  "income_cycle": "biweekly",
  "paydays": [15, 30],
  "debt_strategy": "snowball",
  "pocket_budget": 240000,
  "extra_income_rule": { "debt_pct": 90, "leisure_pct": 10 },
  "points_by_level": [10, 25, 50, 100],
  "debt_engine": {
    "consolidation_threshold_ea": 22,
    "consolidation_rate_ea": 18,
    "max_projection_months": 600
  },
  "grace_window": { "enabled": true, "until": "10:00" },
  "streak": { "days": 7, "min_completion_pct": 80, "multiplier": 1.2 }
}
```

### Modelo de datos

Tablas de dominio: `financial_accounts`, `budget_categories`, `debts`, `transactions`, `life_pillars`, `schedule_templates`, `daily_tasks`, `rewards`, `reward_redemptions`, `ai_analyses`, `ai_assistant_messages`, `installment_plans`, `recurring_payments`, `recurring_payment_logs`, `investments`.

- Montos en `NUMERIC(15,2)` y `decimal:2` en modelos.
- `ai_assistant_messages` guarda `role`, `content`, `actions` (JSON) y `embedding` (vector JSON local).
- `recurring_payments` guarda `paycheck` (`1` primera quincena, `2` segunda quincena, `null` si el pago es mensual o no aplica). Al cambiar `income_cycle` a mensual se limpian las asignaciones.
- `investments` guarda tipo (`cdt`, `stocks`, `etf`), monto/tasa/plazo, cantidades y precios, dividendos, TER y meta.

---

## 5. Motor de inversiones

Rutas: **Finanzas → Inversiones** (`/finance/investments`). Los cálculos se hacen en backend con decimales (`bcmath`) y capitalización anual.

### CDT
- Entradas: capital, tasa anual EA (%), plazo en meses y meta opcional.
- Valor al vencimiento: `capital × (1 + tasa)^(meses / 12)`.
- Rendimiento anual estimado: `capital × tasa`.
- Tiempo a la meta: `ln(meta / capital) / ln(1 + tasa)` convertido a meses.

### Acciones
- Entradas: cantidad, precio de compra, precio actual, dividendo anual por acción y crecimiento anual esperado (%).
- Valor actual: `cantidad × precio actual`.
- Ganancia no realizada: `valor actual − invertido`.
- Dividendos anuales: `cantidad × dividendo`.
- Rendimiento anual total: crecimiento esperado + rendimiento por dividendo; proyección con capitalización anual.

### ETF
- Entradas: unidades, precio de compra, precio actual, rendimiento anual esperado (%) y TER (%).
- Costo anual: `valor actual × TER`.
- Rendimiento neto anual: `rendimiento esperado − TER`.
- Proyección: `valor actual × (1 + rendimiento neto)^años`.

Cada inversión devuelve valor actual, rendimiento anual estimado, proyección a 1/3/5 años y tiempo estimado a la meta.

---

## 6. Asistente IA, Guía y recomendaciones

### Asistente del dashboard
- Ubicado en **Resumen**; guarda historial y memoria vectorial por usuario.
- Acciones permitidas: `record_transaction`, `update_account`, `create_account`, `update_budget`, `create_budget`, `update_debt`, `create_debt`, `update_settings`, `create_recurring_payment`, `update_recurring_payment`, `delete_recurring_payment`, `pay_recurring`, `pay_installment`.
- **Cuenta obligatoria:** antes de registrar un movimiento o pago, la IA pregunta “¿De qué cuenta debita?” y lista las cuentas reales con su saldo. No elige una cuenta por defecto.
- **Datos reales:** cuando pregunta por cuentas, saldos, tarjetas o deudas, responde con los elementos registrados del usuario, sin ejemplos ni nombres inventados.
- **Quincenas:** si `settings.income_cycle` es `biweekly`, al crear o actualizar un pago recurrente exige `paycheck` (`1` o `2`); si no está claro pregunta por la quincena. En modo mensual ignora y limpia `paycheck`.
- **Ingresos vs saldo:** “me pagaron” crea un movimiento `income` y suma al saldo; “actualiza mi saldo a X” fija el saldo absoluto sin crear movimiento.
- **Deudas:** una deuda con saldo mayor a 0 siempre queda `active`; con saldo 0 pasa a `paid_off`.
- **Seguridad:** cada consulta y acción usa el `user_id` autenticado; no puede leer ni modificar datos de otros usuarios ni ejecutar acciones de administración.
- **Respuestas concretas:** el prompt exige respuestas directas y breves.
- Requiere `NVIDIA_API_KEY`; por defecto usa `NVIDIA_MODEL=nvidia/nemotron-3.5-lightning-30b-a3b` y desactiva razonamiento con `NVIDIA_ENABLE_THINKING=false`.

### Guía financiera con IA
- Borrador e historial por sección guardados en el navegador (`veyralife:guide:v3:{userId}`) y enviados como contexto en cada mensaje.
- No repite preguntas respondidas ni pide datos que ya están en el contexto.
- En ingresos reconoce primas/bonos y “mitad del salario en junio y diciembre”: calcula la mitad del salario mensual como prima/ingreso extraordinario.
- Si ya hay cargo e ingreso pero no se ha hablado de primas, pregunta obligatoriamente si recibe prima, bonificación o ingreso extraordinario.
- En el primer paso se elige **Mensual** o **Quincenal** con días de pago editables (por defecto 15 y 30); la IA también detecta frases como “me pagan quincenal los 15 y 30”.
- En **Pagos mensuales**, si es quincenal, cada pago exige **Primera** o **Segunda quincena**, la IA asigna según el contexto y se muestra el total por quincena y el estimado restante. Si es mensual no se pide quincena y se revisan los pagos del mes.
- Si mencionas el nombre de un gasto fijo o deuda ya registrados (por ejemplo “Nu” o “Arriendo”), el pago se vincula automáticamente con el nombre exacto, su monto registrado (`monthly_limit` o `min_payment`) y su categoría. Si falta un monto, la Guía pregunta y nunca inventa valores de ejemplo.
- Enlaces / secciones: Income, Monthly expenses, Debts, Available money, Monthly payments, Review and method.
- Cuando el perfil ya está cargado (`needs_onboarding = false`), la Guía muestra una pantalla de bloqueo, desaparece de la navegación y los endpoints `guide/extract`, `guide/recommend` y `onboarding/commit` responden `409`. El borrador local se elimina y el enlace de navegación se reemplaza por **Acerca de**.

### Recomendaciones dinámicas
- `GET /finance/recommendations` calcula avisos con los saldos actuales: flujo negativo, sin ingresos del mes, liquidez baja vs pagos mínimos, deuda de mayor tasa, uso de cupo de tarjetas, presupuestos en alerta, excedente para ahorrar/invertir, resumen del portafolio y, en modo quincenal, sobrecarga de una quincena frente al ingreso estimado por pago.
- Se muestran en **Resumen** y en **Finanzas → Resumen**, y se recalculan al registrar movimientos o cambios desde la IA.

---

## 7. Frontend

```text
frontend/src/
├── auth/AuthProvider.tsx          # sesión
├── components/                    # Layout, AuthShell, Preferences, FinanceSubnav, FinanceRecommendations, DashboardAssistant, ui
├── i18n/                          # proveedor y diccionarios EN/ES/PT
├── theme/                         # ThemeProvider
├── lib/                           # api, styles, types, format
├── pages/                         # Login, Register, Guide, Dashboard, Finance, FinanceInvestments, MonthlyCheckPanel, Simulator, Schedule, Rewards, Settings, AdminUsers
├── App.tsx
└── index.css                      # tokens Tailwind 4 y variables de tema
```

**Rutas:** `/login`, `/register` (públicas); `/guia`, `/`, `/finance`, `/finance/investments`, `/about`, `/simulator`, `/schedule`, `/rewards`, `/settings`, `/admin/users` (protegidas). `/onboarding` y `/advisor` redirigen a `/guia`. Al completar la Guía se redirige a `/about`.

**Finanzas como módulo principal:** submenú con Resumen, Movimientos, Cuentas, Presupuestos, Deudas, Chequeo mensual e Inversiones. Las secciones se navegan con `?section=` y las inversiones con `/finance/investments`.

**Tema e idioma:** tema claro/oscuro con paleta de la imagen de montaña y selector English / Español / Português persistente. El idioma también se guarda en `users.settings.language`.

**Mobile:** navegación horizontal, tarjetas en lugar de tablas, formularios apilados, botones de mínimo 44 px y modales con scroll.

---

## 8. Datos personales

`database/seeders/PersonalDataSeeder.php` carga un punto de partida idempotente para `sebasyolo2005@gmail.com` con cuentas, presupuestos, deudas, transacciones, pilares, 39 bloques semanales y recompensas. Se puede re-ejecutar sin duplicar datos.

Para crear un super admin:

```bash
docker compose exec app php artisan lifeos:super-admin admin@example.com --name="Super Admin"
```

---

## 9. Puesta en marcha

```bash
cp .env.example .env

# Backend
docker compose up -d app nginx postgres valkey
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose exec app php artisan db:seed --class=PersonalDataSeeder

# Configurar IA, correo y Telegram en backend/.env (ver backend/.env.example)
# APP_NAME=VeyraLife
# NVIDIA_API_KEY=...
# NVIDIA_MODEL=nvidia/nemotron-3.5-lightning-30b-a3b
# NVIDIA_VISION_MODEL=meta/llama-3.2-90b-vision-instruct
# NVIDIA_ENABLE_THINKING=false
# MAIL_MAILER=resend
# MAIL_FROM_ADDRESS=alertas@veyradev.uk
# MAIL_FROM_NAME="VeyraLife"
# RESEND_API_KEY=...
# TELEGRAM_BOT_TOKEN=...
# TELEGRAM_WEBHOOK_SECRET=...
# php artisan telegram:set-webhook --url=https://tu-dominio/api/v1/telegram/webhook

# Frontend dentro de Docker (Bun)
docker compose --profile dev up -d node
```

- API: <http://localhost:8001>
- Frontend: <http://localhost:5174>
- PostgreSQL: `localhost:5432` · Valkey: `localhost:6379`

---

## 10. Comandos y tests

```bash
# Backend
docker compose exec app php artisan test
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app ./vendor/bin/pint

# Frontend
docker compose exec node bun run typecheck
docker compose exec node bun run build
```

La suite backend cubre autenticación, settings, motor financiero, proyecciones de deuda, pagos recurrentes y cuotas, pagos quincenales por `paycheck`, bloqueo de la Guía cuando el perfil ya está cargado, asistente IA con acciones y memoria vectorial, aislamiento por usuario, recomendaciones dinámicas (incluida sobrecarga por quincena), inversiones, Guía con contexto y primas, vinculación de pagos con gastos y deudas registrados, calendario, recompensas, administración y seeder personal. La suite usa una base `lifeos_test`.

---

## 11. Convenciones

- **Parametrización total:** valores de negocio en `users.settings` o tablas de configuración.
- **Dinero:** `NUMERIC(15,2)` en PostgreSQL y decimales en PHP; nunca `float` para montos.
- **Código en inglés**, UI traducida a inglés, español y portugués; documentación de producto en español.
- **API versionada** en `/api/v1`.
- **Commits:** Conventional Commits.
- Reglas completas para agentes en [`AGENTS.md`](AGENTS.md).
