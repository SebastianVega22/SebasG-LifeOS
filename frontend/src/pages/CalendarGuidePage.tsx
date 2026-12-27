import { useMutation } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { VoiceDictation } from '../components/VoiceDictation'
import { Badge } from '../components/ui'
import { api, getErrorMessage } from '../lib/api'
import { nextPendingGuide, guideStatus } from '../lib/modules'
import {
  errorClass,
  helperClass,
  inputClass,
  labelClass,
  primaryButtonClass,
  secondaryButtonClass,
  successClass,
} from '../lib/styles'

interface GuidePillar {
  name: string
  color_hex: string
  icon: string
  weekly_target_minutes: number
}

interface GuideBlock {
  pillar: string
  title: string
  day_of_week: number
  start_time: string
  end_time: string
  difficulty_level: number
  is_frog: boolean
}

interface CalendarDraft {
  step: 0 | 1 | 2
  pillars: GuidePillar[]
  blocks: GuideBlock[]
  saved_pillars: { id: number; name: string }[]
}

const DAYS = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']
const COLORS = ['#5E83BA', '#3FBF8F', '#D9822B', '#8B5CF6', '#E05A6A', '#0EA5E9']
const ICONS = ['🎯', '💪', '📚', '🧘', '💼', '❤️', '🏡', '🎨']

const defaultPillar = (): GuidePillar => ({
  name: '',
  color_hex: COLORS[0],
  icon: ICONS[0],
  weekly_target_minutes: 180,
})

const defaultBlock = (): GuideBlock => ({
  pillar: '',
  title: '',
  day_of_week: 1,
  start_time: '08:00',
  end_time: '09:00',
  difficulty_level: 2,
  is_frog: false,
})

function loadDraft(key: string): CalendarDraft {
  try {
    const raw = window.localStorage.getItem(key)
    if (raw) {
      const parsed = JSON.parse(raw) as Partial<CalendarDraft>
      return {
        step: parsed.step === 1 || parsed.step === 2 ? parsed.step : 0,
        pillars: Array.isArray(parsed.pillars) && parsed.pillars.length > 0 ? parsed.pillars : [defaultPillar()],
        blocks: Array.isArray(parsed.blocks) ? parsed.blocks : [],
        saved_pillars: Array.isArray(parsed.saved_pillars) ? parsed.saved_pillars : [],
      }
    }
  } catch {
    // ignore corrupted draft
  }
  return { step: 0, pillars: [defaultPillar()], blocks: [defaultBlock()], saved_pillars: [] }
}

export function CalendarGuidePage() {
  const { user, completeGuide } = useAuth()
  const navigate = useNavigate()
  const storageKey = user ? `veyralife:guide:calendar:${user.id}` : 'veyralife:guide:calendar'
  const [draft, setDraft] = useState<CalendarDraft>(() => loadDraft(storageKey))
  const [error, setError] = useState<string | null>(null)
  const [aiText, setAiText] = useState('')
  const [aiMessage, setAiMessage] = useState<string | null>(null)

  useEffect(() => {
    if (user) {
      window.localStorage.setItem(storageKey, JSON.stringify(draft))
    }
  }, [draft, storageKey, user])

  const aiExtract = useMutation({
    mutationFn: async () => {
      const section = draft.step === 0 ? 'pillars' : 'week'
      const response = await api.post<{ data: { pillars?: GuidePillar[]; blocks?: GuideBlock[] } }>(
        '/ai/guides/calendar',
        {
          section,
          text: aiText,
          context: { pillars: draft.pillars.map((item) => item.name).filter(Boolean) },
        },
      )
      return response.data.data
    },
    onSuccess: (data) => {
      if (draft.step === 0 && Array.isArray(data.pillars) && data.pillars.length > 0) {
        setDraft((current) => ({
          ...current,
          pillars: data.pillars!.filter((item) => item.name.trim() !== ''),
        }))
      } else if (draft.step === 1 && Array.isArray(data.blocks) && data.blocks.length > 0) {
        setDraft((current) => ({
          ...current,
          blocks: [...current.blocks.filter((block) => block.title.trim() !== ''), ...data.blocks!],
        }))
      }
      setAiText('')
      setAiMessage('Sugerencias aplicadas. Puedes editarlas antes de continuar.')
      setError(null)
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const savePillars = useMutation({
    mutationFn: async () => {
      const valid = draft.pillars.filter((pillar) => pillar.name.trim() !== '')
      if (valid.length === 0) throw new Error('Agrega al menos un pilar con nombre.')
      const saved: { id: number; name: string }[] = []
      for (const pillar of valid) {
        const response = await api.post<{ data: { id: number; name: string } }>('/schedule/pillars', pow(pillar))
        saved.push({ id: response.data.data.id, name: response.data.data.name })
      }
      return saved
    },
    onSuccess: (saved) => {
      setDraft((current) => ({ ...current, step: 1, saved_pillars: saved }))
      setError(null)
      setAiMessage(null)
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const saveWeek = useMutation({
    mutationFn: async () => {
      const valid = draft.blocks.filter((block) => block.title.trim() !== '')
      if (valid.length === 0) throw new Error('Agrega al menos un bloque a tu semana.')
      const pillarMap = new Map(draft.saved_pillars.map((pillar) => [pillar.name.toLowerCase(), pillar.id]))
      const fallbackPillarId = draft.saved_pillars[0]?.id
      const blocks = valid.map((block) => ({
        pillar_id: pillarMap.get(block.pillar.toLowerCase()) ?? fallbackPillarId,
        title: block.title.trim(),
        day_of_week: block.day_of_week,
        start_time: block.start_time,
        end_time: block.end_time,
        difficulty_level: block.difficulty_level,
        is_frog: block.is_frog,
        is_active: true,
      }))
      if (blocks.some((block) => !block.pillar_id)) {
        throw new Error('Selecciona un pilar para cada bloque.')
      }
      await api.post('/schedule/week-template', { blocks })
      return completeGuide('calendar', 'completed')
    },
    onSuccess: (updatedUser) => {
      setDraft((current) => ({ ...current, step: 2 }))
      setError(null)
      navigate(nextPendingGuide(updatedUser) ?? '/schedule', { replace: true })
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const skip = useMutation({
    mutationFn: () => completeGuide('calendar', 'skipped'),
    onSuccess: (updatedUser) => navigate(nextPendingGuide(updatedUser) ?? '/schedule', { replace: true }),
    onError: (err) => setError(getErrorMessage(err)),
  })

  if (!user) return null

  const status = guideStatus(user, 'calendar')

  if (status === 'completed' || status === 'skipped') {
    return (
      <div className="min-h-screen bg-paper">
        <div className="mx-auto flex max-w-3xl flex-col items-center px-4 py-16 text-center">
          <Badge tone="success">Guía de Calendario completada</Badge>
          <h1 className="mt-4 text-2xl font-semibold text-ink">Tu calendario ya está configurado</h1>
          <p className="mt-3 max-w-xl text-sm leading-6 text-muted">
            Puedes ajustar pilares, bloques y check-ins desde Calendario o repasar el módulo en Acerca de.
          </p>
          <div className="mt-6 flex flex-wrap justify-center gap-3">
            <Link to="/schedule" className={primaryButtonClass}>
              Ir a Calendario
            </Link>
            <Link to="/about" className={secondaryButtonClass}>
              Ver Acerca de
            </Link>
          </div>
        </div>
      </div>
    )
  }

  return (
    <div className="min-h-screen bg-paper">
      <header className="border-b border-line bg-surface">
        <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-6">
          <div className="flex items-center gap-3">
            <img src="/logo-mark.png" alt="VeyraLife" className="h-9 w-9 rounded-lg object-cover" />
            <span>
              <span className="block text-sm font-semibold text-ink">Guía de Calendario</span>
              <span className="block text-xs text-muted">VeyraLife · Calendario</span>
            </span>
          </div>
          <div className="flex items-center gap-2">
            <button type="button" className={secondaryButtonClass} onClick={() => skip.mutate()} disabled={skip.isPending}>
              Omitir por ahora
            </button>
            <Link to="/about" className={secondaryButtonClass}>
              Acerca de
            </Link>
          </div>
        </div>
      </header>

      <main className="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6">
        <div>
          <p className="text-sm font-medium text-brand">Paso {draft.step + 1} de 2</p>
          <h1 className="mt-1 text-2xl font-semibold tracking-tight text-ink">
            {draft.step === 0 ? 'Define tus pilares de vida' : 'Construye tu semana ideal'}
          </h1>
          <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">
            {draft.step === 0
              ? 'Los pilares agrupan tus actividades: salud, trabajo, estudio, familia, etc. Cada bloque semanal pertenece a un pilar.'
              : 'Agrega los bloques habituales de tu semana. Cada día se convertirán en tareas con check-in y puntos.'}
          </p>
        </div>

        <section className="rounded-xl border border-line bg-surface p-4 sm:p-5">
          <p className="text-sm font-semibold text-ink">Asistente IA + dictado por voz</p>
          <p className={helperClass}>
            {draft.step === 0
              ? 'Ej: «Quiero hacer gym lunes, miércoles y viernes 1 hora, estudiar 5 horas a la semana y dormir mejor».'
              : 'Ej: «Lunes a viernes de 6 a 7 am gym, de 8 am a 12 pm trabajo, martes y jueves 7 pm estudiar».'}
          </p>
          <textarea
            rows={2}
            value={aiText}
            onChange={(event) => setAiText(event.target.value)}
            className={`${inputClass} mt-3`}
            placeholder="Escríbeme o dicta tus pilares y rutina..."
          />
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <button
              type="button"
              disabled={aiExtract.isPending || aiText.trim().length < 3}
              onClick={() => aiExtract.mutate()}
              className={primaryButtonClass}
            >
              {aiExtract.isPending ? 'Organizando…' : 'Organizar con IA'}
            </button>
            <VoiceDictation onTranscript={(text) => setAiText((current) => `${current}${current ? ' ' : ''}${text}`)} />
          </div>
          {aiMessage ? <p className={`${successClass} mt-3`}>{aiMessage}</p> : null}
        </section>

        {draft.step === 0 ? (
          <section className="space-y-4 rounded-xl border border-line bg-surface p-4 sm:p-5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-base font-semibold text-ink">Pilares</h2>
              <button
                type="button"
                className={secondaryButtonClass}
                onClick={() => setDraft((current) => ({ ...current, pillars: [...current.pillars, defaultPillar()] }))}
              >
                Agregar pilar
              </button>
            </div>
            {draft.pillars.map((pillar, index) => (
              <div key={index} className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2 lg:grid-cols-5">
                <div className="lg:col-span-2">
                  <label className={labelClass} htmlFor={`pillar-name-${index}`}>Nombre</label>
                  <input
                    id={`pillar-name-${index}`}
                    value={pillar.name}
                    onChange={(event) =>
                      setDraft((current) => ({
                        ...current,
                        pillars: current.pillars.map((item, i) => (i === index ? { ...item, name: event.target.value } : item)),
                      }))
                    }
                    className={inputClass}
                    placeholder="Salud, Trabajo, Estudio..."
                  />
                </div>
                <div>
                  <label className={labelClass} htmlFor={`pillar-minutes-${index}`}>Minutos/semana</label>
                  <input
                    id={`pillar-minutes-${index}`}
                    type="number"
                    min={0}
                    max={10080}
                    value={pillar.weekly_target_minutes}
                    onChange={(event) =>
                      setDraft((current) => ({
                        ...current,
                        pillars: current.pillars.map((item, i) =>
                          i === index ? { ...item, weekly_target_minutes: Number(event.target.value) || 0 } : item,
                        ),
                      }))
                    }
                    className={inputClass}
                  />
                </div>
                <div>
                  <label className={labelClass} htmlFor={`pillar-icon-${index}`}>Icono</label>
                  <select
                    id={`pillar-icon-${index}`}
                    value={pillar.icon}
                    onChange={(event) =>
                      setDraft((current) => ({
                        ...current,
                        pillars: current.pillars.map((item, i) => (i === index ? { ...item, icon: event.target.value } : item)),
                      }))
                    }
                    className={inputClass}
                  >
                    {ICONS.map((icon) => (
                      <option key={icon} value={icon}>{icon}</option>
                    ))}
                  </select>
                </div>
                <div className="flex items-end gap-2">
                  <div className="flex-1">
                    <label className={labelClass} htmlFor={`pillar-color-${index}`}>Color</label>
                    <input
                      id={`pillar-color-${index}`}
                      type="color"
                      value={pillar.color_hex}
                      onChange={(event) =>
                        setDraft((current) => ({
                          ...current,
                          pillars: current.pillars.map((item, i) => (i === index ? { ...item, color_hex: event.target.value } : item)),
                        }))
                      }
                      className="h-11 w-full rounded-lg border border-line bg-surface p-1"
                    />
                  </div>
                  <button
                    type="button"
                    aria-label="Quitar pilar"
                    className="min-h-11 rounded-lg border border-line px-3 text-danger"
                    onClick={() =>
                      setDraft((current) => ({
                        ...current,
                        pillars: current.pillars.length === 1 ? [defaultPillar()] : current.pillars.filter((_, i) => i !== index),
                      }))
                    }
                  >
                    ×
                  </button>
                </div>
              </div>
            ))}
            <div className="flex justify-end">
              <button type="button" className={primaryButtonClass} disabled={savePillars.isPending} onClick={() => savePillars.mutate()}>
                {savePillars.isPending ? 'Guardando…' : 'Guardar pilares y continuar'}
              </button>
            </div>
          </section>
        ) : (
          <section className="space-y-4 rounded-xl border border-line bg-surface p-4 sm:p-5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-base font-semibold text-ink">Bloques de la semana</h2>
              <button
                type="button"
                className={secondaryButtonClass}
                onClick={() => setDraft((current) => ({ ...current, blocks: [...current.blocks, defaultBlock()] }))}
              >
                Agregar bloque
              </button>
            </div>
            {draft.blocks.map((block, index) => (
              <div key={index} className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                  <label className={labelClass} htmlFor={`block-title-${index}`}>Título</label>
                  <input
                    id={`block-title-${index}`}
                    value={block.title}
                    onChange={(event) =>
                      setDraft((current) => ({
                        ...current,
                        blocks: current.blocks.map((item, i) => (i === index ? { ...item, title: event.target.value } : item)),
                      }))
                    }
                    className={inputClass}
                    placeholder="Gym, trabajo, estudio..."
                  />
                </div>
                <div>
                  <label className={labelClass} htmlFor={`block-pillar-${index}`}>Pilar</label>
                  <select
                    id={`block-pillar-${index}`}
                    value={block.pillar}
                    onChange={(event) =>
                      setDraft((current) => ({
                        ...current,
                        blocks: current.blocks.map((item, i) => (i === index ? { ...item, pillar: event.target.value } : item)),
                      }))
                    }
                    className={inputClass}
                  >
                    <option value="">Selecciona pilar</option>
                    {draft.saved_pillars.map((pillar) => (
                      <option key={pillar.id} value={pillar.name}>{pillar.name}</option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className={labelClass} htmlFor={`block-day-${index}`}>Día</label>
                  <select
                    id={`block-day-${index}`}
                    value={block.day_of_week}
                    onChange={(event) =>
                      setDraft((current) => ({
                        ...current,
                        blocks: current.blocks.map((item, i) => (i === index ? { ...item, day_of_week: Number(event.target.value) } : item)),
                      }))
                    }
                    className={inputClass}
                  >
                    {DAYS.map((day, dayIndex) => (
                      <option key={day} value={dayIndex}>{day}</option>
                    ))}
                  </select>
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className={labelClass} htmlFor={`block-start-${index}`}>Inicio</label>
                    <input
                      id={`block-start-${index}`}
                      type="time"
                      value={block.start_time}
                      onChange={(event) =>
                        setDraft((current) => ({
                          ...current,
                          blocks: current.blocks.map((item, i) => (i === index ? { ...item, start_time: event.target.value } : item)),
                        }))
                      }
                      className={inputClass}
                    />
                  </div>
                  <div>
                    <label className={labelClass} htmlFor={`block-end-${index}`}>Fin</label>
                    <input
                      id={`block-end-${index}`}
                      type="time"
                      value={block.end_time}
                      onChange={(event) =>
                        setDraft((current) => ({
                          ...current,
                          blocks: current.blocks.map((item, i) => (i === index ? { ...item, end_time: event.target.value } : item)),
                        }))
                      }
                      className={inputClass}
                    />
                  </div>
                </div>
                <div className="flex items-end gap-2 lg:col-span-2">
                  <div className="flex items-center gap-2 text-sm text-ink-soft">
                    <input
                      id={`block-frog-${index}`}
                      type="checkbox"
                      checked={block.is_frog}
                      onChange={(event) =>
                        setDraft((current) => ({
                          ...current,
                          blocks: current.blocks.map((item, i) => (i === index ? { ...item, is_frog: event.target.checked } : item)),
                        }))
                      }
                    />
                    <label htmlFor={`block-frog-${index}`}>Prioridad del día</label>
                  </div>
                  <button
                    type="button"
                    aria-label="Quitar bloque"
                    className="ml-auto min-h-11 rounded-lg border border-line px-3 text-danger"
                    onClick={() =>
                      setDraft((current) => ({
                        ...current,
                        blocks: current.blocks.length === 1 ? [defaultBlock()] : current.blocks.filter((_, i) => i !== index),
                      }))
                    }
                  >
                    ×
                  </button>
                </div>
              </div>
            ))}
            <div className="flex flex-wrap justify-between gap-2">
              <button
                type="button"
                className={secondaryButtonClass}
                onClick={() => setDraft((current) => ({ ...current, step: 0 }))}
              >
                Volver a pilares
              </button>
              <button type="button" className={primaryButtonClass} disabled={saveWeek.isPending} onClick={() => saveWeek.mutate()}>
                {saveWeek.isPending ? 'Guardando…' : 'Guardar semana y terminar'}
              </button>
            </div>
          </section>
        )}

        {error ? (
          <p role="alert" className={errorClass}>
            {error}
          </p>
        ) : null}
      </main>
    </div>
  )
}

function pow(pillar: GuidePillar): Record<string, unknown> {
  return {
    name: pillar.name.trim(),
    color_hex: pillar.color_hex,
    icon: pillar.icon,
    weekly_target_minutes: pillar.weekly_target_minutes,
  }
}
