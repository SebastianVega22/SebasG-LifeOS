import { useI18n } from '../i18n'

export function LoadingScreen() {
  const { t } = useI18n()

  return (
    <div className="flex min-h-screen items-center justify-center bg-paper">
      <div className="flex items-center gap-3 text-muted" role="status" aria-live="polite">
        <span
          className="h-5 w-5 animate-spin rounded-full border-2 border-line-strong border-t-brand"
          aria-hidden="true"
        />
        <span className="text-sm">{t('Loading VeyraLife...')}</span>
      </div>
    </div>
  )
}
