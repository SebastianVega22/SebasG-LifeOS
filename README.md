# LifeOS

Sistema operativo personal para **finanzas y disciplina diaria**: motor de flujo de caja y liquidación de deudas, calendario semanal gamificado por pilares de vida, rachas y tienda de recompensas con validación cruzada contra el presupuesto de ocio.

Monorepo con backend Laravel (API) y frontend React. La especificación de la V1 está en [`docs/product-spec.md`](docs/product-spec.md) y la **especificación vigente de la V2** (IA financiera, 5 métodos de deuda, onboarding conversacional) en [`docs/product-spec-v2.md`](docs/product-spec-v2.md); este README describe **cómo está construido el proyecto a día de hoy** (diciembre 2026).

---

## 1. Estado actual

| Módulo | Estado | Detalle |
| --- | --- | --- |
| Infraestructura Docker | ✅ Listo | PHP-FPM 8.4, Nginx, PostgreSQL 17, Valkey 8, Node 22 (perfil dev) con presupuesto de < 2 GB de RAM. |
| Autenticación | ✅ Listo | Registro, login, logout y `me` con Laravel Sanctum (cookies SPA + CSRF). |
| Parametrización global (`users.settings`) | ✅ Listo | Lectura/actualización validada con defaults; la UI de ajustes está completa. |
| Esquema de datos | ✅ Listo | 10 tablas de dominio con claves foráneas, índices y modelos Eloquent con relaciones. |
| Datos personales | ✅ Listo | `PersonalDataSeeder` idempotente con cuentas, presupuestos, deudas, transacciones, pilares, cronograma y recompensas. |
| Motor de deudas V2 | ✅ Listo | `DebtProjectionService` con los 5 métodos (bola de nieve, avalancha, tsunami, CFI y consolidación) y proyección mes a mes en `decimal`. |
| Frontend V2 | ✅ Listo | Overview, Finance (con Monthly check), Simulator, Schedule, Rewards, Guía por pasos y Settings; design system propio y responsive. |
| Motor financiero (API) | ✅ Listo | `/api/v1/finance`: dashboard, deudas rankeadas, proyección por método, cuentas, presupuestos, transacciones con cuenta o tarjeta de crédito, cuotas, pagos recurrentes, check mensual y protocolo de cierre. |
| IA financiera (NVIDIA Build) | ✅ Listo | `FinancialAdvisorAiService` con extracción por secciones de la Guía, recomendación de método con fallback determinista y validación local del JSON; requiere `NVIDIA_API_KEY` para responder. |
| Calendario y check-in (API) | ✅ Listo | Plantilla semanal, instanciación diaria desde `schedule_templates`, toggle, ventana de gracia, puntos y rachas con bloqueo idempotente en Valkey. |
| Recompensas (API) | ✅ Listo | Catálogo, canje con validación cruzada de puntos y presupuesto de ocio, y registro automático del gasto. |
| Caché Valkey | ✅ Listo | `CacheKeys` implementa `user:{id}:dashboard:summary`, `debt:projection:{strategy}`, `tasks:{date}`, `schedule:week`, `rewards:catalog` y `streak:lock:{date}`, con invalidación al escribir. |

---

## 2. Stack

| Capa | Tecnología |
| --- | --- |
| Backend | PHP 8.4 · Laravel 13.45 · Laravel Sanctum 4 (auth SPA) · PHPUnit 12 · Pint |
| Base de datos | PostgreSQL 17 (`NUMERIC(15,2)` para dinero, `JSONB` para settings) |
| Caché / colas / sesiones | Valkey 8 (compatible Redis, cliente `phpredis`) |
| Frontend | React 19 · TypeScript 7 · Vite 8 · Tailwind CSS 4 |
| Datos en el cliente | TanStack Query 5 · Axios · React Router 7 · Zod |
| Infraestructura | Docker Compose (Alpine), Nginx 1.27, CI con GitHub Actions |

---

## 3. Arquitectura

```text
Navegador :5174 ──► Vite (dev) ──proxy /api, /sanctum──► Nginx :8001 ──► PHP-FPM (app)
                                                                          │
                                          PostgreSQL :5432 ◄──────────────┤
                                          Valkey :6379 ◄──────────────────┘
                                          worker (queue:work)
```

- **Nginx** sirve `backend/public` y pasa PHP a `app:9000`.
- **Vite** corre en el contenedor `node` (perfil `dev`) y hace proxy de `/api` y `/sanctum`.
- **worker** ejecuta `php artisan queue:work` con reinicio a los 128 MB.
- **Valkey** se usa como `CACHE_STORE`, `SESSION_DRIVER` y `QUEUE_CONNECTION`.

### Puertos

| Servicio | Puerto host | Variable |
| --- | --- | --- |
| API Laravel (Nginx) | `8001` | `APP_PORT` |
| Frontend Vite | `5174` | `VITE_PORT` |
| PostgreSQL | `5432` | `DB_PORT` |
| Valkey | `6379` | `VALKEY_PORT` |

> `8000` y `5173` están ocupados por otra aplicación del host: no usarlos.

### Presupuesto de memoria (< 2 GB)

| Servicio | Límite por defecto | Variable |
| --- | --- | --- |
| `app` (PHP-FPM) | 512 MiB | `APP_MEM_LIMIT` |
| `worker` | 256 MiB | `WORKER_MEM_LIMIT` |
| `nginx` | 64 MiB | `NGINX_MEM_LIMIT` |
| `postgres` | 512 MiB | `POSTGRES_MEM_LIMIT` |
| `valkey` | 128 MiB | `VALKEY_MEM_LIMIT` |
| `node` (perfil `dev`) | 512 MiB | `NODE_MEM_LIMIT` |

Total por defecto: **1.984 MiB**. Ajustes asociados: PHP-FPM con 5 workers como máximo (`docker/php/www.conf`), PHP `memory_limit = 256M`, PostgreSQL `shared_buffers=128MB` y Valkey `maxmemory 96mb` con `volatile-lru`.

---

## 4. Backend

### Estructura

```text
backend/
├── app/
│   ├── Http/Controllers/Api/V1/   # AuthController, SettingsController
│   ├── Http/Resources/            # UserResource
│   ├── Models/                    # User + 10 modelos de dominio
│   └── Support/SettingsDefaults.php
├── database/
│   ├── migrations/                # users + 10 tablas de dominio
│   ├── seeders/                   # DatabaseSeeder, PersonalDataSeeder
│   └── factories/
├── routes/api.php                 # API versionada en /api/v1
└── tests/                         # Feature (API, seeders, modelos) y Unit
```

### API (`/api/v1`)

| Método | Ruta | Auth | Descripción |
| --- | --- | --- | --- |
| GET | `/api/v1/health` | — | Healthcheck JSON (`status`, `version`). |
| POST | `/api/v1/auth/register` | — | Crea usuario y devuelve sesión. |
| POST | `/api/v1/auth/login` | — | Inicia sesión (Sanctum SPA). |
| POST | `/api/v1/auth/logout` | ✔ | Cierra la sesión actual. |
| GET | `/api/v1/me` | ✔ | Usuario autenticado + settings resueltos. |
| GET | `/api/v1/settings` | ✔ | Configuración con defaults aplicados. |
| PATCH | `/api/v1/settings` | ✔ | Actualización parcial validada (incluye `debt_engine`). |
| POST | `/api/v1/finance/accounts`, `/api/v1/finance/budgets` | ✔ | Alta de cuentas y categorías de presupuesto. |
| GET | `/api/v1/finance/dashboard` | ✔ | Liquidez, flujo mensual, attack power, presupuestos y snapshot de deuda (cacheado 300 s). |
| GET/POST | `/api/v1/finance/debts` | ✔ | Deudas ordenadas con su rank de proyección y alta de deuda. |
| GET/PATCH/DELETE | `/api/v1/finance/debts/{id}` | ✔ | Edición y borrado de deuda. |
| GET | `/api/v1/finance/debts/projection` | ✔ | Proyección para `strategy` (5 métodos) y `attack_power` opcionales. |
| PATCH | `/api/v1/finance/debts/{id}/close-protocol` | ✔ | Cierra un producto pagado y agenda la tarea de cancelación. |
| GET/POST | `/api/v1/finance/transactions` | ✔ | Últimos 50 movimientos y registro atómico de ingreso/gasto/abono; un gasto puede pagarse con `account_id` o con `card_id` + `installments`. |
| GET | `/api/v1/finance/payment-methods` | ✔ | Cuentas activas y tarjetas de crédito vinculadas a deudas con su crédito disponible. |
| GET | `/api/v1/finance/monthly-check` | ✔ | Check mensual: plantillas recurrentes con estado pagado del mes y cuotas de planes activos. |
| POST/DELETE | `/api/v1/finance/recurring-payments` | ✔ | Alta y baja de pagos recurrentes (recibos, suscripciones, cuotas de deuda). |
| POST | `/api/v1/finance/monthly-check/{id}/pay` | ✔ | Marca un pago como pagado; con tarjeta recibe `installments` y crea el plan de cuotas. |
| POST | `/api/v1/finance/installment-plans/{id}/pay` | ✔ | Paga una cuota del plan desde una cuenta y avanza el plan. |
| POST | `/api/v1/ai/guide/extract` | ✔ | Ayudante opcional por sección (income, expenses, debts, accounts, payments) con JSON estricto y preguntas de aclaración. |
| POST | `/api/v1/ai/guide/recommend` | ✔ | Genera resumen, método recomendado, justificación y primera acción a partir del perfil estructurado; guarda en `ai_analyses`. |
| POST | `/api/v1/ai/onboarding/chat` | ✔ | Entrevista conversacional anterior (se conserva por compatibilidad). |
| POST | `/api/v1/ai/onboarding/analyze` | ✔ | Analiza el relato con NVIDIA Build, normaliza y guarda en `ai_analyses` (503 sin key). |
| POST | `/api/v1/ai/onboarding/commit` | ✔ | Aplica la previsualización editada a cuentas, presupuestos y deudas (una sola vez). |
| GET | `/api/v1/ai/history` | ✔ | Últimos 20 análisis con método recomendado y estado. |
| GET/POST | `/api/v1/schedule/week-template` | ✔ | Consulta y reemplazo de la plantilla semanal. |
| GET | `/api/v1/schedule/daily/{date}` | ✔ | Día con tareas auto-instanciadas, puntos, racha y ventana de gracia. |
| POST | `/api/v1/schedule/daily/{taskId}/toggle-check` | ✔ | Marca/desmarca con multiplicador de racha, wallet y refresco de caché. |
| GET/POST | `/api/v1/schedule/pillars` | ✔ | Pilares de vida del usuario. |
| GET | `/api/v1/rewards/catalog` | ✔ | Catálogo con puntos, ocio disponible y elegibilidad por recompensa. |
| POST | `/api/v1/rewards/redeem/{rewardId}` | ✔ | Canje validado por puntos + presupuesto de ocio con gasto automático. |
| GET | `/sanctum/csrf-cookie` | — | Cookie CSRF para el flujo SPA. |
| GET | `/up` | — | Healthcheck de Laravel. |

### Configuración del usuario (`users.settings`, JSONB)

Todas las reglas de negocio son parametrizables; `SettingsDefaults` define el punto de partida y el PATCH valida cada campo.

```json
{
  "currency": "COP",
  "income_cycle": "monthly",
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

| Tabla | Campos principales |
| --- | --- |
| `users` | `name`, `email`, `password`, `wallet_points`, `current_streak`, `longest_streak`, `settings` (JSONB). |
| `ai_analyses` | `raw_story`, `summary_message`, `recommended_method` (una de las 5 estrategias), `method_reason`, `first_action`, `extracted_payload` (JSONB), `is_applied`, `created_at`. |
| `financial_accounts` | `name`, `type` (checking/savings/cash), `balance NUMERIC(15,2)`, `is_active`. |
| `budget_categories` | `name`, `type` (fixed_expense/variable_expense/leisure_rewards), `monthly_limit`, `alert_pct`. |
| `debts` | `name`, `creditor_type` (bank/neobank/cooperative/family/informal), `initial_balance`, `current_balance`, `interest_rate_ea`, `min_payment`, `due_day`, `emotional_stress_level` (1-5), `is_flexible`, `keep_after_payoff`, `priority_order`, `status`. |
| `transactions` | `account_id`, `category_id`, `debt_id`, `type` (income/expense/debt_payment/transfer), `amount`, `transaction_date`, `description`, `is_extraordinary`. |
| `life_pillars` | `name` (único por usuario), `color_hex`, `icon`, `weekly_target_minutes`. |
| `schedule_templates` | `pillar_id`, `title`, `day_of_week` (0-6), `start_time`, `end_time`, `difficulty_level` (1-4), `custom_points`, `is_frog`, `is_active`. |
| `daily_tasks` | `template_id`, `pillar_id`, `title`, `task_date`, `start_time`, `end_time`, `difficulty_level`, `points_value`, `status` (pending/completed/skipped), `completed_at`. |
| `rewards` | `title`, `description`, `tier` (small/medium/major), `points_cost`, `financial_cost`, `is_active`. |
| `reward_redemptions` | `reward_id`, `transaction_id`, `points_spent`, `redeemed_at`, `status` (redeemed/used). |

Convenciones del esquema: montos en `NUMERIC(15,2)` y casteados a `decimal:2` en los modelos; importes siempre positivos y el signo lo define `type`; borrado en cascada desde el usuario y `restrictOnDelete` en `rewards` para no perder historial de canjes.

---

## 5. Frontend

```text
frontend/src/
├── auth/AuthProvider.tsx        # sesión, login, registro, logout
├── components/                  # Layout, AuthShell, ProtectedRoute, LoadingScreen, ui (PageHeader, Section, Badge, Stat, Progress, EmptyState)
├── lib/                         # api (axios), styles (design system), types, format (moneda, fechas, etiquetas de estrategia)
├── pages/                       # Login, Register, GuidePage (Guía de 6 pasos), Dashboard, Finance + MonthlyCheckPanel, Simulator, Schedule, Rewards, Settings
├── App.tsx                      # rutas y providers
└── index.css                    # tema Tailwind 4
```

**Rutas:** `/login`, `/register` (públicas) y `/guia`, `/`, `/finance`, `/simulator`, `/schedule`, `/rewards`, `/settings` (protegidas por `ProtectedRoute`). Si el usuario aún no tiene cuentas, presupuestos ni deudas, tras el login aterriza en `/guia`; `/onboarding` y `/advisor` redirigen allí.

**Design system** (tokens en `index.css`, clases en `lib/styles.ts`):

- Tipografía IBM Plex Sans, jerarquía clara y cifras tabulares para dinero/puntos.
- Paleta sobria: papel `#f4f5f1`, tinta `#18231d`, marca verde `#1f5a49`, acento ámbar `#9a5f19`.
- Componentes reutilizables: `inputClass`, `primaryButtonClass`, `secondaryButtonClass`, `panelClass`, `cardClass`, mensajes de error/éxito.
- Accesibilidad: skip link, `focus-visible` global, `aria-live` en errores, `aria-label` en iconos y respeto a `prefers-reduced-motion`.
- Responsive: sidebar fija en escritorio, header + nav desplazable en móvil.

---

## 6. Datos personales

`database/seeders/PersonalDataSeeder.php` carga el punto de partida real:

- Usuario **`sebasyolo2005@gmail.com`** (contraseña inicial: el mismo correo).
- 3 cuentas, 5 categorías de presupuesto, 5 deudas priorizadas, 3 transacciones de diciembre.
- 7 pilares de vida, 39 bloques semanales (7/7/7/7/5/3/3, con una "rana" por día) y 5 recompensas.

Es idempotente (`firstOrCreate` con claves naturales): se puede re-ejecutar sin duplicar ni sobrescribir saldos ya ajustados. `DatabaseSeeder` lo invoca, así que `migrate:fresh --seed` levanta todo.

---

## 7. Puesta en marcha

```bash
cp .env.example .env

# Backend
docker compose up -d app nginx postgres valkey
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose exec app php artisan db:seed --class=PersonalDataSeeder

# Frontend dentro de Docker (recomendado para no instalar Node)
docker compose --profile dev up -d node
```

- API: <http://localhost:8001>
- Healthcheck: <http://localhost:8001/up>
- Frontend: <http://localhost:5174>
- PostgreSQL: `localhost:5432` · Valkey: `localhost:6379`

El frontend también puede correr en el host (`cd frontend && npm install && npm run dev`); en ese caso Vite apunta a `http://127.0.0.1:8001` y dentro de Docker a `http://nginx` (`VITE_API_PROXY_TARGET`).

---

## 8. Comandos

```bash
# Backend
docker compose exec app php artisan test
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app php artisan db:seed --class=PersonalDataSeeder
docker compose exec app ./vendor/bin/pint

# Frontend
docker compose exec node npm run typecheck
docker compose exec node npm run build
```

---

## 9. Tests

- **Backend:** 75 tests / 417 aserciones con PHPUnit. Cubren autenticación, settings (incluidas las 5 estrategias y `debt_engine`), el seeder personal, las relaciones de `daily_tasks` / `reward_redemptions`, el motor de proyección con sus 5 métodos, los endpoints de finanzas, compras con tarjeta en cuotas, pagos recurrentes y check mensual, la Guía por secciones (extracción y recomendación con HTTP fakeado y fallback), el onboarding anterior, el calendario/check-in y el canje de recompensas.
- La suite usa una base separada `lifeos_test` (se crea sola en un volumen nuevo desde `docker/postgres/init.sql`).
- **CI** (`.github/workflows/ci.yml`): en cada push a `main`/`develop` y en cada PR corre migraciones + tests del backend contra PostgreSQL 17 y Valkey 8, y `npm ci` + `typecheck` + `build` en el frontend.

---

## 10. Convenciones

- **Parametrización total:** ningún valor de negocio quemado; sale de `users.settings` o de tablas de configuración.
- **Dinero:** `NUMERIC(15,2)` en PostgreSQL y decimales en PHP; nunca `float`.
- **Código en inglés**, UI en inglés, documentación de producto en español.
- **API versionada** en `/api/v1`.
- **Ramas:** `main` (producción) y `dev` (integración, publicada como `develop` en origin). Cada sprint vive en un worktree con rama `feat/<sprint>` que sale de `dev`.
- **Commits:** Conventional Commits (`feat:`, `fix:`, `chore:`, `test:`, `docs:`).
- Reglas completas para agentes en [`AGENTS.md`](AGENTS.md).

---

## 11. Próximos pasos

1. **IA financiera en producción:** añadir `NVIDIA_API_KEY` real al entorno del backend y probar el onboarding contra el proveedor.
2. **CRUD completo en UI:** edición/borrado de deudas, cuentas y categorías desde Finance y gestión del catálogo de recompensas (hoy el backend de deudas soporta PATCH/DELETE y el catálogo se crea por seed).
3. **Optimistic UI en rewards:** confirmación inmediata del saldo de puntos al canjear, como ya ocurre en el check-in diario.
4. **Producción:** build estático del frontend servido por Nginx, colas con worker dedicado y despliegue del stack en el servidor.
