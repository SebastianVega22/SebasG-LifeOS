# Ficha de Contexto Legal — VeyraLife / VeyraLife Auto

**Propósito:** base fáctica extraída del código para redactar la Política de Privacidad, el Aviso de Tratamiento de Datos (Ley 1581 de 2012) y los Términos y Condiciones. Los datos comerciales que no existen en el repositorio se marcan como `[PENDIENTE - COMPLETAR POR EL DUEÑO]`.

## 1. Identificación y propósito

- **Aplicación:** VeyraLife, plataforma web de organización de finanzas personales, productividad, gestión vehicular (VeyraLife Auto) y asistencia con inteligencia artificial.
- **Módulo vehicular:** VeyraLife Auto (combustible, mantenimiento, documentos legales, llantas, ficha técnica, checklist, predicción y alertas).
- **Flujo principal:** registro con aceptación de Términos/Privacidad → inicio de sesión → Guía financiera con IA (opcional) → panel financiero (cuentas, presupuestos, deudas, transacciones, inversiones, pagos recurrentes) → agenda gamificada y recompensas → módulo vehicular → configuración/integraciones.
- **Idiomas:** inglés, español y portugués.
- **Nombre comercial:** VeyraLife; módulo VeyraLife Auto.
- **Dominio actual:** `lifeos.veyradev.uk`.
- **Correo de contacto/alertas:** `alertas@veyradev.uk`.
- **Razón social / NIT / domicilio:** `[PENDIENTE - COMPLETAR POR EL DUEÑO]`.
- **Responsable de tratamiento / oficial de privacidad:** `[PENDIENTE - COMPLETAR POR EL DUEÑO]`.

## 2. Inventario de datos personales recopilados

### Cuenta y configuración
- Nombre, correo electrónico, contraseña almacenada como hash bcrypt.
- Rol (`user`/`super_admin`), estado activo, puntos, rachas actual/máxima.
- Configuración JSON (`users.settings`): idioma, moneda, ciclo de ingresos, días de pago, estrategia de deuda, ocupación, presupuesto de bolsillo, reglas de ingreso extra, motor de proyección de deuda, ventana de gracia, configuración de racha y preferencias del vehículo (tipos de combustible, grados, categorías, días de aviso, rotación de llantas, checklist).
- Fecha/hora de aceptación de términos y privacidad y versión legal (`terms_accepted_at`, `privacy_policy_accepted_at`, `legal_version`).
- Si vincula el bot: `telegram_chat_id` y fecha de vinculación.

### Datos financieros personales
- Cuentas financieras: nombre, tipo, saldo, estado.
- Presupuestos: nombre, tipo, límite mensual, porcentaje de alerta.
- Deudas: nombre, tipo de acreedor, saldo inicial/actual, tasa EA, pago mínimo, día de pago, cupo de tarjeta, estrés financiero declarado (1–5), prioridad, estado.
- Transacciones: tipo, monto, fecha, descripción, cuenta/categoría/deuda relacionada.
- Planes de cuotas, pagos recurrentes y sus registros de pago.
- Inversiones: nombre, tipo (CDT/acciones/ETF), capital, tasas, cantidades, precios, dividendos, TER, meta, notas.
- Recompensas: catálogo, canjes, movimientos de puntos.

### Agenda y productividad
- Pilares de vida, plantillas semanales, tareas diarias, estados y fechas de check-in.

### Interacción con IA
- Relatos financieros enviados en onboarding/análisis.
- Mensajes del asistente, acciones ejecutadas, historial y embeddings locales; perfil y métricas extraídas.
- Imágenes de facturas enviadas para OCR (procesadas por NVIDIA NIM y no almacenadas de forma persistente en el servicio).

### Datos vehiculares (VeyraLife Auto)
- Vehículo: marca, modelo, año, placa, último dígito, VIN, número de motor, cilindraje, tipo de combustible, capacidad de tanque, unidad de volumen, odómetro maestro, ciudad de pico y placa.
- Tanqueadas: fecha, odómetro, volumen, precio unitario, costo total, tanque lleno, estación, grado de combustible, origen (`app`/`telegram`).
- Mantenimientos: fecha, odómetro, tipo, categoría, taller, costos, notas, repuestos/ítems, garantías, adjuntos y nombre de archivo.
- Reglas de mantenimiento: título, categoría, intervalos por km/meses, último servicio.
- Documentos legales: tipo (SOAT, RTM, impuesto, póliza, extintor/kit), fechas, costo, notas, archivo adjunto y nombre.
- Llantas: compra, rotación, alineación, balanceo, fechas, odómetro, marca/referencia/medida, costo, notas.
- Especificaciones técnicas y referencias del vehículo.
- Notificaciones/alertas internas del sistema.

### Archivos y datos técnicos
- Archivos PDF/JPG/PNG subidos para documentos legales, facturas de mantenimiento y facturas de combustible (OCR).
- Borrador local de la Guía en `localStorage` del navegador (`veyralife:guide:v3:{userId}`), además de tema e idioma.
- Sesiones: ID de sesión, IP, user-agent, payload y última actividad (almacenadas según driver; en producción Redis/Valkey y tabla `sessions`).
- Cookies estrictamente necesarias: sesión y CSRF de Sanctum.

### Datos sensibles
- No se recopilan datos de salud, biometría, geolocalización en tiempo real ni documentos de identidad de forma estructurada.
- Sí se recopilan datos financieros y un nivel de estrés emocional declarado asociado a deudas, además de texto libre que el usuario podría incluir en chats/notas y archivos que podrían contener datos sensibles o de terceros. Debe declararse con cautela y solicitar autorización expresa cuando aplique.

## 3. Servicios y SDKs de terceros

| Proveedor | Datos que recibe | Finalidad |
| --- | --- | --- |
| NVIDIA NIM | Relatos, mensajes/contexto financiero, imágenes de facturas | Respuestas de IA y OCR multimodal |
| Resend | Correo electrónico, contenido de alertas y PDF adjunto | Correos transaccionales, alertas y recuperación de contraseña |
| Telegram | `chat_id`, mensajes de texto y fotos enviadas al bot | Registro de tanqueadas y alertas por Telegram (solo si el usuario vincula el bot) |
| Google Fonts | IP y metadatos técnicos del navegador | Carga de tipografía IBM Plex Sans |
| Hetzner Cloud (Núremberg, Alemania) | Datos de la aplicación y backups | Hosting, base de datos y almacenamiento (confirmar proveedor/región exactos con el dueño) |
| Let's Encrypt / Certbot | Datos técnicos del certificado | Certificados TLS |

No hay Firebase, Google Analytics, Sentry, mapas, pasarelas de pago ni SDKs de publicidad.

## 4. Modelo de negocio, pagos y suscripciones

- En el código actual no existen cobros, suscripciones, planes ni pasarelas de pago.
- Las deudas de tarjeta solo guardan datos declarados por el usuario (nombre, cupo, saldo, tasa, pago mínimo); no se almacenan números completos de tarjeta ni CVV.
- Modelo actual: `[PENDIENTE - COMPLETAR POR EL DUEÑO: gratuito / freemium / suscripción]`.
- Reembolsos y cancelaciones: `[PENDIENTE - COMPLETAR POR EL DUEÑO]`.

## 5. Permisos del dispositivo, cookies y almacenamiento

- Es una aplicación web React; no hay app nativa iOS/Android en el repositorio, ni permisos de ubicación/cámara nativos.
- La cámara/galería se usa solo mediante el selector de archivos del navegador en formularios de subida.
- No hay WebViews, manifest, Service Worker ni cookies de analítica/publicidad.
- `localStorage`: tema, idioma y borrador local de la Guía financiera.
- Cookies: sesión (HttpOnly, Secure en producción, SameSite=Lax), cookie CSRF de Laravel/Sanctum y cookie de recordar sesión si el usuario marca “Mantener sesión iniciada”.

## 6. Contenido generado por el usuario (UGC) y reglas de uso

- El usuario puede subir documentos legales, facturas, notas de mantenimiento, mensajes de IA y fotos/textos por Telegram.
- No existe red social, comentarios públicos ni interacción entre usuarios; los datos están aislados por cuenta.
- El super admin puede listar usuarios, gestionar roles/estado, restablecer contraseñas y eliminar cuentas; no tiene una vista de contenido financiero desde el panel.
- No hay flujo de moderación/reporte público; se recomienda establecer en los Términos la prohibición de contenido ilegal, datos de terceros sin autorización y ataques al sistema.

## 7. Retención y eliminación

- Los datos se conservan mientras la cuenta esté activa.
- El usuario puede eliminar definitivamente su cuenta desde **Configuración → Privacidad y cuenta** (`DELETE /api/v1/auth/account`), lo que borra cuenta, registros asociados, archivos de `vehicle-documents`/`vehicle-maintenance`, notificaciones, sesiones, tokens y reseteos de contraseña.
- El borrado por super admin utiliza el mismo servicio de eliminación.
- Retención de backups y solicitudes ARCO por correo: `[PENDIENTE - COMPLETAR POR EL DUEÑO]`.

## 8. Preguntas pendientes para el dueño

1. Razón social, NIT, domicilio, teléfono y correo legal/soporte.
2. Proveedor y ubicación exacta del hosting (el entorno productivo usa un VPS identificado como `veyradev-main`; la política base menciona Hetzner Cloud en Núremberg, Alemania).
3. Modelo de negocio futuro (gratuito/freemium/pagos) y política de reembolsos.
4. Plazo de conservación de backups y procedimiento de atención ARCO.
5. Si se lanzará app móvil nativa (cambiaría permisos y SDKs declarados).
