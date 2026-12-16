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
| Frontend base | ✅ Listo | Login, registro, dashboard y ajustes; design system propio y responsive. |
| Motor financiero (API) | ⏳ Pendiente | Falta el CRUD de cuentas/presupuestos/deudas/transacciones y los endpoints de dashboard y proyección. |
| IA financiera (NVIDIA Build) | ⏳ Pendiente | Falta `FinancialAdvisorAiService`, el onboarding “Cuéntame de ti” y el registro en `ai_analyses`. |
| Calendario y check-in (API) | ⏳ Pendiente | Falta instanciar el día desde la plantilla, toggle de tareas, puntos y rachas. |
| Recompensas (API) | ⏳ Pendiente | Falta catálogo, canje y validación puntos + presupuesto de ocio. |
| Caché Valkey | ⏳ Pendiente | Las llaves del spec todavía no se usan; Valkey ya está disponible (cache, sesiones y colas). |
| Vistas React restantes | ⏳ Pendiente | Finanzas, calendario semanal/diario y tienda de bonos. |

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
| PATCH | `/api/v1/settings` | ✔ | Actualización parcial validada. |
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
├── components/                  # Layout, AuthShell, ProtectedRoute, LoadingScreen
├── lib/                         # api (axios), styles (design system), types
├── pages/                       # Login, Register, Dashboard, Settings
├── App.tsx                      # rutas y providers
└── index.css                    # tema Tailwind 4
```

**Rutas:** `/login`, `/register` (públicas) y `/` y `/settings` (protegidas por `ProtectedRoute`).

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

- **Backend:** 35 tests / 164 aserciones con PHPUnit. Cubren autenticación, settings (incluidas las 5 estrategias y `debt_engine`), el seeder personal, las relaciones de `daily_tasks` / `reward_redemptions` y el motor de proyección con sus 5 métodos.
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

1. **Motor financiero V2:** endpoints `/api/v1/finance` (dashboard, proyección de los 5 métodos, CRUD de deudas y transacciones, protocolo de cierre) sobre `DebtProjectionService`, que ya está implementado y probado.
2. **IA financiera:** `FinancialAdvisorAiService` contra NVIDIA Build, onboarding “Cuéntame de ti”, previsualización editable y persistencia atómica en `ai_analyses`.
3. **Calendario y check-in:** instanciar `daily_tasks` desde `schedule_templates`, toggle con cálculo de puntos y rachas, vista diaria con optimistic UI.
4. **Recompensas:** catálogo, canje con validación cruzada (puntos + presupuesto de ocio) y registro en `reward_redemptions`.
5. **Caché:** implementar las llaves de Valkey del spec (`user:{id}:dashboard:summary`, `tasks:{date}`, `debt:projection`, `streak:lock:{date}`).
6. **Producción:** build estático del frontend servido por Nginx, colas con worker dedicado y despliegue del stack en el servidor.
