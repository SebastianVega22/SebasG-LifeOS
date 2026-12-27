# 🚀 VeyraLife V2: Plataforma Integral de Finanzas, IA Financiera y Productividad Gamificada

**Especificación Técnica, Requerimientos Funcionales y Arquitectura V2**

**Stack Tecnológico:** Laravel 12 (PHP 8.4) • React 19 + TypeScript + Tailwind CSS • PostgreSQL 17 • Valkey 8 • NVIDIA Build API (`meta/llama-3.3-70b-instruct`) • Docker (Alpine) • GitHub Actions

---

## 1. Evolución de V1 a V2 (¿Qué hay de nuevo?)

La versión 2 transforma **VeyraLife** de una herramienta de registro manual a un **copiloto financiero y de hábitos impulsado por IA**, manteniendo la filosofía 100% parametrizable y la velocidad de respuesta en milisegundos.

| Capacidad | V1 (Base) | V2 (Actual) |
| :--- | :--- | :--- |
| **Onboarding Financiero** | Formularios manuales tabla por tabla. | **Onboarding Conversacional con IA ("Cuéntame de ti"):** El usuario relata su situación en lenguaje natural y la IA estructura, valida y guarda los datos automáticamente en PostgreSQL. |
| **Estrategia de Deudas** | Limitado a 2 métodos (Bola de nieve / Avalancha). | **Motor de 5 Métodos Avanzados:** Bola de Nieve, Avalancha, Tsunami, Cash-Flow Index (CFI) y Consolidación Estratégica, con selección recomendada por IA según el contexto emocional y matemático. |
| **Simulador y Proyección** | Cálculo estático de cuotas. | **Simulador Interactivo Multi-Escenario:** Comparativa en tiempo real entre los 5 métodos, simulación de ingresos extraordinarios (primas/bonos) y checklist automático de cierre/cancelación de productos. |
| **Agenda y Gamificación** | Bloques semanales con puntos y rachas. | **Calendario RPG + Tienda de Bonos con Validación Cruzada:** Mantiene el sistema de puntos por dificultad y rachas, conectando directamente el canje de recompensas con el presupuesto real de ocio. |

---

## 2. Arquitectura Técnica e Infraestructura

### 2.1 Topología de Contenedores (`docker-compose.yml`)
* **`app` (`php:8.4-fpm-alpine`):** API REST en `/api/v1` con `OPcache` activo, cliente HTTP optimizado para NVIDIA Build y extensión `phpredis`.
* **`nginx` (`nginx:1.27-alpine`):** Proxy inverso con `fastcgi_read_timeout 60s` configurado para soportar inferencias de IA sin cortes de conexión.
* **`postgres` (`postgres:17-alpine`):** Persistencia relacional con precisión estricta `NUMERIC(15,2)` y columnas `JSONB` para configuraciones y logs de análisis de IA.
* **`valkey` (`valkey/valkey:8-alpine`):** Caché en memoria, manejo de sesiones, colas de trabajo asíncronas y bloqueo idempotente de rachas diarias.
* **`node` (`node:22-alpine`):** Entorno de desarrollo y compilación Vite para React 19 + TypeScript.

### 2.2 Integración con NVIDIA Build API
* **Endpoint Base:** `https://integrate.api.nvidia.com/v1/chat/completions` (compatible con estándar OpenAI).
* **Modelo Principal:** `qwen/qwen4-35b-a3b` (configurado con `temperature: 0.2` y `response_format: { "type": "json_object" }` para extracción determinística). El antiguo `meta/llama-3.3-70b-instruct` fue retirado por NVIDIA Build (HTTP 410) y los modelos gratuitos cambian de disponibilidad; el modelo se parametriza con `NVIDIA_MODEL`.
* **Seguridad:** La `NVIDIA_API_KEY` reside exclusivamente en el backend (`backend/.env` -> `config/services.php`), nunca expuesta al cliente React.

---

## 3. MÓDULO 1 (V2): MOTOR FINANCIERO E INTELIGENCIA ARTIFICIAL

### 3.1 Los 5 Métodos de Reducción de Deuda
El motor matemático y la IA evalúan el contexto del usuario para recomendar e implementar cualquiera de estas 5 estrategias:

1. **Bola de Nieve (`snowball`)**
   * **Regla de ordenamiento:** `current_balance ASC` (de menor a mayor saldo).
   * **Cuándo lo recomienda la IA:** Flujo de caja mensual ajustado, múltiples deudas pequeñas/medianas o necesidad de victorias rápidas en los primeros 60–90 días para liberar cuotas mensuales.
2. **Avalancha (`avalanche`)**
   * **Regla de ordenamiento:** `interest_rate_ea DESC` (de mayor a menor tasa de interés).
   * **Cuándo lo recomienda la IA:** Margen de liquidez saludable y deudas con tasas muy dispares (ej. tarjetas de crédito al límite de usura vs. créditos de cooperativa). Minimiza el costo total de intereses.
3. **Tsunami (`tsunami`)**
   * **Regla de ordenamiento:** `emotional_stress_level DESC, is_informal DESC` (impacto emocional/relacional primero).
   * **Cuándo lo recomienda la IA:** Deudas con familiares, amigos, préstamos informales o compromisos con codeudor que generan estrés interpersonal o riesgo inmediato, incluso si su tasa de interés es `0%`.
4. **Cash-Flow Index / Índice de Eficiencia (`cash_flow_index`)**
   * **Fórmula:** $\text{CFI} = \frac{\text{Saldo Total}}{\text{Cuota Mínima Mensual}}$. Ordena por `CFI ASC`.
   * **Cuándo lo recomienda la IA:** Usuarios en déficit mensual o con margen libre menor al `10%` de sus ingresos que necesitan liberar oxígeno mensual inmediato atacando la deuda que más cuota exige por cada peso debido.
5. **Consolidación Estratégica (`consolidation`)**
   * **Mecánica:** Agrupa deudas con tasa superior a un umbral (ej. `> 22% E.A.`) bajo una sola obligación de tasa baja (ej. crédito de cooperativa o compra de cartera).
   * **Cuándo lo recomienda la IA:** Múltiples tarjetas rotativas activas con intereses altos y acceso comprobado a una línea de crédito más económica, acompañado de bloqueo preventivo de los cupos liberados.

### 3.2 Flujo de Onboarding Conversacional con IA ("Cuéntame de ti")

#### Requerimientos Funcionales (RF-AI)
* **RF-AI-01 (Entrada Libre Conversacional):** Pantalla inicial guiada con preguntas disparadoras (*"¿Cuánto ganas al mes o quincena?", "¿Qué deudas o tarjetas tienes y cuánto pagas?", "¿Cuáles son tus gastos fijos y compromisos familiares?"*) donde el usuario escribe libremente su realidad financiera.
* **RF-AI-02 (Análisis y Estructuración Determinística):** El backend envía el relato a NVIDIA Build (`FinancialAdvisorAiService`), el cual:
  1. Extrae ingresos fijos, ingresos extraordinarios próximos (primas/bonos), gastos fijos y cada deuda individual con su saldo, cuota, tasa estimada y naturaleza (bancaria, cooperativa, familiar).
  2. Calcula el flujo libre real y evalúa los 5 métodos.
  3. Genera un **resumen ejecutivo concreto** en español claro y selecciona el método óptimo con su justificación y primera acción inmediata.
* **RF-AI-03 (Previsualización Editable):** Antes de tocar la base de datos, React renderiza una tarjeta con el diagnóstico de la IA, el método recomendado y una tabla editable con los montos detectados para que el usuario valide o ajuste cualquier cifra.
* **RF-AI-04 (Persistencia Transaccional Atómica):** Al confirmar (*"Ya tengo tu análisis, guardar en mis tablas"*), un endpoint ejecuta `DB::transaction()` guardando el perfil financiero, cuentas, categorías de presupuesto, deudas priorizadas y el registro histórico del diagnóstico en `ai_analyses`, invalidando la caché en Valkey.
* **RF-AI-05 (Re-evaluación Periódica):** El usuario puede volver a invocar al asesor IA en cualquier momento (ej. tras recibir un aumento salarial o una prima) para recalibrar la estrategia.

### 3.3 Fórmulas Core del Motor Financiero
* **Flujo Libre Operativo:**
  $$\text{Flujo Libre} = \sum \text{Ingresos Fijos} - \left( \sum \text{Gastos Fijos} + \sum \text{Cuotas Mínimas Activas} \right)$$
* **Poder de Ataque a Deudas (`AttackPower`):**
  $$\text{Poder de Ataque} = \max\left(0,\ \text{Flujo Libre} - \text{Presupuesto Bolsillo}\right)$$
  En la proyección mensual, el fondo de ataque de cada mes es $\text{AttackPower} + \text{cuotas mínimas liberadas}$: al pagar una deuda, su cuota mínima completa se suma al poder de ataque de los meses siguientes. El timeline expone `freed_minimums` y `attack_pool` y el simulador muestra la liquidez liberada.
* **Protocolo de Cierre de Productos (`keep_after_payoff = false`):**
  Cuando una tarjeta o crédito marcado para cancelación llega a `$0`, el sistema activa automáticamente una tarea prioritaria en el calendario del usuario: *"Solicitar paz y salvo, cancelar producto y verificar ausencia de intereses residuales al siguiente corte"*.

---

## 4. MÓDULO 2 (V2): CRONOGRAMA SEMANAL PARA SER EL MEJOR

### 4.1 Requerimientos Funcionales (RF-CAL)
* **RF-CAL-01 (Pilares de Vida Parametrizables):** Áreas configurables por usuario (ej. *Trabajo Core, Inglés B2, Entrenamiento, Curso Carrera, Streaming, Documentar Día, Finanzas*) con color, ícono y meta de minutos semanales.
* **RF-CAL-02 (Plantilla de Semana Ideal):** Calendario semanal recurrente por franjas horarias (`00:00` – `23:59`, Lunes a Domingo) con soporte para tareas críticas del día (*"Rana del día"* / `is_frog`).
* **RF-CAL-03 (Escala de Dificultad y Puntos):**
  * **Nivel 1 — Rutina Base (`10 pts`):** Hábitos rápidos de baja fricción (ej. grabar clip diario, registrar gastos).
  * **Nivel 2 — Disciplina Media (`25 pts`):** Concentración sostenida (ej. bloque de trabajo profundo, directo/stream, podcast en inglés).
  * **Nivel 3 — Alto Esfuerzo (`50 pts`):** Alta exigencia física o mental (ej. entrenamiento de fuerza, clase/práctica de inglés, estudio técnico).
  * **Nivel 4 — Hito Crítico (`100 pts`):** Sesiones de estudio profundo de fin de semana o entregas clave.
* **RF-CAL-04 (Check-in con Optimistic UI y Candado Anti-Trampa):**
  * Al marcar el check de una tarea en React, los puntos se suman instantáneamente en pantalla mientras se sincroniza con PostgreSQL y Valkey.
  * Solo se permite marcar tareas del día en curso o dentro de una ventana de gracia configurable (ej. hasta las `10:00 AM` del día siguiente).
* **RF-CAL-05 (Rachas y Multiplicadores):** Cumplir $\ge 80\%$ de los bloques del día mantiene la racha activa (`current_streak`). Completar 7 días seguidos activa un multiplicador (`1.2x`) sobre los puntos ganados la siguiente semana.

### 4.2 Tienda de Bonos de Autosatisfacción (`RF-REW`)
* **Catálogo Parametrizable:** Recompensas creadas por el usuario divididas por niveles (`small`, `medium`, `major`) con costo en puntos (`points_cost`) y costo financiero opcional (`financial_cost`).
* **Validación Cruzada Finanzas ↔ Puntos:** Si `financial_cost > 0`, el sistema verifica que existan **puntos suficientes** Y **saldo disponible en el presupuesto de Ocio/Recompensas**. Al redimir, descuenta los puntos y registra automáticamente el gasto en el módulo financiero.

---

## 5. Esquema de Base de Datos V2 (PostgreSQL 17)

### 5.1 Tablas Core y Diagnóstico IA
* **`users`**: `id`, `name`, `email`, `password`, `wallet_points` (int, default 0), `current_streak` (int, default 0), `longest_streak` (int, default 0), `settings` (`JSONB`).
* **`ai_analyses`** *(Nuevo en V2)*: `id`, `user_id`, `raw_story` (text), `summary_message` (text), `recommended_method` (varchar: `snowball`, `avalanche`, `tsunami`, `cash_flow_index`, `consolidation`), `method_reason` (text), `first_action` (text), `extracted_payload` (`JSONB`), `is_applied` (boolean), `created_at`.

### 5.2 Tablas Módulo Financiero
* **`financial_accounts`**: `id`, `user_id`, `name`, `type` (`checking`, `savings`, `cash`), `balance` (`NUMERIC(15,2)`), `is_active` (boolean).
* **`budget_categories`**: `id`, `user_id`, `name`, `type` (`fixed_expense`, `variable_expense`, `leisure_rewards`), `monthly_limit` (`NUMERIC(15,2)`), `alert_pct` (int, default 80).
* **`debts`**: `id`, `user_id`, `name`, `creditor_type` (`bank`, `neobank`, `cooperative`, `family`, `informal`), `initial_balance` (`NUMERIC(15,2)`), `current_balance` (`NUMERIC(15,2)`), `interest_rate_ea` (`NUMERIC(5,2)`), `min_payment` (`NUMERIC(15,2)`), `due_day` (smallint, nullable), `emotional_stress_level` (smallint, 1-5, default 1) *(Nuevo en V2)*, `is_flexible` (boolean), `keep_after_payoff` (boolean), `priority_order` (int), `status` (`active`, `paid_off`, `closed`).
* **`transactions`**: `id`, `user_id`, `account_id`, `category_id` (nullable), `debt_id` (nullable), `type` (`income`, `expense`, `debt_payment`, `transfer`), `amount` (`NUMERIC(15,2)`), `transaction_date` (date), `description`, `is_extraordinary` (boolean).

### 5.3 Tablas Módulo Cronograma y Gamificación
* **`life_pillars`**: `id`, `user_id`, `name`, `color_hex`, `icon`, `weekly_target_minutes` (int).
* **`schedule_templates`**: `id`, `user_id`, `pillar_id`, `title`, `day_of_week` (0-6), `start_time` (time), `end_time` (time), `difficulty_level` (1-4), `custom_points` (int, nullable), `is_frog` (boolean), `is_active` (boolean).
* **`daily_tasks`**: `id`, `user_id`, `template_id` (nullable), `pillar_id`, `title`, `task_date` (date), `start_time` (time, nullable), `end_time` (time, nullable), `difficulty_level` (1-4), `points_value` (int), `status` (`pending`, `completed`, `skipped`), `completed_at` (timestamp, nullable).
* **`rewards`**: `id`, `user_id`, `title`, `description`, `tier` (`small`, `medium`, `major`), `points_cost` (int), `financial_cost` (`NUMERIC(15,2)`, default 0), `is_active` (boolean).
* **`reward_redemptions`**: `id`, `user_id`, `reward_id`, `transaction_id` (nullable), `points_spent` (int), `redeemed_at` (timestamp), `status` (`redeemed`, `used`).

---

## 6. Contratos de API REST (`/api/v1`)

### 6.1 Onboarding y Asesoría IA (`/api/v1/ai`)
* `POST /onboarding/analyze` — Recibe `{ "story": "..." }`, consulta NVIDIA Build y retorna el diagnóstico, método recomendado (de los 5) y los datos estructurados para previsualización.
* `POST /onboarding/commit` — Recibe el payload revisado por el usuario, ejecuta la transacción en PostgreSQL, guarda en `ai_analyses` e invalida caché en Valkey.
* `GET /history` — Lista análisis previos de IA para comparar evolución financiera.

### 6.2 Finanzas (`/api/v1/finance`)
* `GET /dashboard` — Retorna liquidez, flujo libre, poder de ataque, estrategia activa y estado de presupuestos (cacheado en Valkey `user:{id}:dashboard:summary`).
* `GET /debts/projection?strategy={method}` — Simula mes a mes la liquidación usando cualquiera de los 5 métodos (`snowball`, `avalanche`, `tsunami`, `cash_flow_index`, `consolidation`).
* `POST /transactions` — Registra movimientos y actualiza saldos de cuentas/deudas.
* `PATCH /debts/{id}/close-protocol` — Marca como cerrado definitivamente un producto con `keep_after_payoff = false`.
* `GET /monthly-check` — Revisión mensual con `income_cycle`, `paydays` y la quincena (`paycheck`) de cada pago recurrente.
* `POST/PATCH /recurring-payments`, `PATCH/DELETE /recurring-payments/{id}` — Gestión de pagos recurrentes; en modo quincenal `paycheck` (`1` o `2`) es obligatorio y en modo mensual queda nulo.

### 6.3 Cronograma y Recompensas (`/api/v1/schedule` y `/api/v1/rewards`)
* `GET /schedule/week-template` & `POST /schedule/week-template` — Gestión de la plantilla semanal ideal.
* `GET /schedule/daily/{date}` — Tareas del día (auto-instanciadas desde plantilla si no existen).
* `POST /schedule/daily/{taskId}/toggle-check` — Marca/desmarca completado, aplica multiplicador de racha, actualiza `wallet_points` y refresca Valkey.
* `GET /rewards/catalog` & `POST /rewards/redeem/{rewardId}` — Consulta y canje de bonos con validación cruzada de puntos y saldo de ocio.

---

## 7. Roadmap de Desarrollo V2

1. **Sprint 1 — Cimientos & Perfil Usuario:** Docker Compose (PHP 8.4, Postgres 17, Valkey 8, Node 22), autenticación Sanctum, migraciones base y Seeder personal (`PersonalDataSeeder`).
2. **Sprint 2 — Motor Financiero & Los 5 Métodos:** Implementación de `DebtProjectionService` soportando los 5 algoritmos de ordenamiento, CRUD de deudas/transacciones y dashboard financiero en React.
3. **Sprint 3 — Integración IA (NVIDIA Build):** Implementación de `FinancialAdvisorAiService`, flujo conversacional *"Cuéntame de ti"*, pantalla de revisión editable y persistencia atómica.
4. **Sprint 4 — Calendario Semanal RPG & Tienda de Bonos:** Constructor de semana ideal, vista diaria con *Optimistic UI*, motor de rachas en Valkey y tienda de recompensas conectada al presupuesto de ocio.
---

## 8. Actualización implementada (diciembre 2026)

### 8.1 Asistente IA operativo en el Dashboard

* **Ubicación:** tarjeta de chat en la vista principal (`/`) con historial persistente y memoria vectorial por usuario (`ai_assistant_messages`).
* **Acciones reales:** registrar ingresos, gastos y pagos de deuda; pagar recibos recurrentes y cuotas; crear, actualizar y eliminar pagos recurrentes; crear y actualizar cuentas, presupuestos, deudas y configuración.
* **Cuenta obligatoria:** si el usuario no indica de qué cuenta debita un movimiento o pago, la IA pregunta **"¿De qué cuenta debita?"** y lista únicamente las cuentas activas registradas con su saldo. El backend rechaza cualquier movimiento sin cuenta explícita; nunca usa una cuenta por defecto.
* **Datos reales en respuestas:** las preguntas sobre cuentas, saldos, deudas o tarjetas devuelven los elementos reales del usuario con sus cifras exactas. No se permiten ejemplos, "por ejemplo", "etc." ni nombres inventados.
* **Ingresos vs saldo:** los ingresos se registran con `record_transaction` tipo `income` y suman al saldo de la cuenta. "Actualiza mi saldo a X" usa `update_account` como saldo absoluto y no crea un ingreso.
* **Estado de deudas:** toda deuda con saldo pendiente mayor a 0 queda automáticamente en `active`; al llevarla a 0 pasa a `paid_off`.
* **Seguridad y alcance:** todas las consultas, snapshots y acciones se limitan al `user_id` autenticado. El asistente no puede consultar ni modificar otros usuarios ni ejecutar acciones administrativas (usuarios, roles, contraseñas o configuración global).
* **Memoria vectorial:** cada mensaje se guarda con un vector normalizado de unigramas y bigramas; las consultas recuperan los fragmentos más relevantes por similitud coseno. Cada turno incluye además el estado financiero actual (cuentas, presupuestos, deudas, pagos recurrentes, cuotas y movimientos recientes).
* **Concisión:** el prompt exige respuestas concretas y directas, con máximo 40 palabras o una lista corta.
* **Proveedor:** NVIDIA Build API; modelo por defecto `nvidia/nemotron-3.5-lightning-30b-a3b`, razonamiento desactivado por defecto (`NVIDIA_ENABLE_THINKING=false`) y timeout configurable.

### 8.2 Recomendaciones dinámicas

Endpoint `GET /api/v1/finance/recommendations`. El reporte se calcula en vivo con el estado actual y se muestra en **Resumen** y en **Finanzas → Resumen**. Reglas implementadas:

* Flujo de caja negativo del mes.
* Sin ingresos registrados en el mes.
* Liquidez menor a los pagos mínimos mensuales.
* Deuda con mayor tasa de interés.
* Tarjeta de crédito con mayor utilización de cupo.
* Presupuestos que alcanzaron su porcentaje de alerta.
* Ausencia de deudas activas.
* Excedente disponible para ahorro o inversión (poder de ataque).
* Resumen del portafolio de inversiones y rendimiento anual proyectado.
* Sobrecarga de una quincena en modo `biweekly`: suma de pagos asignados contra el ingreso mensual estimado dividido entre dos.

Las recomendaciones se invalidan/refrescan al registrar movimientos, pagos o cambios hechos por la IA o desde inversiones.

### 8.3 Módulo de inversiones (submenú de Finanzas)

**Estructura de navegación:** Finanzas es el módulo principal y contiene el submenú: Resumen, Movimientos, Cuentas, Presupuestos, Deudas, Chequeo mensual e **Inversiones** (`/finance/investments`).

**Tabla `investments`:** `user_id`, `name`, `type` (`cdt`, `stocks`, `etf`), `principal`, `annual_rate`, `term_months`, `quantity`, `purchase_price`, `current_price`, `annual_dividend`, `expected_growth_rate`, `expected_return_rate`, `expense_ratio`, `target_amount`, `start_date`, `notes`.

Cálculos con capitalización anual y aritmética decimal (`bcmath`):

* **CDT:** `VF = capital × (1 + tasa)^(meses / 12)`; rendimiento anual = `capital × tasa`; interés total = `VF - capital`; tiempo a la meta = `ln(meta / capital) / ln(1 + tasa)` en meses.
* **Acciones:** invertido = `cantidad × precio compra`; valor actual = `cantidad × precio actual`; ganancia no realizada = `valor actual - invertido`; dividendos anuales = `cantidad × dividendo`; rendimiento total anual = crecimiento esperado + rendimiento por dividendo; proyección con capitalización anual.
* **ETF:** invertido y valor actual por unidades y precios; costo anual = `valor actual × TER`; rendimiento neto = `esperado - TER`; proyección con capitalización anual usando el rendimiento neto.

Cada inversión devuelve rendimiento anual estimado, valor actual, ganancia no realizada, proyecciones a 1, 3 y 5 años y tiempo estimado a la meta.

### 8.4 Experiencia de usuario

* **Tema claro/oscuro:** variables CSS con paleta `#091d36`, `#3a4e7a`, `#5e83ba`, `#c2d2e9`, `#f1f1f0`; persistencia en el navegador y respeto por la preferencia del sistema.
* **Idiomas:** inglés, español y portugués en toda la interfaz, con persistencia en el navegador y en `users.settings.language`.
* **Móvil:** tablas convertidas en tarjetas, modales con scroll, objetivos táctiles de 44 px, inputs de 16 px para evitar zoom en iOS, safe areas y navegación horizontal deslizable.
* **Super admin:** panel `/admin/users` para gestionar usuarios, roles, estado y contraseñas.
* **Finanzas:** secciones separadas y navegables mediante submenú, con formularios de registro de movimientos, deudas, cuentas y presupuestos en sus propias secciones.
* **Acerca de VeyraLife:** página `/about` con guía de inicio y tarjetas por módulo (Resumen, Finanzas con enlaces a sus secciones, Simulador, Agenda, Recompensas, Configuración, Guía y Administración para super admin).

### 8.5 Endpoints agregados en esta actualización

* `GET /api/v1/finance/recommendations`
* `GET /api/v1/finance/investments`
* `POST /api/v1/finance/investments`
* `PATCH /api/v1/finance/investments/{id}`
* `DELETE /api/v1/finance/investments/{id}`
* `POST /api/v1/ai/assistant`
* `GET /api/v1/ai/assistant/history`
* `GET /api/v1/admin/users` y CRUD/reinicio/activación de usuarios bajo `/api/v1/admin/users`

### 8.6 Guía financiera: contexto y primas

* El borrador de la Guía y el historial de cada sección se guardan en el navegador por usuario (`veyralife:guide:v3:{userId}`) y se envían al backend junto con el contexto actual de la sección.
* El asistente de la Guía no repite preguntas ya respondidas ni solicita datos que ya están en el contexto o historial.
* En la sección de ingresos detecta primas, bonificaciones o "mitad del salario en junio y diciembre": calcula la mitad del salario mensual y la registra como ingreso extraordinario/prima.
* Si ya hay cargo e ingreso mensual pero no se ha mencionado prima o bono, la Guía pregunta obligatoriamente si recibe prima, bonificación o ingreso extraordinario.
* En el primer paso se elige si el pago es **mensual** o **quincenal**; si es quincenal se editan los dos días de pago (por defecto 15 y 30). La IA también detecta "me pagan quincenal los 15 y 30".
* En **Pagos mensuales**, los pagos mencionados se vinculan automáticamente con los gastos fijos, deudas y tarjetas de los pasos anteriores usando el nombre exacto, el monto registrado (`monthly_limit` o `min_payment`) y la categoría del gasto. Nunca rellena montos de ejemplo; si falta un dato, pregunta.
* La Guía se bloquea al completar el perfil: `/guia` muestra una pantalla de bloqueo con enlaces a Resumen, Finanzas y Acerca de, el enlace Guía desaparece de la navegación y los endpoints `guide/extract`, `guide/recommend` y `onboarding/commit` responden `409`. El borrador local se elimina y al completar el onboarding se redirige a `/about`.

### 8.7 Pagos por quincena

* `users.settings` guarda `income_cycle` (`monthly` o `biweekly`) y `paydays` (dos días entre 1 y 31, editables). Si se cambia a mensual, se limpian los `paycheck` de los pagos recurrentes.
* `recurring_payments.paycheck` (`1` primera quincena, `2` segunda quincena, `null` mensual) es obligatorio cuando el ciclo es quincenal y se ignora cuando es mensual.
* La Guía carga la frecuencia desde el paso de ingresos, presenta el resumen de pagos por quincena con totales y estimado restante, y obliga a asignar una quincena a cada pago antes de continuar. La IA de la sección de pagos recibe `income_cycle`, `paydays`, ingreso mensual y los pagos existentes; asigna quincenas según lo que diga el usuario y pregunta por las que falten.
* En **Finanzas → Chequeo mensual**, los pagos recurrentes se agrupan por quincena con su total, se muestra una alerta si hay pagos sin asignar y el formulario de alta exige la quincena en modo quincenal. Cada pago permite reasignar su quincena con `PATCH /finance/recurring-payments/{id}`.
* El asistente IA del dashboard exige o actualiza `paycheck` al crear o editar pagos recurrentes en modo quincenal y lo ignora en modo mensual.
* La Guía envía a **Pagos mensuales** el contexto completo de gastos fijos (`monthly_limit`), deudas (`is_credit_card`, saldos, cupo, `min_payment`), cuentas y tarjetas. El backend y la UI vinculan los pagos mencionados con esos datos reales, usan el monto registrado en lugar de valores de ejemplo, guardan `category_id` del gasto fijo y preguntan si falta un monto o vínculo.
* Las recomendaciones avisan cuando los pagos asignados a una quincena superan el estimado de ese pago (`paycheck_pressure`).

### 8.8 Pruebas

La suite backend cubre, entre otros: aislamiento del asistente por usuario, bloqueo de acciones administrativas, cuenta obligatoria en movimientos, ingresos vs actualización de saldo, estado automático de deudas, bloqueo de la Guía con perfil cargado, recomendaciones dinámicas (incluida sobrecarga por quincena), cálculos CDT/acciones/ETF, privacidad de inversiones, contexto y primas de la Guía, vinculación de pagos con gastos y deudas registrados, validación y persistencia de pagos quincenales y todos los módulos financieros, de calendario y recompensas existentes.
