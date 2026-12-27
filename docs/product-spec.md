# 🚀 VeyraLife: Plataforma Integral de Finanzas y Productividad Gamificada

**Documentación de Producto, Requerimientos Funcionales y Arquitectura Técnica**

**Stack Tecnológico:** Laravel (Última versión estable / PHP 8.4) • React 19 + TypeScript + Tailwind CSS • PostgreSQL 17 • Valkey 8 • Docker (Alpine) • GitHub Actions

---

## 1. Visión del Producto y Principios de Diseño

**VeyraLife** es una aplicación web multi-usuario diseñada bajo una filosofía **100% parametrizable**. Su propósito es eliminar la fricción en la toma de decisiones diarias conectando dos pilares fundamentales de la vida adulta:

1. **Control Financiero y Liquidación de Deudas:** Un motor matemático que calcula el flujo de caja libre real, proyecta la fecha exacta de libertad de deudas y controla el gasto emocional.
2. **Ejecución Diaria y Gamificación (RPG de Vida):** Un calendario semanal por bloques de tiempo donde cada hábito o tarea cumplida otorga puntos según su dificultad, permitiendo redimir **bonos de autosatisfacción** sin culpa y respetando el presupuesto financiero.

### Principios Core:
* **Parametrización Total:** Ningún valor viene quemado en código. Cada usuario define su moneda, frecuencia de pago, estrategia de deudas, áreas de vida, niveles de dificultad, puntajes y catálogo de recompensas.
* **Velocidad Extrema (Zero-Latency UX):** Uso de **Valkey** en memoria para lecturas instantáneas de rachas, puntos y tableros diarios, combinado con *Optimistic UI* en React.
* **Conexión Finanzas ↔ Disciplina:** Las recompensas que cuestan dinero validan automáticamente el saldo disponible en el presupuesto de ocio antes de poder ser redimidas.

---

## 2. Arquitectura Técnica e Infraestructura

### 2.1 Diagrama de Contenedores (Docker Compose)
* **`app` (`php:8.4-fpm-alpine`):** Backend Laravel con `OPcache` habilitado y extensión `phpredis` conectada a Valkey.
* **`nginx` (`nginx:1.27-alpine`):** Proxy inverso de alto rendimiento.
* **`postgres` (`postgres:17-alpine`):** Base de datos relacional principal. Se elige PostgreSQL por su manejo estricto de tipos `NUMERIC(15,2)` para evitar errores de redondeo financiero y campos `JSONB` para configuraciones dinámicas por usuario.
* **`valkey` (`valkey/valkey:8-alpine`):** Almacén en memoria *open-source* (compatible con protocolo Redis) utilizado para:
  * `CACHE_STORE`: Tableros semanales activos, saldo de puntos y métricas del dashboard.
  * `SESSION_DRIVER`: Sesiones de usuario ultrarrápidas.
  * `QUEUE_CONNECTION`: Procesamiento asíncrono de cierres mensuales, recálculo de proyecciones y notificaciones.
* **`node` (`node:22-alpine`):** Entorno de compilación Vite + React 19 + TypeScript.

### 2.2 Flujo de Trabajo en GitHub
* **Ramas:** `main` (producción), `develop` (integración), `feat/finance-engine`, `feat/gamified-calendar`, `feat/rewards-store`.
* **CI/CD (GitHub Actions):** Ejecución automática de migraciones en entorno de pruebas, tests unitarios de fórmulas financieras (`Pest`) y verificación de tipos TypeScript (`tsc --noEmit`) en cada Pull Request.

---

## 3. MÓDULO 1: ORGANIZADOR DE FINANZAS (Motor de Flujo de Caja)

### 3.1 Requerimientos Funcionales (RF-FIN)

* **RF-FIN-01 (Onboarding y Parametrización):** El usuario puede configurar su moneda (`COP`, `USD`, `EUR`, etc.), ciclo de ingresos (`mensual`, `quincenal`), regla de distribución de ingresos extraordinarios (ej. `80% a deuda / 20% a disfrute`) y tope de gasto de bolsillo mensual.
* **RF-FIN-02 (Gestión de Cuentas y Liquidez):** Registro de cuentas reales (Nómina, Efectivo, Ahorros/Cooperativa) con actualización automática de saldo al registrar transacciones.
* **RF-FIN-03 (Inventario de Deudas Parametrizable):** Permite registrar créditos bancarios, tarjetas de crédito, créditos de cooperativa y deudas informales/familiares. Cada obligación define:
  * Saldo inicial y saldo actual.
  * Tasa de interés (E.A. o M.V.).
  * Cuota mínima mensual y día de corte/pago.
  * Indicador `is_flexible` (permite ajustar cuota temporalmente sin mora, ej. deuda familiar).
  * Indicador `keep_after_payoff` (`true` = conservar producto limpio al llegar a `$0`; `false` = disparar protocolo de cancelación y paz y salvo).
* **RF-FIN-04 (Motor de Proyección y Liquidación):** Simulador automático que ordena las deudas según la estrategia elegida por el usuario:
  * **Bola de Nieve (`snowball`):** Prioriza liquidar el saldo más pequeño primero para liberar flujo de caja mensual rápido (*efecto cascada*).
  * **Avalancha (`avalanche`):** Prioriza la tasa de interés más alta para minimizar el costo financiero total.
* **RF-FIN-05 (Registro Rápido de Movimientos):** Registro de ingresos fijos, ingresos extraordinarios (primas/bonos), gastos fijos recurrentes, gastos variables diarios y abonos a capital.
* **RF-FIN-06 (Alertas Inteligentes):**
  * Alerta de *Congelamiento de Tarjeta* cuando una tarjeta marcada para cancelación está en proceso de pago.
  * Alerta de *Desviación de Presupuesto* cuando el gasto variable alcanza el `80%` y `100%` del límite configurado.
  * Checklist automático de cierre (solicitar paz y salvo y verificar intereses residuales al siguiente corte) cuando una deuda con `keep_after_payoff = false` llega a `$0`.

### 3.2 Fórmulas y Lógica Matemática Core

1. **Flujo Libre Operativo:**
   $$\text{Flujo Libre} = \sum \text{Ingresos Fijos} - \left( \sum \text{Gastos Fijos} + \sum \text{Cuotas Mínimas Activas} \right)$$

2. **Poder de Ataque a Deudas (`AttackPower`):**
   $$\text{Poder de Ataque} = \max\left(0,\ \text{Flujo Libre} - \text{Presupuesto Bolsillo/Supervivencia}\right)$$

3. **Efecto Cascada (Mes $t$):**
   Cuando una deuda $i$ alcanza $\text{Saldo}_i = 0$ en el mes $t$:
   $$\text{Poder de Ataque}_{t+1} = \text{Poder de Ataque}_t + \text{Cuota Mínima}_i$$

---

## 4. MÓDULO 2: CRONOGRAMA SEMANAL PARA SER EL MEJOR (Agenda Gamificada)

### 4.1 Requerimientos Funcionales (RF-CAL)

* **RF-CAL-01 (Pilares de Vida Parametrizables):** El usuario crea sus propias áreas de enfoque (ej. *Trabajo, Idiomas/Inglés B2, Entrenamiento, Desarrollo Profesional, Streaming/Contenido, Finanzas*) asignando un color, ícono y meta de horas semanales.
* **RF-CAL-02 (Plantilla de Semana Ideal):** Interfaz tipo calendario semanal (*drag & drop* o selección de franja) donde el usuario diseña su rutina base recurrente por bloques horarios (`start_time` - `end_time`) para cada día de la semana (Lunes a Domingo).
* **RF-CAL-03 (Motor de Dificultad y Puntos):** Cada bloque o tarea tiene asignado un nivel de dificultad parametrizable por el usuario:
  * **Nivel 1 — Rutina Base (ej. 10 pts):** Hábitos rápidos de baja fricción (grabar clip diario, registrar gastos, lectura corta).
  * **Nivel 2 — Disciplina Media (ej. 25 pts):** Requiere concentración sostenida (1h de estudio de idioma, sesión de stream).
  * **Nivel 3 — Alto Esfuerzo (ej. 50 pts):** Alta exigencia física o mental (entrenamiento completo, 2h de estudio técnico profundo).
  * **Nivel 4 — Hito Crítico / Rana del Día (ej. 100 pts):** Tarea prioritaria de alto impacto.
* **RF-CAL-04 (Check-in Diario y Reglas de Integridad):**
  * Vista diaria ("Hoy") con listado cronológico y botón de **Check** interactivo.
  * Al marcar una tarea como completada, suma los puntos inmediatamente a la billetera del usuario (`wallet_points`) y actualiza su progreso semanal en Valkey.
  * **Candado Anti-Trampa:** No se permite marcar tareas de fechas futuras. Las tareas de un día solo pueden marcarse ese mismo día o dentro de una ventana de gracia parametrizable (ej. hasta las `10:00 AM` del día siguiente).
* **RF-CAL-05 (Sistema de Rachas y Multiplicadores):**
  * Si el usuario cumple un porcentaje mínimo de sus bloques diarios (ej. $\ge 80\%$, configurable), mantiene su **Racha Activa (`streak_days`)**.
  * Al completar 7 días consecutivos de racha, se activa un **Multiplicador de Puntos** (ej. `1.2x`) durante la siguiente semana.
* **RF-CAL-06 (Tareas Únicas / Ad-hoc):** Permite agregar tareas puntuales fuera de la plantilla recurrente (ej. *"Preparar examen B2"* o *"Editar video semanal"*).

### 4.2 Tienda de Recompensas / Bonos de Autosatisfacción (RF-REW)

* **RF-REW-01 (Catálogo Personalizado):** El usuario define sus propios premios agrupados por niveles de costo en puntos:
  * *Bonos Rápidos (150 - 300 pts):* Café especial, 1h libre de videojuegos, postre.
  * *Bonos Intermedios (500 - 900 pts):* Salida social / cita de fin de semana, pedir domicilio, tarde libre total.
  * *Bonos Mayores (1.500 - 3.000 pts):* Compra de ropa/accesorios, mejora de setup, escapada de fin de semana.
* **RF-REW-02 (Validación Cruzada con Finanzas):**
  * Cada recompensa puede tener un `financial_cost` asociado (`$0` si es gratuita, o un valor monetario si implica gasto).
  * Al intentar redimir una recompensa con `financial_cost > 0`, el sistema verifica que el usuario tenga tanto los **puntos suficientes** como **saldo disponible en el rubro de Ocio/Recompensas** del Módulo de Finanzas.
  * Al confirmar el canje, descuenta los puntos de `wallet_points` y genera automáticamente el gasto pre-aprobado en el Módulo Financiero.

---

## 5. Diseño de Base de Datos (PostgreSQL 17)

### 5.1 Tablas Core y Parametrización
* **`users`**: `id`, `name`, `email`, `password`, `wallet_points` (int, default 0), `current_streak` (int, default 0), `longest_streak` (int, default 0), `settings` (`JSONB`: moneda, estrategia deudas, valores de puntos por nivel, ventana de gracia, multiplicador de racha).

### 5.2 Tablas del Módulo Financiero
* **`financial_accounts`**: `id`, `user_id`, `name`, `type` (`checking`, `savings`, `cash`), `balance` (`NUMERIC(15,2)`), `is_active`.
* **`budget_categories`**: `id`, `user_id`, `name`, `type` (`fixed_expense`, `variable_expense`, `leisure_rewards`), `monthly_limit` (`NUMERIC(15,2)`), `alert_pct` (int, default 80).
* **`debts`**: `id`, `user_id`, `name`, `creditor_type` (`bank`, `neobank`, `cooperative`, `family`), `initial_balance` (`NUMERIC(15,2)`), `current_balance` (`NUMERIC(15,2)`), `interest_rate_ea` (`NUMERIC(5,2)`), `min_payment` (`NUMERIC(15,2)`), `due_day` (smallint), `is_flexible` (boolean), `keep_after_payoff` (boolean), `priority_order` (int), `status` (`active`, `paid_off`, `closed`).
* **`transactions`**: `id`, `user_id`, `account_id`, `category_id` (nullable), `debt_id` (nullable), `type` (`income`, `expense`, `debt_payment`, `transfer`), `amount` (`NUMERIC(15,2)`), `transaction_date` (date), `description`, `is_extraordinary` (boolean).

### 5.3 Tablas del Módulo de Cronograma y Gamificación
* **`life_pillars`**: `id`, `user_id`, `name`, `color_hex`, `icon`, `weekly_target_minutes` (int).
* **`schedule_templates`**: `id`, `user_id`, `pillar_id`, `title`, `day_of_week` (0-6), `start_time` (time), `end_time` (time), `difficulty_level` (1-4), `custom_points` (int, nullable), `is_frog` (boolean - tarea crítica del día), `is_active` (boolean).
* **`daily_tasks`**: `id`, `user_id`, `template_id` (nullable), `pillar_id`, `title`, `task_date` (date), `start_time` (time, nullable), `end_time` (time, nullable), `difficulty_level` (1-4), `points_value` (int), `status` (`pending`, `completed`, `skipped`), `completed_at` (timestamp, nullable).
* **`rewards`**: `id`, `user_id`, `title`, `description`, `tier` (`small`, `medium`, `major`), `points_cost` (int), `financial_cost` (`NUMERIC(15,2)`, default 0), `is_active` (boolean).
* **`reward_redemptions`**: `id`, `user_id`, `reward_id`, `transaction_id` (nullable), `points_spent` (int), `redeemed_at` (timestamp), `status` (`redeemed`, `used`).

---

## 6. Arquitectura de Caché en Valkey 8

Para garantizar tiempos de respuesta instantáneos, se definen las siguientes llaves en Valkey:

| Llave Valkey | Tipo | TTL | Propósito |
| :--- | :--- | :--- | :--- |
| `user:{id}:dashboard:summary` | Hash | 15 min | Flujo libre mensual, poder de ataque, puntos actuales y racha. Se invalida al crear transacción o marcar check. |
| `user:{id}:tasks:{YYYY-MM-DD}` | JSON String | 24 hrs | Lista de tareas del día con estado y puntaje para carga instantánea de la vista diaria. |
| `user:{id}:debt:projection` | JSON String | 1 hr | Tabla calculada mes a mes de liquidación de deudas (se invalida al modificar deudas o ingresos). |
| `user:{id}:streak:lock:{YYYY-MM-DD}` | String | 48 hrs | Bandera idempotente para evitar sumar doble racha en un mismo día. |

---

## 7. Endpoints Principales de la API (Laravel)

### Finanzas (`/api/v1/finance`)
* `GET /dashboard` — Resumen de liquidez, flujo libre, poder de ataque y estado de presupuestos.
* `GET /debts/projection?strategy=snowball|avalanche` — Simulación mes a mes de liquidación de deudas y fecha estimada de libertad.
* `POST /transactions` — Registra ingreso, gasto o abono a deuda (actualiza saldos y dispara alertas si aplica).
* `PATCH /debts/{id}/close-protocol` — Ejecuta el checklist de cancelación (paz y salvo) de productos con `keep_after_payoff = false`.

### Cronograma y Gamificación (`/api/v1/schedule`)
* `GET /week-template` — Obtiene la plantilla semanal configurada por pilares.
* `POST /week-template` — Crea o actualiza bloques recurrentes en el calendario.
* `GET /daily/{date}` — Lista las tareas del día (instanciando automáticamente desde la plantilla si aún no existen).
* `POST /daily/{taskId}/toggle-check` — Marca/desmarca completado, calcula puntos (aplicando multiplicadores de racha), actualiza Valkey y retorna el nuevo saldo de puntos.

### Recompensas (`/api/v1/rewards`)
* `GET /catalog` — Lista bonos disponibles indicando cuáles son redimibles según puntos actuales y saldo financiero disponible.
* `POST /redeem/{rewardId}` — Valida puntos + presupuesto de ocio, descuenta puntos, registra transacción financiera si aplica y entrega el bono.

---

## 8. Roadmap de Implementación (Sprints)

* **Sprint 1 — Cimientos e Infraestructura:**
  * Configuración de `docker-compose.yml` (PHP 8.4, Nginx, PostgreSQL 17, Valkey 8, Node 22).
  * Inicialización de repositorio GitHub, autenticación de usuarios y pantalla de **Parametrización Global** (`settings` JSONB).
* **Sprint 2 — Motor Financiero:**
  * CRUD de cuentas, presupuestos y deudas.
  * Implementación del servicio `DebtProjectionService` (Bola de nieve / Avalancha) y dashboard financiero en React.
* **Sprint 3 — Calendario Semanal y Check-in:**
  * Constructor visual de semana ideal por pilares de vida.
  * Vista diaria con *Optimistic UI* para marcar checks, cálculo de puntos en Valkey y contador de rachas.
* **Sprint 4 — Tienda de Bonos y Analítica Avanzada:**
  * Tienda de recompensas con validación cruzada contra el rubro de ocio financiero.
  * Gráficas de evolución patrimonial, tasa de cumplimiento semanal por pilar y exportación de reportes.