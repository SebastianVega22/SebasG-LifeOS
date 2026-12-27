import { LegalLayout } from '../components/LegalLayout'

export function PrivacyPage() {
  return (
    <LegalLayout title="Política de Privacidad y Tratamiento de Datos" updated="Diciembre de 2026">
      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">1. Identificación del Responsable del Tratamiento</h2>
        <ul className="list-disc space-y-1 pl-5">
          <li>
            <strong>Nombre comercial:</strong> VeyraLife (incluyendo el módulo VeyraLife Auto)
          </li>
          <li>
            <strong>Dominio:</strong> lifeos.veyradev.uk
          </li>
          <li>
            <strong>Responsable / Razón social:</strong> [PENDIENTE - COMPLETAR POR EL DUEÑO]
          </li>
          <li>
            <strong>NIT / Identificación:</strong> [PENDIENTE - COMPLETAR POR EL DUEÑO]
          </li>
          <li>
            <strong>Domicilio:</strong> [PENDIENTE - COMPLETAR POR EL DUEÑO], Colombia
          </li>
          <li>
            <strong>Correo de contacto y privacidad:</strong>{' '}
            <a href="mailto:alertas@veyradev.uk" className="text-brand hover:underline">
              alertas@veyradev.uk
            </a>
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">2. Marco Legal</h2>
        <p>
          Esta política se rige por la <strong>Ley 1581 de 2012</strong>, el Decreto 1377 de 2013 y
          demás normas concordantes de la República de Colombia sobre protección de datos
          personales.
        </p>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">3. Datos Personales Recopilados</h2>
        <p>Según las funcionalidades que utilices, VeyraLife puede recopilar y almacenar:</p>
        <ul className="list-disc space-y-2 pl-5">
          <li>
            <strong>Datos de cuenta:</strong> nombre, correo electrónico, contraseña cifrada (hash
            bcrypt), rol, idioma, puntos/rachas, configuración de usuario y telegram_chat_id (si
            decides vincular el bot).
          </li>
          <li>
            <strong>Datos financieros personales:</strong> cuentas, saldos, presupuestos, deudas,
            tasas, pagos mínimos, nivel de estrés financiero declarado, transacciones, cuotas, pagos
            recurrentes e inversiones. (No almacenamos números completos de tarjeta ni códigos CVV).
          </li>
          <li>
            <strong>Datos de agenda y productividad:</strong> pilares, plantillas semanales, tareas y
            registros de seguimiento.
          </li>
          <li>
            <strong>Datos de interacción con IA:</strong> relatos financieros, mensajes del
            asistente, perfil extraído y respuestas generadas.
          </li>
          <li>
            <strong>Datos vehiculares (VeyraLife Auto):</strong> marca, modelo, año, placa, VIN,
            número de motor, cilindraje, combustible, capacidad de tanque, odómetro, ciudad de pico y
            placa, tanqueadas, mantenimientos, repuestos, llantas, alertas y costos.
          </li>
          <li>
            <strong>Archivos adjuntos:</strong> documentos legales y facturas en PDF/JPG/PNG (SOAT,
            revisión técnico-mecánica, impuestos, pólizas, recibos). El usuario es responsable de
            contar con autorización si dichos archivos incluyen datos de terceros.
          </li>
          <li>
            <strong>Datos técnicos y cookies:</strong> dirección IP, user-agent, ID de sesión,
            cookies estrictamente necesarias (sesión y protección CSRF). No utilizamos cookies de
            publicidad ni analítica de rastreo. En el navegador (localStorage) solo se almacena tema,
            idioma y borrador local de la Guía.
          </li>
          <li>
            <strong>Dictado por voz:</strong> cuando usas el micrófono, el audio se procesa mediante
            el servicio de reconocimiento de voz del navegador o sistema operativo (por ejemplo Google
            o Apple) para convertirlo en texto; VeyraLife no almacena grabaciones de audio.
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">4. Finalidad del Tratamiento</h2>
        <p>Los datos se utilizan exclusivamente para:</p>
        <ul className="list-disc space-y-2 pl-5">
          <li>Crear, autenticar y administrar tu cuenta de usuario.</li>
          <li>Prestar las funciones de gestión financiera, agenda, gestión vehicular y alertas personalizadas.</li>
          <li>Procesar consultas mediante inteligencia artificial, lectura de facturas (OCR) y dictado por voz cuando el usuario lo solicite.</li>
          <li>
            Enviar correos transaccionales (recuperación de contraseña, alertas y reportes en PDF) y
            mensajes a través de Telegram si el usuario vincula el bot.
          </li>
          <li>Garantizar la seguridad de la plataforma, prevenir abusos y cumplir obligaciones legales.</li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">5. Transferencia y Transmisión Internacional de Datos</h2>
        <p>
          Al aceptar esta política, el titular autoriza expresamente la transferencia y transmisión
          internacional de sus datos (art. 26 de la Ley 1581 de 2012) a los siguientes proveedores
          tecnológicos indispensables para operar la plataforma:
        </p>
        <ul className="list-disc space-y-2 pl-5">
          <li>
            <strong>Hetzner Cloud (Núremberg, Alemania):</strong> infraestructura de servidores, base
            de datos y almacenamiento cifrado en tránsito (TLS/HTTPS).
          </li>
          <li>
            <strong>NVIDIA NIM:</strong> procesamiento de relatos, mensajes financieros e imágenes de
            facturas para respuestas de IA y OCR.
          </li>
          <li>
            <strong>Resend:</strong> envío de correos electrónicos transaccionales, alertas y reportes
            adjuntos.
          </li>
          <li>
            <strong>Telegram:</strong> entrega y recepción de mensajes/fotos únicamente si el usuario
            vincula el bot.
          </li>
          <li>
            <strong>Google Fonts:</strong> carga de tipografías en el navegador (puede recibir IP y
            metadatos técnicos).
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">6. Derechos del Titular (ARCO) y Eliminación de Cuenta</h2>
        <p>
          Como titular de tus datos tienes derecho a <strong>conocer, actualizar, rectificar y
          suprimir</strong> tu información, así como revocar la autorización otorgada:
        </p>
        <ul className="list-disc space-y-2 pl-5">
          <li>
            <strong>Eliminación directa:</strong> Puedes eliminar tu cuenta y todos tus datos y
            archivos adjuntos de forma definitiva desde <strong>Configuración → Privacidad y cuenta</strong>.
          </li>
          <li>
            <strong>Solicitudes adicionales:</strong> Escribiendo a{' '}
            <a href="mailto:alertas@veyradev.uk" className="text-brand hover:underline">
              alertas@veyradev.uk
            </a>
            . Las consultas se atienden en un máximo de diez (10) días hábiles y los reclamos en
            quince (15) días hábiles conforme a la ley colombiana.
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">7. Seguridad y Conservación</h2>
        <p>
          Implementamos cifrado HTTPS/TLS, contraseñas con hash bcrypt, protección CSRF, control de
          intentos (rate limiting) y controles de acceso. Los datos se conservan mientras la cuenta
          permanezca activa o hasta que el usuario solicite su eliminación.
        </p>
      </section>
    </LegalLayout>
  )
}
