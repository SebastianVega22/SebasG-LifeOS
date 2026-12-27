import { LegalLayout } from '../components/LegalLayout'

export function TermsPage() {
  return (
    <LegalLayout title="Términos y Condiciones de Uso" updated="Diciembre de 2026">
      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">1. Aceptación de los Términos</h2>
        <p>
          Al registrarte o utilizar <strong>VeyraLife</strong> (lifeos.veyradev.uk), aceptas estos
          Términos y Condiciones y nuestra Política de Privacidad. Si no estás de acuerdo, no
          utilices la aplicación.
        </p>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">2. Descripción del Servicio</h2>
        <p>
          VeyraLife es una plataforma web de organización de finanzas personales, productividad,
          gestión vehicular (<strong>VeyraLife Auto</strong>) y asistencia mediante inteligencia
          artificial.
        </p>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">3. Registro, Cuenta y Seguridad</h2>
        <ul className="list-disc space-y-2 pl-5">
          <li>Debes proporcionar información veraz y mantener la confidencialidad de tu contraseña.</li>
          <li>Eres responsable de toda actividad realizada desde tu cuenta.</li>
          <li>
            Podemos aplicar límites temporales de acceso (rate limiting) o suspender cuentas ante uso
            abusivo, intentos de ataque o incumplimiento de estos términos.
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">4. Naturaleza de la Información y Alcance de la IA</h2>
        <ul className="list-disc space-y-2 pl-5">
          <li>
            Los análisis, proyecciones, alertas de mantenimiento, pico y placa y respuestas de la Guía
            con IA tienen <strong>carácter exclusivamente informativo y de apoyo</strong>.
          </li>
          <li>
            VeyraLife <strong>no presta asesoría financiera, legal, tributaria, contable ni mecánica
            certificada</strong>. El usuario debe verificar fechas legales (SOAT, técnico-mecánica,
            pagos) y tomar decisiones financieras bajo su propio criterio.
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">5. Contenido del Usuario y Uso Permitido</h2>
        <p>El usuario conserva la propiedad de los datos y archivos que sube. Se compromete a:</p>
        <ul className="list-disc space-y-2 pl-5">
          <li>No subir contenido ilegal, malicioso o datos personales de terceros sin autorización.</li>
          <li>
            No intentar vulnerar la seguridad del sistema, realizar ingeniería inversa, scraping
            abusivo ni acceder a datos de otros usuarios.
          </li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">6. Costos y Disponibilidad</h2>
        <p>
          Actualmente el servicio se ofrece sin cobro de suscripción{' '}
          <strong>[PENDIENTE: actualizar si se implementa modelo freemium o planes pagos]</strong>.
          Buscamos mantener alta disponibilidad, pero no garantizamos operación ininterrumpida ante
          mantenimientos o fallos de terceros (hosting, IA, correo o Telegram).
        </p>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">7. Propiedad Intelectual</h2>
        <p>
          El diseño, código, marca <strong>VeyraLife</strong>, <strong>VeyraLife Auto</strong>,
          logotipos y funcionalidades son propiedad de su titular y están protegidos por la normativa
          de propiedad intelectual aplicable.
        </p>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">8. Eliminación de Cuenta</h2>
        <p>
          Puedes cancelar y eliminar definitivamente tu cuenta en cualquier momento desde la sección{' '}
          <strong>Privacidad y cuenta</strong> en Configuración.
        </p>
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold text-ink">9. Modificaciones y Ley Aplicable</h2>
        <p>
          Podemos actualizar estos términos notificando cambios relevantes dentro de la plataforma o
          por correo. Estos términos se rigen por las leyes de la República de Colombia. Para
          contacto o soporte, escribe a{' '}
          <a href="mailto:alertas@veyradev.uk" className="text-brand hover:underline">
            alertas@veyradev.uk
          </a>
          .
        </p>
      </section>
    </LegalLayout>
  )
}
