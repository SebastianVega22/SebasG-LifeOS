# AGENTS.md

Guía para agentes que trabajen en este repositorio.

## Contexto

LifeOS es un monorepo con un backend Laravel (API) y un frontend React. La fuente de verdad funcional es [`docs/product-spec.md`](docs/product-spec.md): módulos de finanzas, calendario gamificado, recompensas, esquema de base de datos, llaves de Valkey y endpoints.

## Reglas del proyecto

- **Parametrización total:** nada de valores de negocio quemados en código; todo sale de `users.settings` o de tablas de configuración.
- **Dinero:** usar `NUMERIC(15,2)` en PostgreSQL y decimales en PHP. Nunca `float` para montos.
- **Código en inglés:** clases, variables, rutas, commits y ramas. UI en inglés. Documentación de producto en español.
- **API versionada:** todos los endpoints nuevos van bajo `/api/v1`.
- **Caché:** las lecturas calientes usan Valkey con las llaves definidas en el spec y se invalidan al escribir.
- **Tests:** toda fórmula financiera y regla de negocio (check-in, rachas, canje) necesita test.

## Estructura

- `backend/`: Laravel. Controladores en `app/Http/Controllers/Api/V1`, lógica en `app/Services`, modelos en `app/Models`.
- `frontend/`: React + TS. `src/pages`, `src/components`, `src/lib`, `src/hooks`.
- `docker/`: imágenes y configuración de Nginx/PHP.

## Comandos

No hay PHP ni Composer en el host: usar Docker.

```bash
docker compose up -d app nginx postgres valkey
docker compose exec app composer install
docker compose exec app php artisan migrate
docker compose exec app php artisan test

cd frontend
npm install
npm run dev
npm run typecheck
npm run build
```

## Flujo de trabajo

- `main` es producción y `develop` integración.
- Cada sprint se desarrolla en un worktree propio con rama `feat/<sprint>` que sale de `develop`.
- Commits en formato Conventional Commits (`feat:`, `fix:`, `chore:`, `test:`, `docs:`).
- Antes de cerrar un sprint: `php artisan test`, `npm run typecheck` y `npm run build` en verde.
