# LifeOS

Plataforma integral de finanzas personales y productividad gamificada: motor de flujo de caja y liquidación de deudas, calendario semanal por bloques con puntos, rachas y tienda de recompensas con validación cruzada contra el presupuesto de ocio.

La especificación funcional y técnica completa vive en [`docs/product-spec.md`](docs/product-spec.md).

## Stack

- **Backend:** Laravel (PHP 8.4) como API en `/api/v1`, PostgreSQL 17, Valkey 8 (cache, sesiones y colas).
- **Frontend:** React 19 + TypeScript + Tailwind CSS + Vite.
- **Infraestructura:** Docker Compose (Alpine) y GitHub Actions.

## Estructura

```text
.
├── backend/                  # Laravel API
├── frontend/                 # React 19 SPA
├── docker/
│   ├── php/Dockerfile
│   └── nginx/default.conf
├── docs/product-spec.md      # Especificación de producto y arquitectura
├── docker-compose.yml
└── .github/workflows/ci.yml
```

## Requisitos

- Docker Desktop con Docker Compose.
- Node.js 22+ (solo si se ejecuta el frontend fuera de Docker).
- Git.

No se necesita PHP ni Composer en la máquina: todo el backend corre en contenedores.

## Puesta en marcha

```bash
cp .env.example .env

# Backend
docker compose up -d app nginx postgres valkey
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate

# Frontend (opción local, recomendada para HMR)
cd frontend
npm install
npm run dev
```

- API: <http://localhost:8000>
- Healthcheck: <http://localhost:8000/up>
- Frontend dev: <http://localhost:5173>

También se puede levantar el frontend en el contenedor `node`:

```bash
docker compose --profile dev up node
```

## Comandos útiles

```bash
# Backend
docker compose exec app php artisan test
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app ./vendor/bin/pint

# Frontend
cd frontend
npm run typecheck
npm run build
```

## Tests

El backend usa una base de datos separada (`lifeos_test`) para no tocar los datos de desarrollo. En un volumen nuevo se crea automáticamente desde `docker/postgres/init.sql`; si el volumen ya existía, créala una vez:

```bash
docker compose exec postgres createdb -U lifeos lifeos_test
docker compose exec app php artisan test
```

## Flujo de ramas y worktrees

- `main`: producción.
- `develop`: integración.
- Una rama por sprint (`feat/foundations`, `feat/finance-engine`, `feat/gamified-calendar`, `feat/rewards-store`) desarrollada en su propio worktree.
- Cada sprint entra por Pull Request a `develop`; `develop` se promueve a `main` al cerrar el sprint.

## CI

`.github/workflows/ci.yml` ejecuta en cada push y Pull Request:

- Backend: instalación de dependencias, migraciones contra PostgreSQL 17 y `php artisan test`.
- Frontend: `npm ci`, `npm run typecheck` y `npm run build`.
