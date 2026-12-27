# Auditoría de Seguridad — VeyraLife / VeyraLife Auto

**Fecha:** Diciembre de 2026  
**Alcance:** backend Laravel (`backend/`), frontend React (`frontend/`), portal (`portal/`) y despliegue Nginx/VPS.

## 1. Resumen ejecutivo

Se auditó el código base y se aplicaron controles de seguridad técnica para producción. No se encontraron consultas SQL construidas por concatenación de entradas, ni credenciales hardcodeadas en el repositorio. Los principales riesgos detectados y corregidos fueron: ausencia de rate limiting en autenticación, falta de recuperación de contraseña, ausencia de eliminación de cuenta por el usuario, aceptación de rutas de almacenamiento desde el cliente en mantenimientos, headers de seguridad/CORS incompletos y backups del VPS con permisos amplios.

## 2. Hallazgos y estado

| # | Hallazgo | Riesgo | Estado |
| --- | --- | --- | --- |
| 1 | `MaintenanceLogController` aceptaba `attachment_path` y `attachment_name` desde el cliente | Un usuario podía referenciar rutas arbitrarias y forzar borrado de archivos en `Storage` | **Corregido**: esos campos ya no se validan desde el request; solo el servidor asigna rutas al subir archivos |
| 2 | Sin rate limiting en `/auth/login` y `/auth/register` | Fuerza bruta y creación masiva de cuentas | **Corregido**: bloqueo de login tras 5 fallos/15 min por email+IP; registro 5/hora por IP |
| 3 | Sin flujo de recuperación de contraseña | Usuarios bloqueados; mala práctica de cuentas | **Corregido**: `forgot-password` / `reset-password` con broker Laravel, Resend, respuesta genérica anti-enumeración y revocación de tokens/sesiones |
| 4 | Sin eliminación de cuenta por el usuario; el borrado admin dejaba archivos y notificaciones huérfanas | Incumplimiento Ley 1581 / requisitos App Store y Google Play | **Corregido**: `DELETE /api/v1/auth/account` + `AccountDeletionService` reutilizado por super admin; borra archivos, notificaciones, sesiones, tokens y reseteos |
| 5 | Sin headers de seguridad/CORS explícito/CSP | Clickjacking, MIME sniffing, fuga de referrer, CORS permisivo | **Corregido**: middleware `SecurityHeaders`, `config/cors.php` restrictivo, CSP/HSTS en Nginx y script inline externalizado |
| 6 | `trustProxies(at: '*')` | Confianza en cabeceras `X-Forwarded-*` de cualquier origen | **Corregido**: proxies configurables por `TRUSTED_PROXIES` (por defecto loopback + rango Docker) |
| 7 | Backups del VPS con permisos legibles | Dumps SQL con datos personales expuestos a otros usuarios del servidor | **Pendiente de servidor**: aplicar `chmod 700 /opt/lifeos/backups` y `chmod 600` a los archivos |
| 8 | Variables de entorno de producción sin endurecer del todo | Sesión no cifrada en Redis; CORS sin origen explícito | **Corregido en despliegue**: `SESSION_ENCRYPT=true`, `SESSION_SAME_SITE=lax`, `CORS_ALLOWED_ORIGINS`, `LEGAL_VERSION` |
| 9 | Sin consentimiento explícito de términos/privacidad en registro | Debilidad probatoria Ley 1581 | **Corregido**: checkbox obligatorio, validación `accept_terms`, columnas `terms_accepted_at`, `privacy_policy_accepted_at`, `legal_version` |
| 10 | Google Fonts como recurso externo | Transferencia de IP/metadatos a Google | **Mitigación**: permitido en CSP y declarado en Política de Privacidad (pendiente evaluar self-host si el dueño lo requiere) |

## 3. Controles verificados

- **SQL Injection:** uso exclusivo de Eloquent/Query Builder y bindings parametrizados (`whereRaw(..., [?])`, `selectRaw` estático). Sin concatenación de entradas.
- **XSS:** React escapa por defecto; sin `dangerouslySetInnerHTML`/`innerHTML`; correos Blade escapados.
- **CSRF:** Sanctum SPA cookie + `X-XSRF-TOKEN`/`withXSRFToken`; webhook Telegram autenticado con secreto comparado en tiempo constante (`hash_equals`).
- **Contraseñas:** cast `hashed` de Laravel (bcrypt); no se almacenan en texto plano; cambio de contraseña revoca tokens y sesiones de BD.
- **Cookies/sesión:** `HttpOnly=true`, `Secure=true` en producción, `SameSite=lax`, regeneración de sesión en login/logout.
- **Secretos:** `.env` ignorado por git y Docker; `.env.example` sin credenciales; scan sin API keys hardcodeadas.
- **Debug/logs:** `APP_DEBUG=false` y `LOG_LEVEL=warning` en producción; no hay `console.log` en frontend.
- **Uploads:** validación de MIME (`pdf,jpg,jpeg,png,webp`), tamaño máximo 10 MB y rutas asignadas solo por el servidor.
- **Mínimo privilegio:** app web sin permisos nativos de ubicación/cámara; selección de archivos mediante input del navegador; sin manifest/Service Worker ni SDKs de analytics.
- **Eliminación de cuenta:** hard delete completo con limpieza de archivos y datos relacionados; enlace visible en Configuración → Privacidad y cuenta.

## 4. Cambios aplicados en código

### Backend
- `app/Services/AccountDeletionService.php`
- `app/Http/Middleware/SecurityHeaders.php`
- `app/Notifications/ResetPasswordNotification.php`
- `app/Http/Controllers/Api/V1/AuthController.php` (registro con consentimiento, login con bloqueo, forgot/reset password, eliminación de cuenta)
- `app/Http/Controllers/Api/V1/AdminUserController.php` (reutiliza `AccountDeletionService`)
- `app/Http/Controllers/Api/V1/MaintenanceLogController.php` (sin `attachment_path`/`attachment_name` desde cliente)
- `app/Providers/AppServiceProvider.php` (limiters `login`, `register`, `password-reset`, `password-reset-ip`, `api`, `ai`)
- `bootstrap/app.php` (`throttleApi`, `SecurityHeaders`, `trustProxies` configurable)
- `config/cors.php`, `config/legal.php`
- Migración `2026_12_27_000014_add_legal_consent_to_users_table.php`
- `routes/api.php` (nuevas rutas y middleware de throttle)
- Tests `tests/Feature/Api/SecurityAndConsentTest.php` y ajustes en `AuthTest`/`AdminUsersTest`.

### Frontend
- Registro con checkbox obligatorio de Términos/Privacidad y envío de `accept_terms`.
- Páginas públicas `/privacidad`, `/terminos`, `/forgot-password`, `/reset-password`.
- Enlace de recuperación en Login.
- Sección **Privacidad y cuenta** en Configuración con modal de eliminación definitiva.
- `public/theme-init.js` y eliminación del script inline en `index.html`.
- Traducciones nuevas en `src/i18n/translations/security.ts`.

### Infraestructura
- `deploy/nginx/lifeos.conf` y `deploy/nginx/portal.conf` con HSTS, CSP, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `server_tokens off`.
- Configuración de producción aplicada con backup previo y recarga controlada de Nginx.

## 5. Checklist pendiente / operación en VPS

1. Permisos de backups:
   ```bash
   chmod 700 /opt/lifeos/backups
   find /opt/lifeos/backups -type f -exec chmod 600 {} \;
   ```
2. Verificar permisos del `.env`:
   ```bash
   chmod 600 /opt/lifeos/backend/.env /opt/lifeos/.env
   ```
3. Verificar headers reales:
   ```bash
   curl -sI https://lifeos.veyradev.uk | grep -iE 'strict-transport|x-content|x-frame|referrer|permissions|content-security'
   curl -sI https://lifeos.veyradev.uk/api/v1/health
   ```
4. Rotar credenciales si alguna vez se expuso accidentalmente algún `.env` o dump SQL.
5. Revisar periódicamente `storage/logs/laravel.log` y alertas de fallos de Resend/Telegram/NVIDIA.
6. Completar datos comerciales pendientes en las páginas legales: razón social, NIT y domicilio.
7. Evaluar en el futuro: MFA, verificación de correo, self-host de fuentes y política de retención automática de backups.
