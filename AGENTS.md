# AGENTS.md

Guía para agentes que trabajen en este repositorio. **Leer estas reglas antes de cada tarea y respetarlas en todo cambio.**

## Contexto

VeyraLife es un monorepo con un backend Laravel (API) y un frontend React. Incluye el módulo vehicular **VeyraLife Auto** (combustible, mantenimiento, documentos legales, llantas y alertas) con integraciones de Telegram, correo con Resend y OCR multimodal con NVIDIA NIM. La especificación vigente es [`docs/product-spec-v2.md`](docs/product-spec-v2.md) (IA financiera, 5 métodos de deuda, calendario gamificado y recompensas); [`docs/product-spec.md`](docs/product-spec.md) queda como referencia de la V1.

## Reglas del proyecto

- **Parametrización total:** nada de valores de negocio quemados en código; todo sale de `users.settings` o de tablas de configuración.
- **Dinero:** usar `NUMERIC(15,2)` en PostgreSQL y decimales en PHP. Nunca `float` para montos.
- **Código en inglés:** clases, variables, rutas, commits y ramas. UI en inglés. Documentación de producto en español.
- **API versionada:** todos los endpoints nuevos van bajo `/api/v1`.
- **Caché:** las lecturas calientes usan Valkey con las llaves definidas en el spec y se invalidan al escribir.
- **Tests:** toda fórmula financiera y regla de negocio (check-in, rachas, canje) necesita test.
- **Puertos:** usar los puertos del `.env` (`APP_PORT=8001`, `VITE_PORT=5174`, `DB_PORT=5432`, `VALKEY_PORT=6379`). No usar `8000` ni `5173`: están ocupados por otra aplicación del host.
- **Docker:** el backend corre en contenedores; no asumir PHP ni Composer en el host.
- **Memoria:** el stack completo debe caber en 2 GB de RAM. Los límites están en `docker-compose.yml` y se ajustan con las variables `*_MEM_LIMIT` del `.env`.
- **Secretos:** no versionar `.env` ni credenciales reales; usar `.env.example` como plantilla.

## Puertos y entorno

| Servicio | Puerto host | Variable |
| --- | --- | --- |
| API Laravel (Nginx) | `8001` | `APP_PORT` |
| Frontend Vite | `5174` | `VITE_PORT` |
| PostgreSQL | `5432` | `DB_PORT` |
| Valkey | `6379` | `VALKEY_PORT` |

El frontend (`frontend/vite.config.ts`) hace proxy de `/api` y `/sanctum` hacia `http://127.0.0.1:8001` cuando Vite corre en el host, y hacia `http://nginx` cuando corre en el contenedor `node` (`VITE_API_PROXY_TARGET`, ya definido en `docker-compose.yml`).

## Presupuesto de memoria

| Servicio | Límite por defecto | Variable |
| --- | --- | --- |
| `app` (PHP-FPM) | 512 MiB | `APP_MEM_LIMIT` |
| `worker` | 256 MiB | `WORKER_MEM_LIMIT` |
| `scheduler` (solo prod) | 64 MiB | `SCHEDULER_MEM_LIMIT` |
| `nginx` | 64 MiB | `NGINX_MEM_LIMIT` |
| `postgres` | 512 MiB | `POSTGRES_MEM_LIMIT` |
| `valkey` | 128 MiB | `VALKEY_MEM_LIMIT` |
| `node` (perfil `dev`) | 512 MiB | `NODE_MEM_LIMIT` |

Suma por defecto: 1.984 MiB, por debajo del techo de 2 GB. PHP-FPM usa como máximo 5 workers (`docker/php/www.conf`), PHP tiene `memory_limit = 256M` y Valkey usa `maxmemory 96mb`.

## Herramientas de apoyo

- **CodeGraph:** el repo está indexado en `.codegraph/`. Antes de buscar o leer código, usar la herramienta MCP `codegraph_codegraph_explore` o `codegraph explore "<consulta>"`; tras cambios grandes, ejecutar `codegraph sync`.
- **Skills:** aplicar `laravel-best-practices` para cualquier cambio en `backend/`; aplicar `web-design-guidelines` y `frontend-design` para cambios de UI en `frontend/`.

## Estructura

- `backend/`: Laravel. Controladores en `app/Http/Controllers/Api/V1`, lógica en `app/Services`, modelos en `app/Models`.
- `frontend/`: React + TS. `src/pages`, `src/components`, `src/lib`, `src/hooks`.
- `docker/`: imágenes y configuración de Nginx/PHP.

## Comandos

No hay PHP ni Composer en el host: usar Docker.

```bash
docker compose up -d app nginx postgres valkey
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose exec app php artisan test
docker compose exec app php artisan migrate:fresh --seed

cd frontend
bun install
bun run dev
bun run typecheck
bun run build
```

## Flujo de trabajo

- `main` es producción y `dev` integración. Solo se mantienen esas dos ramas permanentes.
- Cada sprint se desarrolla en un worktree propio con rama `feat/<sprint>` que sale de `dev`; al integrar el sprint se elimina la rama temporal.
- Commits en formato Conventional Commits (`feat:`, `fix:`, `chore:`, `test:`, `docs:`).
- Antes de cerrar un sprint: `docker compose exec app php artisan test`, `bun run typecheck` y `bun run build` en verde.
