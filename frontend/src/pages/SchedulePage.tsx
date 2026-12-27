import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState, type FormEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
import { api, getErrorMessage } from '../lib/api'
import { useI18n } from '../i18n'
import {
  formatDate,
  formatPoints,
  formatTime,
  isoDate,
  shortWeekday,
  shiftDate,
  weekdayLabel,
} from '../lib/format'
import { errorClass, helperClass, inputClass, labelClass, primaryButtonClass, secondaryButtonClass, successClass } from '../lib/styles'
import type { DailySchedule, Pillar, ScheduleBlock } from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Progress, Section } from '../components/ui'

async function fetchWeekTemplate(): Promise<ScheduleBlock[]> {
  const response = await api.get<{ data: ScheduleBlock[] }>('/schedule/week-template')
  return response.data.data
}

async function fetchPillars(): Promise<Pillar[]> {
  const response = await api.get<{ data: Pillar[] }>('/schedule/pillars')
  return response.data.data
}

async function fetchDay(date: string): Promise<DailySchedule> {
  const response = await api.get<{ data: DailySchedule }>(`/schedule/daily/${date}`)
  return response.data.data
}

const difficultyLabels = ['Routine', 'Medium', 'High effort', 'Critical']

interface DraftBlock {
  key: string
  pillar_id: number
  title: string
  day_of_week: number
  start_time: string
  end_time: string
  difficulty_level: number
  custom_points: number | null
  is_frog: boolean
  is_active: boolean
}

export function SchedulePage() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [searchParams] = useSearchParams()
  const [date, setDate] = useState(() => isoDate(new Date()))
  const [draft, setDraft] = useState<DraftBlock[] | null>(null)
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)
  const [togglingId, setTogglingId] = useState<number | null>(null)

  const weekQuery = useQuery({ queryKey: ['schedule', 'week-template'], queryFn: fetchWeekTemplate })
  const pillarsQuery = useQuery({ queryKey: ['schedule', 'pillars'], queryFn: fetchPillars })
  const dayQuery = useQuery({ queryKey: ['schedule', 'daily', date], queryFn: () => fetchDay(date) })

  useEffect(() => {
    const section = searchParams.get('section')
    if (!section) return
    const timer = window.setTimeout(() => {
      document.getElementById(section)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    }, 120)
    return () => window.clearTimeout(timer)
  }, [searchParams])

  useEffect(() => {
    if (weekQuery.data && draft === null) {
      setDraft(
        weekQuery.data.map((block, index) => ({
          key: `block-${block.id}-${index}`,
          pillar_id: block.pillar_id,
          title: block.title,
          day_of_week: block.day_of_week,
          start_time: block.start_time,
          end_time: block.end_time,
          difficulty_level: block.difficulty_level,
          custom_points: block.custom_points,
          is_frog: block.is_frog,
          is_active: block.is_active,
        })),
      )
    }
  }, [weekQuery.data, draft])

  const saveWeek = useMutation({
    mutationFn: async () => {
      const blocks = (draft ?? []).map(({ key: _key, ...block }) => block)
      await api.post('/schedule/week-template', { blocks })
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['schedule'] })
      setMessage({
        tone: 'success',
        text: t('Week template saved. Today’s pending tasks will follow the new blocks.'),
      })
    },
    onError: (error) => setMessage({ tone: 'error', text: getErrorMessage(error) }),
  })

  const toggle = useMutation({
    mutationFn: async (taskId: number) => {
      const response = await api.post<{ data: DailySchedule }>(`/schedule/daily/${taskId}/toggle-check`)
      return response.data.data
    },
    onMutate: async (taskId) => {
      await queryClient.cancelQueries({ queryKey: ['schedule', 'daily', date] })
      const previous = queryClient.getQueryData<DailySchedule>(['schedule', 'daily', date])
      setTogglingId(taskId)

      if (previous) {
        queryClient.setQueryData<DailySchedule>(['schedule', 'daily', date], (current) => {
          if (!current) return current
          const tasks = current.tasks.map((task) => {
            if (task.id !== taskId) return task
            const nextStatus = task.status === 'completed' ? 'pending' : 'completed'
            return { ...task, status: nextStatus as 'pending' | 'completed' }
          })
          const completed = tasks.filter((task) => task.status === 'completed').length
          return { ...current, tasks, completed }
        })
      }

      return { previous }
    },
    onError: (error, _taskId, context) => {
      if (context?.previous) {
        queryClient.setQueryData(['schedule', 'daily', date], context.previous)
      }
      setMessage({ tone: 'error', text: getErrorMessage(error) })
    },
    onSuccess: (data) => {
      queryClient.setQueryData(['schedule', 'daily', date], data)
      queryClient.invalidateQueries({ queryKey: ['me'] })
      queryClient.invalidateQueries({ queryKey: ['rewards'] })
    },
    onSettled: () => setTogglingId(null),
  })

  const pillars = pillarsQuery.data ?? []
  const day = dayQuery.data
  const difficultyLabel = (level: number) => {
    const label = difficultyLabels[level - 1]
    return label ? t(label) : t('Level {level}', { level })
  }

  const pillarForm = (
    <PillarForm
      onCreated={() => {
        queryClient.invalidateQueries({ queryKey: ['schedule', 'pillars'] })
      }}
    />
  )

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('Schedule')}
        title={t('Build the week. Check off the day.')}
        description={t(
          'Your ideal week is a template. Each morning VeyraLife instantiates today’s tasks from it, so check-ins earn points and keep the streak alive.',
        )}
      />

      {message && (
        <p
          role={message.tone === 'error' ? 'alert' : 'status'}
          aria-live="polite"
          className={message.tone === 'error' ? errorClass : successClass}
        >
          {message.text}
        </p>
      )}

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]">
        <Section
          id="today"
          title={t('Today')}
          description={formatDate(date)}
          action={
            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => setDate((current) => shiftDate(current, -1))}
                className={`${secondaryButtonClass} px-3 py-1.5`}
              >
                {t('← Prev')}
              </button>
              <button
                type="button"
                onClick={() => setDate(() => isoDate(new Date()))}
                className={`${secondaryButtonClass} px-3 py-1.5`}
              >
                {t('Today')}
              </button>
              <button
                type="button"
                onClick={() => setDate((current) => shiftDate(current, 1))}
                disabled={date >= isoDate(new Date())}
                className={`${secondaryButtonClass} px-3 py-1.5`}
              >
                {t('Next →')}
              </button>
            </div>
          }
        >
          {dayQuery.isLoading ? (
            <p className="text-sm text-muted">{t('Loading the day…')}</p>
          ) : dayQuery.isError ? (
            <ErrorNote message={getErrorMessage(dayQuery.error)} />
          ) : day ? (
            <>
              <div className="flex flex-wrap items-center justify-between gap-4 rounded-lg bg-paper px-4 py-3">
                <div>
                  <p className="text-xs font-medium text-muted">{t('Daily completion')}</p>
                  <p className="mt-0.5 text-2xl font-semibold tabular-nums text-ink">
                    {day.completed} / {day.total}
                    <span className="ml-2 text-sm font-normal text-muted">
                      {day.completion_pct}%
                    </span>
                  </p>
                </div>
                <div className="text-right">
                  <p className="text-xs font-medium text-muted">{t('Points today')}</p>
                  <p className="mt-0.5 text-2xl font-semibold tabular-nums text-ink">
                    {formatPoints(day.points_earned)}
                  </p>
                </div>
              </div>

              <div className="mt-4">
                <Progress pct={day.completion_pct} label={t('Daily completion')} />
              </div>

              <p className="mt-3 text-xs leading-5 text-muted">
                {day.can_check_in
                  ? day.grace_window.enabled
                    ? t('Check-in open today, and yesterday is still open until {time}.', {
                        time: day.grace_window.until,
                      })
                    : t('Check-in is open for today only.')
                  : t('This day is outside the check-in window.')}
              </p>

              {day.tasks.length === 0 ? (
                <div className="mt-4">
                  <EmptyState
                    title={t('Nothing scheduled for this day')}
                    description={t(
                      'Add blocks to {day} in the week template and they will appear here automatically.',
                      { day: weekdayLabel(new Date(`${date}T12:00:00`).getDay()) },
                    )}
                  />
                </div>
              ) : (
                <ul className="mt-4 space-y-2">
                  {day.tasks.map((task) => {
                    const completed = task.status === 'completed'
                    return (
                      <li
                        key={task.id}
                        className={`flex items-center gap-3 rounded-lg border px-3.5 py-3 transition-colors ${
                          completed ? 'border-brand/25 bg-brand-soft/40' : 'border-line bg-surface'
                        }`}
                      >
                        <input
                          id={`task-${task.id}`}
                          type="checkbox"
                          checked={completed}
                          disabled={!day.can_check_in || togglingId === task.id}
                          onChange={() => toggle.mutate(task.id)}
                          className="h-5 w-5 shrink-0 rounded border-line-strong accent-brand"
                        />
                        <label htmlFor={`task-${task.id}`} className="min-w-0 flex-1 cursor-pointer">
                          <span
                            className={`block text-sm font-medium ${
                              completed ? 'text-muted line-through' : 'text-ink'
                            }`}
                          >
                            {task.title}
                          </span>
                          <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted">
                            <span className="tabular-nums">
                              {formatTime(task.start_time)}–{formatTime(task.end_time)}
                            </span>
                            {task.pillar ? (
                              <span className="inline-flex items-center gap-1">
                                <span
                                  aria-hidden="true"
                                  className="inline-block h-2 w-2 rounded-full"
                                  style={{ backgroundColor: task.pillar.color_hex }}
                                />
                                {task.pillar.name}
                              </span>
                            ) : null}
                            <span>{difficultyLabel(task.difficulty_level)}</span>
                            {task.is_frog ? <Badge tone="accent">{t('Frog')}</Badge> : null}
                          </span>
                        </label>
                        <span className="shrink-0 text-sm font-semibold tabular-nums text-ink">
                          +{task.points_value}
                        </span>
                      </li>
                    )
                  })}
                </ul>
              )}

              <div className="mt-5 flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-line pt-4 text-xs text-muted">
                <span>
                  {t('Streak:')}{' '}
                  <strong className="text-ink">
                    {t('{days} days', { days: day.streak.current })}
                  </strong>{' '}
                  · {t('best {days}', { days: day.streak.longest })}
                </span>
                <span>
                  {t('Target {days} days for {multiplier}x points', {
                    days: day.streak.target_days,
                    multiplier: day.streak.multiplier,
                  })}
                </span>
                {day.wallet_points !== undefined ? (
                  <span>
                    {t('Wallet:')}{' '}
                    <strong className="text-ink">
                      {t('{points} pts', { points: formatPoints(day.wallet_points) })}
                    </strong>
                  </span>
                ) : null}
              </div>
            </>
          ) : null}
        </Section>

        <Section
          id="week-template"
          title={t('Week template')}
          description={t('Blocks are copied into daily tasks when a day starts.')}
          action={
            <button
              type="button"
              onClick={() => saveWeek.mutate()}
              disabled={saveWeek.isPending || draft === null}
              className={`${primaryButtonClass} w-full sm:w-auto`}
            >
              {saveWeek.isPending ? t('Saving…') : t('Save template')}
            </button>
          }
        >
          {weekQuery.isLoading ? (
            <p className="text-sm text-muted">{t('Loading template…')}</p>
          ) : weekQuery.isError ? (
            <ErrorNote message={getErrorMessage(weekQuery.error)} />
          ) : (
            <WeekEditor draft={draft ?? []} setDraft={setDraft} pillars={pillars} />
          )}
        </Section>
      </div>

      <div className="grid gap-6 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
        <div>{pillarForm}</div>
        <Section
          id="pillars"
          title={t('Pillars')}
          description={t('Life areas that group your tasks and color the calendar.')}
        >
          {pillars.length === 0 ? (
            <p className="text-sm text-muted">
              {t('No pillars yet. Create one to start scheduling.')}
            </p>
          ) : (
            <ul className="grid gap-2 sm:grid-cols-2">
              {pillars.map((pillar) => (
                <li
                  key={pillar.id}
                  className="flex items-center gap-3 rounded-lg border border-line px-3.5 py-3"
                >
                  <span
                    aria-hidden="true"
                    className="inline-block h-3 w-3 shrink-0 rounded-full"
                    style={{ backgroundColor: pillar.color_hex }}
                  />
                  <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-ink">{pillar.name}</p>
                    <p className="text-xs text-muted">
                      {pillar.icon} ·{' '}
                      {t('{minutes} min / week', { minutes: pillar.weekly_target_minutes })}
                    </p>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Section>
      </div>
    </div>
  )
}

function WeekEditor({
  draft,
  setDraft,
  pillars,
}: {
  draft: DraftBlock[]
  setDraft: (updater: (current: DraftBlock[] | null) => DraftBlock[] | null) => void
  pillars: Pillar[]
}) {
  const { t } = useI18n()
  const [day, setDay] = useState(1)
  const [pillarId, setPillarId] = useState('')
  const [title, setTitle] = useState('')
  const [start, setStart] = useState('08:00')
  const [end, setEnd] = useState('09:00')
  const [difficulty, setDifficulty] = useState('1')
  const [frog, setFrog] = useState(false)

  const hasPillars = pillars.length > 0

  function addBlock(event: FormEvent) {
    event.preventDefault()

    if (!hasPillars) return

    const selectedPillar = pillarId === '' ? pillars[0].id : Number(pillarId)
    const startTime = start.length === 5 ? start : `${start}:00`
    const endTime = end.length === 5 ? end : `${end}:00`

    setDraft((current) => [
      ...(current ?? []),
      {
        key: `draft-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
        pillar_id: selectedPillar,
        title: title.trim(),
        day_of_week: day,
        start_time: startTime,
        end_time: endTime,
        difficulty_level: Number(difficulty) || 1,
        custom_points: null,
        is_frog: frog,
        is_active: true,
      },
    ])

    setTitle('')
  }

  function removeBlock(key: string) {
    setDraft((current) => (current ?? []).filter((block) => block.key !== key))
  }

  return (
    <div>
      <div className="grid grid-cols-1 gap-2 min-[420px]:grid-cols-2">
        {Array.from({ length: 7 }, (_, index) => index).map((weekday) => {
          const blocks = draft
            .filter((block) => block.day_of_week === weekday)
            .sort((left, right) => left.start_time.localeCompare(right.start_time))

          return (
            <div key={weekday} className="rounded-lg border border-line p-3">
              <p className="text-xs font-semibold text-ink-soft">{shortWeekday(weekday)}</p>
              {blocks.length === 0 ? (
                <p className="mt-1.5 text-xs text-muted">{t('Rest day')}</p>
              ) : (
                <ul className="mt-2 space-y-1.5">
                  {blocks.map((block) => {
                    const pillar = pillars.find((item) => item.id === block.pillar_id)
                    return (
                      <li key={block.key} className="flex items-start gap-2 text-xs">
                        <span
                          aria-hidden="true"
                          className="mt-1 inline-block h-2 w-2 shrink-0 rounded-full"
                          style={{ backgroundColor: pillar?.color_hex ?? '#5E83BA' }}
                        />
                        <span className="min-w-0 flex-1">
                          <span className="block truncate font-medium text-ink">
                            {block.title}
                            {block.is_frog ? ` · ${t('frog')}` : ''}
                          </span>
                          <span className="block text-muted tabular-nums">
                            {formatTime(block.start_time)}–{formatTime(block.end_time)} ·{' '}
                            {pillar?.name ?? t('Pillar')}
                          </span>
                        </span>
                        <button
                          type="button"
                          onClick={() => removeBlock(block.key)}
                          aria-label={t('Remove {title}', { title: block.title })}
                          className="text-muted transition-colors hover:text-danger focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/20"
                        >
                          ×
                        </button>
                      </li>
                    )
                  })}
                </ul>
              )}
            </div>
          )
        })}
      </div>

      <form onSubmit={addBlock} className="mt-5 border-t border-line pt-5">
        <p className="text-sm font-medium text-ink">{t('Add a block')}</p>
        <div className="mt-3 grid gap-3 sm:grid-cols-2">
          <div>
            <label htmlFor="block-title" className={labelClass}>
              {t('Title')}
            </label>
            <input
              id="block-title"
              required
              value={title}
              onChange={(event) => setTitle(event.target.value)}
              className={inputClass}
              placeholder={t('Gym, deep work, English…')}
            />
          </div>
          <div>
            <label htmlFor="block-pillar" className={labelClass}>
              {t('Pillar')}
            </label>
            <select
              id="block-pillar"
              value={pillarId}
              onChange={(event) => setPillarId(event.target.value)}
              disabled={!hasPillars}
              className={inputClass}
            >
              {hasPillars ? (
                pillars.map((pillar) => (
                  <option key={pillar.id} value={pillar.id}>
                    {pillar.name}
                  </option>
                ))
              ) : (
                <option value="">{t('Create a pillar first')}</option>
              )}
            </select>
          </div>
          <div>
            <label htmlFor="block-day" className={labelClass}>
              {t('Day')}
            </label>
            <select
              id="block-day"
              value={day}
              onChange={(event) => setDay(Number(event.target.value))}
              className={inputClass}
            >
              {Array.from({ length: 7 }, (_, index) => index).map((weekday) => (
                <option key={weekday} value={weekday}>
                  {weekdayLabel(weekday)}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="block-difficulty" className={labelClass}>
              {t('Difficulty')}
            </label>
            <select
              id="block-difficulty"
              value={difficulty}
              onChange={(event) => setDifficulty(event.target.value)}
              className={inputClass}
            >
              {difficultyLabels.map((label, index) => (
                <option key={label} value={index + 1}>
                  {t('Level {level} · {difficulty}', {
                    level: index + 1,
                    difficulty: t(label),
                  })}
                </option>
              ))}
            </select>
          </div>
          <div className="grid grid-cols-2 gap-3 sm:col-span-2">
            <div>
              <label htmlFor="block-start" className={labelClass}>
                {t('Start')}
              </label>
              <input
                id="block-start"
                type="time"
                required
                value={start}
                onChange={(event) => setStart(event.target.value)}
                className={inputClass}
              />
            </div>
            <div>
              <label htmlFor="block-end" className={labelClass}>
                {t('End')}
              </label>
              <input
                id="block-end"
                type="time"
                required
                value={end}
                onChange={(event) => setEnd(event.target.value)}
                className={inputClass}
              />
            </div>
          </div>
          <label className="flex items-center gap-2.5 text-sm text-ink-soft sm:col-span-2">
            <input
              type="checkbox"
              checked={frog}
              onChange={(event) => setFrog(event.target.checked)}
              className="h-4 w-4 rounded border-line-strong accent-brand"
            />
            {t('Mark as the frog (most important block of the day)')}
          </label>
        </div>
        <p className={helperClass}>
          {t('Points come from your settings ladder unless the task is created with custom points.')}
        </p>
        <button
          type="submit"
          disabled={!hasPillars}
          className={`${secondaryButtonClass} mt-4 w-full sm:w-auto`}
        >
          {t('Add block')}
        </button>
      </form>
    </div>
  )
}

function PillarForm({ onCreated }: { onCreated: () => void }) {
  const { t } = useI18n()
  const [name, setName] = useState('')
  const [color, setColor] = useState('#3A4E7A')
  const [icon, setIcon] = useState('star')
  const [target, setTarget] = useState('120')
  const [error, setError] = useState<string | null>(null)

  const mutation = useMutation({
    mutationFn: async () => {
      await api.post('/schedule/pillars', {
        name,
        color_hex: color,
        icon,
        weekly_target_minutes: Number(target) || 0,
      })
    },
    onSuccess: () => {
      setName('')
      setError(null)
      onCreated()
    },
    onError: (requestError) => setError(getErrorMessage(requestError)),
  })

  return (
    <Section title={t('New pillar')} description={t('Every block belongs to a life pillar.')}>
      <form
        className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto_auto_auto] sm:items-end"
        onSubmit={(event) => {
          event.preventDefault()
          mutation.mutate()
        }}
      >
        <div>
          <label htmlFor="pillar-name" className={labelClass}>
            {t('Name')}
          </label>
          <input
            id="pillar-name"
            required
            value={name}
            onChange={(event) => setName(event.target.value)}
            className={inputClass}
            placeholder={t('Health')}
          />
        </div>
        <div>
          <label htmlFor="pillar-color" className={labelClass}>
            {t('Color')}
          </label>
          <input
            id="pillar-color"
            type="color"
            value={color}
            onChange={(event) => setColor(event.target.value.toUpperCase())}
            className="h-11 w-full max-w-24 cursor-pointer rounded-lg border border-line bg-surface p-1 sm:h-10 sm:w-12"
          />
        </div>
        <div>
          <label htmlFor="pillar-icon" className={labelClass}>
            {t('Icon')}
          </label>
          <input
            id="pillar-icon"
            required
            value={icon}
            onChange={(event) => setIcon(event.target.value)}
            className={`${inputClass} w-full sm:w-28`}
            placeholder={t('heart')}
          />
        </div>
        <div>
          <label htmlFor="pillar-target" className={labelClass}>
            {t('Min / week')}
          </label>
          <input
            id="pillar-target"
            type="number"
            min={0}
            max={10080}
            value={target}
            onChange={(event) => setTarget(event.target.value)}
            className={`${inputClass} w-full sm:w-28`}
          />
        </div>
        <div className="flex flex-wrap items-center gap-3 sm:col-span-4">
          <button
            type="submit"
            disabled={mutation.isPending}
            className={`${secondaryButtonClass} w-full sm:w-auto`}
          >
            {mutation.isPending ? t('Adding…') : t('Add pillar')}
          </button>
          {error ? <span className="text-sm text-danger">{error}</span> : null}
        </div>
      </form>
    </Section>
  )
}
