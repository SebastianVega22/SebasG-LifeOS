import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import type { FormEvent } from 'react'
import { api, getErrorMessage } from '../lib/api'
import { formatDate, formatDateTime, formatMoney, isoDate } from '../lib/format'
import {
  errorClass,
  helperClass,
  inputClass,
  labelClass,
  primaryButtonClass,
  secondaryButtonClass,
  successClass,
} from '../lib/styles'
import type {
  FuelLog,
  FuelMetrics,
  MaintenanceItem,
  MaintenanceLog,
  MaintenanceRuleStatus,
  TireLog,
  TireStatus,
  UserSettings,
  Vehicle,
  VehicleDocument,
  VehicleNotification,
  VehicleOverview,
  VehicleSettings,
  VolumeUnit,
} from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Section, Stat } from '../components/ui'

type Tab = 'overview' | 'fuel' | 'maintenance' | 'rules' | 'documents' | 'tires'
type Notify = (tone: 'error' | 'success', text: string) => void

const fallbackVehicleSettings: VehicleSettings = {
  default_volume_unit: 'gal',
  near_km_pct: 10,
  near_days: 30,
  consumption_anomaly_pct: 20,
  fuel_types: ['gasoline', 'diesel', 'hybrid', 'gas', 'electric'],
  fuel_grades: ['corriente', 'extra', 'diesel'],
  maintenance_types: ['preventive', 'corrective'],
  maintenance_categories: [
    'oil_filters',
    'brakes',
    'suspension',
    'timing_belt',
    'tires',
    'electrical',
    'bodywork',
    'other',
  ],
  document_types: ['soat', 'rtm', 'tax', 'insurance', 'extinguisher'],
  document_warning_days: [30, 15, 7],
  odometer_reminder_days: 15,
  tire_rotation_km: 10000,
  tire_actions: ['purchase', 'rotation', 'alignment', 'balancing'],
}

const categoryLabels: Record<string, string> = {
  oil_filters: 'Aceite y filtros',
  brakes: 'Frenos',
  suspension: 'Suspensión',
  timing_belt: 'Correas / repartición',
  tires: 'Llantas',
  electrical: 'Electricidad',
  bodywork: 'Carrocería',
  other: 'Otros',
}

const fuelTypeLabels: Record<string, string> = {
  gasoline: 'Gasolina',
  diesel: 'Diésel',
  hybrid: 'Híbrido',
  gas: 'Gas',
  electric: 'Eléctrico',
}

const fuelGradeLabels: Record<string, string> = {
  corriente: 'Corriente',
  extra: 'Extra',
  diesel: 'Diésel',
}

const maintenanceTypeLabels: Record<string, string> = {
  preventive: 'Preventivo',
  corrective: 'Correctivo',
}

const documentTypeLabels: Record<string, string> = {
  soat: 'SOAT',
  rtm: 'RTM',
  tax: 'Impuesto vehicular',
  insurance: 'Póliza todo riesgo',
  extinguisher: 'Extintor / kit de carretera',
}

const tireActionLabels: Record<string, string> = {
  purchase: 'Compra',
  rotation: 'Rotación',
  alignment: 'Alineación',
  balancing: 'Balanceo',
}

const statusLabels: Record<MaintenanceRuleStatus['status'], string> = {
  ok: 'Al día',
  near: 'Próximo',
  overdue: 'Vencido',
}

const statusTones: Record<MaintenanceRuleStatus['status'], 'success' | 'accent' | 'danger'> = {
  ok: 'success',
  near: 'accent',
  overdue: 'danger',
}

const tabs: { id: Tab; label: string }[] = [
  { id: 'overview', label: 'Resumen' },
  { id: 'fuel', label: 'Tanqueadas' },
  { id: 'maintenance', label: 'Mantenimiento' },
  { id: 'rules', label: 'Plan y semáforo' },
  { id: 'documents', label: 'Bóveda legal' },
  { id: 'tires', label: 'Llantas' },
]

function labelFor(labels: Record<string, string>, value: string | null): string {
  if (!value) return '—'
  return labels[value] ?? value
}

function numberLabel(value: string | number | null, digits = 0): string {
  if (value === null) return '—'
  const numeric = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(numeric)) return '—'
  return new Intl.NumberFormat('es-CO', { maximumFractionDigits: digits }).format(numeric)
}

async function fetchVehicles(): Promise<Vehicle[]> {
  const response = await api.get<{ data: Vehicle[] }>('/vehicles')
  return response.data.data
}

async function fetchSettings(): Promise<UserSettings> {
  const response = await api.get<{ data: UserSettings }>('/settings')
  return response.data.data
}

async function fetchOverview(vehicleId: number): Promise<VehicleOverview> {
  const response = await api.get<{ data: VehicleOverview }>(`/vehicles/${vehicleId}`)
  return response.data.data
}

async function fetchFuelLogs(vehicleId: number): Promise<{ logs: FuelLog[]; metrics: FuelMetrics }> {
  const response = await api.get<{ data: { logs: FuelLog[]; metrics: FuelMetrics } }>(
    `/vehicles/${vehicleId}/fuel-logs`,
  )
  return response.data.data
}

async function fetchMaintenanceLogs(vehicleId: number): Promise<MaintenanceLog[]> {
  const response = await api.get<{ data: MaintenanceLog[] }>(
    `/vehicles/${vehicleId}/maintenance-logs`,
  )
  return response.data.data
}

async function fetchRules(vehicleId: number): Promise<MaintenanceRuleStatus[]> {
  const response = await api.get<{ data: MaintenanceRuleStatus[] }>(
    `/vehicles/${vehicleId}/maintenance-rules`,
  )
  return response.data.data
}

async function fetchDocuments(vehicleId: number): Promise<VehicleDocument[]> {
  const response = await api.get<{ data: VehicleDocument[] }>(`/vehicles/${vehicleId}/documents`)
  return response.data.data
}

async function fetchTireLogs(vehicleId: number): Promise<{ logs: TireLog[]; status: TireStatus }> {
  const response = await api.get<{ data: { logs: TireLog[]; status: TireStatus } }>(
    `/vehicles/${vehicleId}/tire-logs`,
  )
  return response.data.data
}

async function fetchNotifications(vehicleId: number): Promise<VehicleNotification[]> {
  const response = await api.get<{ data: VehicleNotification[] }>('/notifications', {
    params: { vehicle_id: vehicleId },
  })
  return response.data.data
}

export function VehiclesPage() {
  const queryClient = useQueryClient()
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [tab, setTab] = useState<Tab>('overview')
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)

  const vehiclesQuery = useQuery({ queryKey: ['vehicles'], queryFn: fetchVehicles })
  const settingsQuery = useQuery({ queryKey: ['settings'], queryFn: fetchSettings })

  const vehicles = vehiclesQuery.data ?? []
  const vehicleSettings = settingsQuery.data?.vehicle ?? fallbackVehicleSettings
  const currency = settingsQuery.data?.currency ?? 'COP'
  const selected = vehicles.find((vehicle) => vehicle.id === selectedId) ?? null

  useEffect(() => {
    if (vehicles.length === 0) {
      if (selectedId !== null) setSelectedId(null)
      return
    }

    if (selectedId === null || !vehicles.some((vehicle) => vehicle.id === selectedId)) {
      setSelectedId(vehicles[0].id)
    }
  }, [vehicles, selectedId])

  function notify(tone: 'error' | 'success', text: string) {
    setMessage({ tone, text })
  }

  function invalidateVehicles() {
    queryClient.invalidateQueries({ queryKey: ['vehicles'] })
  }

  async function handleVehicleCreated(vehicle: Vehicle) {
    await queryClient.invalidateQueries({ queryKey: ['vehicles'] })
    setSelectedId(vehicle.id)
    setTab('overview')
    notify('success', `${vehicle.brand} ${vehicle.model} (${vehicle.plate}) agregado.`)
  }

  if (vehiclesQuery.isLoading) {
    return <p className="text-sm text-muted">Cargando vehículos…</p>
  }

  if (vehiclesQuery.isError) {
    return <ErrorNote message={getErrorMessage(vehiclesQuery.error)} />
  }

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Mi vehículo"
        title="Odómetro maestro, consumo real y mantenimiento al día."
        description="Registra tus tanqueadas y mantenimientos. El odómetro maestro se actualiza solo y el semáforo te avisa qué toca pronto o ya está vencido."
      />

      {message ? (
        <p
          role={message.tone === 'error' ? 'alert' : 'status'}
          aria-live="polite"
          className={message.tone === 'error' ? errorClass : successClass}
        >
          {message.text}
        </p>
      ) : null}

      <VehicleCreateForm
        settings={vehicleSettings}
        onCreated={handleVehicleCreated}
        onError={(text) => notify('error', text)}
      />

      {selected === null ? (
        <EmptyState
          title="Aún no tienes vehículos"
          description="Agrega tu primer vehículo con su placa, odómetro actual y tipo de combustible para empezar a medir consumo y mantenimiento."
        />
      ) : (
        <>
          <div className="flex flex-col gap-3 rounded-xl border border-line bg-surface p-4 sm:flex-row sm:items-center sm:justify-between">
            <label className="flex flex-1 items-center gap-3 text-sm font-medium text-ink">
              <span className="whitespace-nowrap text-muted">Vehículo</span>
              <select
                value={selected.id}
                onChange={(event) => {
                  setSelectedId(Number(event.target.value))
                  setMessage(null)
                }}
                className={inputClass}
              >
                {vehicles.map((vehicle) => (
                  <option key={vehicle.id} value={vehicle.id}>
                    {vehicle.brand} {vehicle.model} {vehicle.year} · {vehicle.plate}
                  </option>
                ))}
              </select>
            </label>
            <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
              <Badge tone="brand">Placa {selected.plate}</Badge>
              <Badge>Último dígito {selected.plate_last_digit}</Badge>
              <Badge>
                Odómetro {numberLabel(selected.current_odometer, 0)} km
              </Badge>
            </div>
          </div>

          <div className="flex flex-wrap gap-2 border-b border-line pb-2">
            {tabs.map((item) => (
              <button
                key={item.id}
                type="button"
                onClick={() => setTab(item.id)}
                className={
                  tab === item.id
                    ? 'rounded-lg bg-brand-soft px-3 py-2 text-sm font-semibold text-brand'
                    : 'rounded-lg px-3 py-2 text-sm font-medium text-muted hover:bg-surface hover:text-ink'
                }
              >
                {item.label}
              </button>
            ))}
          </div>

          {tab === 'overview' && (
            <OverviewTab
              vehicleId={selected.id}
              currency={currency}
              notify={notify}
              onChanged={invalidateVehicles}
              onDeleted={async () => {
                await queryClient.invalidateQueries({ queryKey: ['vehicles'] })
                setSelectedId(null)
              }}
            />
          )}

          {tab === 'fuel' && (
            <FuelTab
              vehicleId={selected.id}
              volumeUnit={selected.volume_unit}
              settings={vehicleSettings}
              currency={currency}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'maintenance' && (
            <MaintenanceTab
              vehicleId={selected.id}
              settings={vehicleSettings}
              currency={currency}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'rules' && (
            <RulesTab
              vehicleId={selected.id}
              settings={vehicleSettings}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'documents' && (
            <DocumentsTab
              vehicleId={selected.id}
              settings={vehicleSettings}
              currency={currency}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'tires' && (
            <TiresTab
              vehicleId={selected.id}
              settings={vehicleSettings}
              currency={currency}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}
        </>
      )}
    </div>
  )
}

function VehicleCreateForm({
  settings,
  onCreated,
  onError,
}: {
  settings: VehicleSettings
  onCreated: (vehicle: Vehicle) => Promise<void> | void
  onError: (text: string) => void
}) {
  const [open, setOpen] = useState(false)
  const createVehicle = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      const response = await api.post<{ data: Vehicle }>('/vehicles', payload)
      return response.data.data
    },
    onSuccess: async (vehicle) => {
      setOpen(false)
      await onCreated(vehicle)
    },
    onError: (error) => onError(getErrorMessage(error)),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const nullable = (key: string): string | null => {
      const value = String(form.get(key) ?? '').trim()
      return value === '' ? null : value
    }

    createVehicle.mutate({
      brand: String(form.get('brand') ?? '').trim(),
      model: String(form.get('model') ?? '').trim(),
      year: Number(form.get('year')),
      plate: String(form.get('plate') ?? '').trim(),
      vin: nullable('vin'),
      engine_number: nullable('engine_number'),
      engine_displacement: nullable('engine_displacement'),
      fuel_type: String(form.get('fuel_type') ?? 'gasoline'),
      tank_capacity: nullable('tank_capacity'),
      volume_unit: String(form.get('volume_unit') ?? settings.default_volume_unit),
      current_odometer: String(form.get('current_odometer') ?? '0'),
    })
  }

  return (
    <Section
      title="Agregar vehículo"
      description="La placa define el último dígito; el odómetro actual será tu punto de partida."
      action={
        <button type="button" className={secondaryButtonClass} onClick={() => setOpen(!open)}>
          {open ? 'Cerrar' : 'Nuevo vehículo'}
        </button>
      }
    >
      {open ? (
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div>
            <label className={labelClass} htmlFor="vehicle-brand">
              Marca
            </label>
            <input id="vehicle-brand" name="brand" required className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-model">
              Modelo
            </label>
            <input id="vehicle-model" name="model" required className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-year">
              Año
            </label>
            <input
              id="vehicle-year"
              name="year"
              type="number"
              min={1900}
              max={new Date().getFullYear() + 1}
              defaultValue={new Date().getFullYear()}
              required
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-plate">
              Placa
            </label>
            <input
              id="vehicle-plate"
              name="plate"
              required
              placeholder="ABC123"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-vin">
              VIN / Chasis
            </label>
            <input id="vehicle-vin" name="vin" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-engine-number">
              Número de motor
            </label>
            <input id="vehicle-engine-number" name="engine_number" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-displacement">
              Cilindraje (cc)
            </label>
            <input
              id="vehicle-displacement"
              name="engine_displacement"
              type="number"
              min={0}
              step="0.01"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-fuel-type">
              Tipo de combustible
            </label>
            <select id="vehicle-fuel-type" name="fuel_type" className={inputClass}>
              {settings.fuel_types.map((fuelType) => (
                <option key={fuelType} value={fuelType}>
                  {labelFor(fuelTypeLabels, fuelType)}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-tank-capacity">
              Capacidad del tanque
            </label>
            <input
              id="vehicle-tank-capacity"
              name="tank_capacity"
              type="number"
              min={0}
              step="0.01"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-volume-unit">
              Unidad de volumen
            </label>
            <select
              id="vehicle-volume-unit"
              name="volume_unit"
              defaultValue={settings.default_volume_unit}
              className={inputClass}
            >
              <option value="gal">Galones (gal)</option>
              <option value="l">Litros (L)</option>
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="vehicle-odometer">
              Odómetro actual (km)
            </label>
            <input
              id="vehicle-odometer"
              name="current_odometer"
              type="number"
              min={0}
              step="0.01"
              defaultValue={0}
              required
              className={inputClass}
            />
          </div>
          <div className="flex items-end">
            <button type="submit" disabled={createVehicle.isPending} className={primaryButtonClass}>
              {createVehicle.isPending ? 'Guardando…' : 'Guardar vehículo'}
            </button>
          </div>
        </form>
      ) : (
        <p className={helperClass}>
          Un vehículo por placa. Puedes registrar varios (carro, moto, camioneta) y cambiar entre
          ellos arriba.
        </p>
      )}
    </Section>
  )
}

function OverviewTab({
  vehicleId,
  currency,
  notify,
  onChanged,
  onDeleted,
}: {
  vehicleId: number
  currency: string
  notify: Notify
  onChanged: () => void
  onDeleted: () => Promise<void> | void
}) {
  const [showCorrection, setShowCorrection] = useState(false)
  const overviewQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'overview'],
    queryFn: () => fetchOverview(vehicleId),
  })
  const notificationsQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'notifications'],
    queryFn: () => fetchNotifications(vehicleId),
  })

  const markNotificationRead = useMutation({
    mutationFn: async (notificationId: string) => {
      await api.post(`/notifications/${notificationId}/read`)
    },
    onSuccess: () => {
      notificationsQuery.refetch()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const correctOdometer = useMutation({
    mutationFn: async (payload: { odometer: string; reason: string | null }) => {
      await api.post(`/vehicles/${vehicleId}/odometer-correction`, payload)
    },
    onSuccess: () => {
      setShowCorrection(false)
      notify('success', 'Odómetro maestro corregido.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteVehicle = useMutation({
    mutationFn: async () => {
      await api.delete(`/vehicles/${vehicleId}`)
    },
    onSuccess: async () => {
      notify('success', 'Vehículo eliminado.')
      await onDeleted()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  if (overviewQuery.isLoading) return <p className="text-sm text-muted">Cargando resumen…</p>
  if (overviewQuery.isError || !overviewQuery.data) {
    return <ErrorNote message={getErrorMessage(overviewQuery.error)} />
  }

  const { vehicle, fuel_metrics: metrics, maintenance_rules: rules, summary } = overviewQuery.data
  const unit = metrics.efficiency_unit
  const notifications = notificationsQuery.data ?? []

  return (
    <div className="space-y-6">
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Stat
          label="Odómetro maestro"
          value={`${numberLabel(vehicle.current_odometer, 0)} km`}
          hint={`${vehicle.brand} ${vehicle.model} ${vehicle.year} · Placa ${vehicle.plate}`}
        />
        <Stat
          label="Rendimiento real"
          value={metrics.efficiency ? `${numberLabel(metrics.efficiency, 2)} ${unit}` : 'Sin datos'}
          hint="Método full-to-full entre tanqueadas llenas"
          tone="brand"
        />
        <Stat
          label={`Costo por km`}
          value={metrics.cost_per_km ? formatMoney(metrics.cost_per_km, currency) : 'Sin datos'}
          hint="Combustible de los tramos medidos"
        />
        <Stat
          label="Promedio mensual"
          value={metrics.monthly_km ? `${numberLabel(metrics.monthly_km, 1)} km/mes` : 'Sin datos'}
          hint="Calculado con tus tanqueadas"
        />
      </div>

      <div className="grid gap-4 sm:grid-cols-3">
        <Stat
          label="Gasto en combustible"
          value={formatMoney(summary.total_fuel_cost, currency)}
          hint={`${summary.fuel_logs_count} tanqueada(s) registrada(s)`}
        />
        <Stat
          label="Gasto en mantenimiento"
          value={formatMoney(summary.total_maintenance_cost, currency)}
          hint={`${summary.maintenance_logs_count} mantenimiento(s) registrado(s)`}
        />
        <Stat
          label="Alertas del semáforo"
          value={`${summary.alerts_count}`}
          hint={`${summary.overdue_count} vencida(s) · ${numberLabel(metrics.pending_volume, 2)} ${metrics.volume_unit} parciales sin cerrar`}
          tone={summary.overdue_count > 0 ? 'danger' : summary.alerts_count > 0 ? 'accent' : 'neutral'}
        />
      </div>

      <Section
        title="Avisos del vehículo"
        description="Alertas generadas por el escáner diario: vencimientos legales, mantenimiento, consumo, llantas y odómetro. Telegram y correo quedan pendientes de conectar."
      >
        {notifications.length === 0 ? (
          <p className={helperClass}>
            Sin avisos por ahora. El escáner corre a diario a las 8:00 a.m. y también puedes
            ejecutarlo con <code>php artisan vehicles:scan-alerts</code>.
          </p>
        ) : (
          <ul className="space-y-2">
            {notifications.slice(0, 8).map((notification) => (
              <li
                key={notification.id}
                className="flex flex-col gap-2 rounded-lg border border-line p-3 sm:flex-row sm:items-start sm:justify-between"
              >
                <div>
                  <div className="flex flex-wrap items-center gap-2">
                    <Badge
                      tone={
                        notification.severity === 'danger'
                          ? 'danger'
                          : notification.severity === 'warning'
                            ? 'accent'
                            : 'neutral'
                      }
                    >
                      {notification.type ?? 'Aviso'}
                    </Badge>
                    <p className="text-sm font-semibold text-ink">{notification.title}</p>
                  </div>
                  <p className="mt-1 text-sm text-ink-soft">{notification.message}</p>
                  {notification.created_at ? (
                    <p className="mt-1 text-xs text-muted">
                      {formatDateTime(notification.created_at)}
                    </p>
                  ) : null}
                </div>
                {notification.read_at === null ? (
                  <button
                    type="button"
                    className="shrink-0 text-xs font-medium text-brand hover:underline"
                    onClick={() => markNotificationRead.mutate(notification.id)}
                  >
                    Marcar leído
                  </button>
                ) : (
                  <Badge>Leído</Badge>
                )}
              </li>
            ))}
          </ul>
        )}
      </Section>

      <Section
        title="Semáforo de mantenimiento"
        description="Lo que ocurra primero: kilómetros o meses. Verde al día, amarillo próximo (menos del 10% de km o 30 días) y rojo vencido."
        action={
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className={secondaryButtonClass}
              onClick={() => setShowCorrection(!showCorrection)}
            >
              Corregir odómetro
            </button>
            <button
              type="button"
              disabled={deleteVehicle.isPending}
              className={secondaryButtonClass}
              onClick={() => {
                if (window.confirm('¿Eliminar este vehículo y todos sus registros?')) {
                  deleteVehicle.mutate()
                }
              }}
            >
              Eliminar vehículo
            </button>
          </div>
        }
      >
        {showCorrection ? (
          <form
            className="mb-5 grid gap-3 rounded-lg border border-line bg-paper p-4 sm:grid-cols-[1fr_2fr_auto]"
            onSubmit={(event) => {
              event.preventDefault()
              const form = new FormData(event.currentTarget)
              correctOdometer.mutate({
                odometer: String(form.get('odometer') ?? ''),
                reason: String(form.get('reason') ?? '').trim() || null,
              })
            }}
          >
            <div>
              <label className={labelClass} htmlFor="correction-odometer">
                Odómetro real (km)
              </label>
              <input
                id="correction-odometer"
                name="odometer"
                type="number"
                min={0}
                step="0.01"
                required
                defaultValue={vehicle.current_odometer}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="correction-reason">
                Motivo
              </label>
              <input
                id="correction-reason"
                name="reason"
                className={inputClass}
                placeholder="Error de digitación"
              />
            </div>
            <div className="flex items-end">
              <button
                type="submit"
                disabled={correctOdometer.isPending}
                className={primaryButtonClass}
              >
                Aplicar corrección
              </button>
            </div>
          </form>
        ) : null}

        {rules.length === 0 ? (
          <EmptyState
            title="Sin reglas de mantenimiento"
            description="Crea una regla en la pestaña Plan y semáforo (ej. aceite cada 5.000 km o 6 meses) para ver alertas aquí."
          />
        ) : (
          <ul className="grid gap-3 md:grid-cols-2">
            {rules.map((rule) => (
              <li key={rule.id} className="rounded-lg border border-line p-4">
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <p className="font-semibold text-ink">{rule.title}</p>
                    <p className="mt-0.5 text-xs text-muted">
                      {rule.category ? labelFor(categoryLabels, rule.category) : 'General'}
                    </p>
                  </div>
                  <Badge tone={statusTones[rule.status]}>{statusLabels[rule.status]}</Badge>
                </div>
                <dl className="mt-3 grid grid-cols-2 gap-2 text-xs text-muted">
                  <div>
                    <dt>Kilometraje</dt>
                    <dd className="font-medium text-ink">
                      {rule.interval_km ? `Cada ${numberLabel(rule.interval_km)} km` : '—'}
                      {rule.km_remaining !== null ? ` · faltan ${numberLabel(rule.km_remaining)} km` : ''}
                    </dd>
                  </div>
                  <div>
                    <dt>Tiempo</dt>
                    <dd className="font-medium text-ink">
                      {rule.interval_months ? `Cada ${rule.interval_months} mes(es)` : '—'}
                      {rule.days_remaining !== null ? ` · ${rule.days_remaining} día(s)` : ''}
                    </dd>
                  </div>
                </dl>
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}

function FuelTab({
  vehicleId,
  volumeUnit,
  settings,
  currency,
  notify,
  onChanged,
}: {
  vehicleId: number
  volumeUnit: VolumeUnit
  settings: VehicleSettings
  currency: string
  notify: Notify
  onChanged: () => void
}) {
  const queryClient = useQueryClient()
  const fuelQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'fuel-logs'],
    queryFn: () => fetchFuelLogs(vehicleId),
  })

  const createLog = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      await api.post(`/vehicles/${vehicleId}/fuel-logs`, payload)
    },
    onSuccess: () => {
      notify('success', 'Tanqueada registrada y odómetro actualizado.')
      onChanged()
      queryClient.invalidateQueries({ queryKey: ['vehicles', vehicleId] })
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteLog = useMutation({
    mutationFn: async (logId: number) => {
      await api.delete(`/vehicles/${vehicleId}/fuel-logs/${logId}`)
    },
    onSuccess: () => {
      notify('success', 'Tanqueada eliminada.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const formElement = event.currentTarget
    const form = new FormData(formElement)
    const nullable = (key: string): string | null => {
      const value = String(form.get(key) ?? '').trim()
      return value === '' ? null : value
    }

    createLog.mutate(
      {
        date: String(form.get('date') ?? ''),
        odometer: String(form.get('odometer') ?? ''),
        volume: String(form.get('volume') ?? ''),
        unit_price: nullable('unit_price'),
        total_cost: nullable('total_cost'),
        station: nullable('station'),
        fuel_grade: nullable('fuel_grade'),
        is_full_tank: form.get('is_full_tank') === 'on',
        manual_odometer_correction: form.get('manual_odometer_correction') === 'on',
      },
      { onSuccess: () => formElement.reset() },
    )
  }

  if (fuelQuery.isLoading) return <p className="text-sm text-muted">Cargando tanqueadas…</p>
  if (fuelQuery.isError || !fuelQuery.data) {
    return <ErrorNote message={getErrorMessage(fuelQuery.error)} />
  }

  const { logs, metrics } = fuelQuery.data

  return (
    <div className="space-y-6">
      <div className="grid gap-4 sm:grid-cols-3">
        <Stat
          label="Rendimiento"
          value={metrics.efficiency ? `${numberLabel(metrics.efficiency, 2)} ${metrics.efficiency_unit}` : 'Sin datos'}
          hint="Solo entre tanqueadas marcadas como llenas"
          tone="brand"
        />
        <Stat
          label="Costo por kilómetro"
          value={metrics.cost_per_km ? formatMoney(metrics.cost_per_km, currency) : 'Sin datos'}
        />
        <Stat
          label="Promedio mensual"
          value={metrics.monthly_km ? `${numberLabel(metrics.monthly_km, 1)} km/mes` : 'Sin datos'}
          hint={`${numberLabel(metrics.total_distance, 0)} km medidos`}
        />
      </div>

      <Section
        title="Registrar tanqueada"
        description={`Marca “Tanque lleno” para cerrar un tramo exacto. Las tanqueadas parciales acumulan su volumen hasta la próxima llena. Unidad del vehículo: ${volumeUnit === 'l' ? 'litros' : 'galones'}.`}
      >
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className={labelClass} htmlFor="fuel-date">
              Fecha
            </label>
            <input
              id="fuel-date"
              name="date"
              type="date"
              required
              defaultValue={isoDate(new Date())}
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="fuel-odometer">
              Odómetro actual (km)
            </label>
            <input
              id="fuel-odometer"
              name="odometer"
              type="number"
              min={0}
              step="0.01"
              required
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="fuel-volume">
              Volumen cargado ({volumeUnit === 'l' ? 'L' : 'gal'})
            </label>
            <input
              id="fuel-volume"
              name="volume"
              type="number"
              min={0}
              step="0.001"
              required
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="fuel-unit-price">
              Precio por {volumeUnit === 'l' ? 'litro' : 'galón'}
            </label>
            <input
              id="fuel-unit-price"
              name="unit_price"
              type="number"
              min={0}
              step="0.01"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="fuel-total-cost">
              Costo total
            </label>
            <input
              id="fuel-total-cost"
              name="total_cost"
              type="number"
              min={0}
              step="0.01"
              className={inputClass}
            />
            <p className={helperClass}>Si lo dejas vacío se calcula con el precio unitario.</p>
          </div>
          <div>
            <label className={labelClass} htmlFor="fuel-station">
              Estación de servicio
            </label>
            <input id="fuel-station" name="station" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="fuel-grade">
              Tipo de combustible
            </label>
            <select id="fuel-grade" name="fuel_grade" className={inputClass} defaultValue="">
              <option value="">Sin especificar</option>
              {settings.fuel_grades.map((grade) => (
                <option key={grade} value={grade}>
                  {labelFor(fuelGradeLabels, grade)}
                </option>
              ))}
            </select>
          </div>
          <div className="flex flex-col justify-end gap-2 text-sm text-ink-soft">
            <label className="flex items-center gap-2">
              <input type="checkbox" name="is_full_tank" defaultChecked />
              ¿Tanque lleno?
            </label>
            <label className="flex items-center gap-2 text-xs text-muted">
              <input type="checkbox" name="manual_odometer_correction" />
              Corrección manual de odómetro
            </label>
          </div>
          <div className="sm:col-span-2 lg:col-span-4">
            <button type="submit" disabled={createLog.isPending} className={primaryButtonClass}>
              {createLog.isPending ? 'Guardando…' : 'Guardar tanqueada'}
            </button>
          </div>
        </form>
      </Section>

      <Section title="Historial de tanqueadas" description={`${logs.length} registro(s)`}>
        {logs.length === 0 ? (
          <EmptyState
            title="Sin tanqueadas"
            description="Registra tu primera tanqueada llena para empezar a medir tu rendimiento real."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="border-b border-line text-xs uppercase tracking-wide text-muted">
                <tr>
                  <th className="py-2 pr-3">Fecha</th>
                  <th className="py-2 pr-3">Odómetro</th>
                  <th className="py-2 pr-3">Volumen</th>
                  <th className="py-2 pr-3">Total</th>
                  <th className="py-2 pr-3">Llena</th>
                  <th className="py-2 pr-3">Estación</th>
                  <th className="py-2" />
                </tr>
              </thead>
              <tbody>
                {logs.map((log) => (
                  <tr key={log.id} className="border-b border-line/60 last:border-0">
                    <td className="py-2.5 pr-3">{formatDate(log.date)}</td>
                    <td className="py-2.5 pr-3 tabular-nums">{numberLabel(log.odometer)} km</td>
                    <td className="py-2.5 pr-3 tabular-nums">
                      {numberLabel(log.volume, 3)} {metrics.volume_unit}
                    </td>
                    <td className="py-2.5 pr-3 tabular-nums">
                      {formatMoney(log.total_cost, currency)}
                    </td>
                    <td className="py-2.5 pr-3">
                      {log.is_full_tank ? (
                        <Badge tone="success">Llena</Badge>
                      ) : (
                        <Badge>Parcial</Badge>
                      )}
                    </td>
                    <td className="py-2.5 pr-3 text-muted">
                      {log.station ?? '—'}
                      {log.fuel_grade ? ` · ${labelFor(fuelGradeLabels, log.fuel_grade)}` : ''}
                    </td>
                    <td className="py-2.5 text-right">
                      <button
                        type="button"
                        className="text-xs font-medium text-danger hover:underline"
                        onClick={() => deleteLog.mutate(log.id)}
                      >
                        Eliminar
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Section>
    </div>
  )
}

const emptyItem = (): MaintenanceItem => ({
  part_name: '',
  brand: '',
  part_number: '',
  quantity: '1',
  unit_cost: '',
  warranty_months: null,
  warranty_km: null,
})

function MaintenanceTab({
  vehicleId,
  settings,
  currency,
  notify,
  onChanged,
}: {
  vehicleId: number
  settings: VehicleSettings
  currency: string
  notify: Notify
  onChanged: () => void
}) {
  const [items, setItems] = useState<MaintenanceItem[]>([emptyItem()])
  const logsQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'maintenance-logs'],
    queryFn: () => fetchMaintenanceLogs(vehicleId),
  })

  const createLog = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      await api.post(`/vehicles/${vehicleId}/maintenance-logs`, payload)
    },
    onSuccess: () => {
      notify('success', 'Mantenimiento registrado y semáforo actualizado.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteLog = useMutation({
    mutationFn: async (logId: number) => {
      await api.delete(`/vehicles/${vehicleId}/maintenance-logs/${logId}`)
    },
    onSuccess: () => {
      notify('success', 'Mantenimiento eliminado.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  function updateItem(index: number, patch: Partial<MaintenanceItem>) {
    setItems((current) => current.map((item, i) => (i === index ? { ...item, ...patch } : item)))
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const formElement = event.currentTarget
    const form = new FormData(formElement)
    const nullable = (key: string): string | null => {
      const value = String(form.get(key) ?? '').trim()
      return value === '' ? null : value
    }
    const cleanItems = items
      .filter((item) => item.part_name.trim() !== '')
      .map((item) => ({
        part_name: item.part_name.trim(),
        brand: item.brand?.trim() || null,
        part_number: item.part_number?.trim() || null,
        quantity: item.quantity || '1',
        unit_cost: item.unit_cost || '0',
        warranty_months: item.warranty_months === null || Number.isNaN(item.warranty_months)
          ? null
          : item.warranty_months,
        warranty_km: item.warranty_km === null || Number.isNaN(item.warranty_km) ? null : item.warranty_km,
      }))

    createLog.mutate(
      {
        date: String(form.get('date') ?? ''),
        odometer: String(form.get('odometer') ?? ''),
        type: String(form.get('type') ?? 'preventive'),
        category: String(form.get('category') ?? 'other'),
        shop_name: nullable('shop_name'),
        labor_cost: String(form.get('labor_cost') ?? '0'),
        notes: nullable('notes'),
        manual_odometer_correction: form.get('manual_odometer_correction') === 'on',
        items: cleanItems,
      },
      {
        onSuccess: () => {
          formElement.reset()
          setItems([emptyItem()])
        },
      },
    )
  }

  const estimatedPartsTotal = items.reduce((total, item) => {
    const quantity = Number(item.quantity)
    const unitCost = Number(item.unit_cost)
    if (!Number.isFinite(quantity) || !Number.isFinite(unitCost)) return total
    return total + quantity * unitCost
  }, 0)

  if (logsQuery.isLoading) return <p className="text-sm text-muted">Cargando mantenimientos…</p>
  if (logsQuery.isError || !logsQuery.data) {
    return <ErrorNote message={getErrorMessage(logsQuery.error)} />
  }

  const logs = logsQuery.data

  return (
    <div className="space-y-6">
      <Section
        title="Registrar mantenimiento"
        description="Preventivo o correctivo, con mano de obra y desglose de repuestos. Al guardar se actualiza la regla de su categoría si existe."
      >
        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div>
              <label className={labelClass} htmlFor="maintenance-date">
                Fecha
              </label>
              <input
                id="maintenance-date"
                name="date"
                type="date"
                required
                defaultValue={isoDate(new Date())}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="maintenance-odometer">
                Odómetro (km)
              </label>
              <input
                id="maintenance-odometer"
                name="odometer"
                type="number"
                min={0}
                step="0.01"
                required
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="maintenance-type">
                Tipo
              </label>
              <select id="maintenance-type" name="type" className={inputClass}>
                {settings.maintenance_types.map((type) => (
                  <option key={type} value={type}>
                    {labelFor(maintenanceTypeLabels, type)}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className={labelClass} htmlFor="maintenance-category">
                Categoría
              </label>
              <select id="maintenance-category" name="category" className={inputClass}>
                {settings.maintenance_categories.map((category) => (
                  <option key={category} value={category}>
                    {labelFor(categoryLabels, category)}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className={labelClass} htmlFor="maintenance-shop">
                Taller o “hecho en casa”
              </label>
              <input
                id="maintenance-shop"
                name="shop_name"
                className={inputClass}
                placeholder="Taller / hecho en casa"
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="maintenance-labor">
                Mano de obra
              </label>
              <input
                id="maintenance-labor"
                name="labor_cost"
                type="number"
                min={0}
                step="0.01"
                defaultValue={0}
                className={inputClass}
              />
            </div>
            <div className="sm:col-span-2">
              <label className={labelClass} htmlFor="maintenance-notes">
                Observaciones
              </label>
              <input id="maintenance-notes" name="notes" className={inputClass} />
            </div>
          </div>

          <div className="rounded-lg border border-line bg-paper p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <p className="text-sm font-semibold text-ink">Repuestos e ítems</p>
                <p className={helperClass}>
                  El costo de repuestos se calcula con cantidad × valor unitario. Total estimado:{' '}
                  <span className="font-medium text-ink">
                    {formatMoney(estimatedPartsTotal, currency)}
                  </span>
                </p>
              </div>
              <button
                type="button"
                className={secondaryButtonClass}
                onClick={() => setItems((current) => [...current, emptyItem()])}
              >
                Agregar ítem
              </button>
            </div>

            <div className="mt-4 space-y-3">
              {items.map((item, index) => (
                <div key={index} className="grid gap-3 rounded-lg border border-line bg-surface p-3 sm:grid-cols-2 lg:grid-cols-7">
                  <input
                    aria-label="Nombre del repuesto"
                    placeholder="Repuesto *"
                    value={item.part_name}
                    onChange={(event) => updateItem(index, { part_name: event.target.value })}
                    className={inputClass}
                  />
                  <input
                    aria-label="Marca"
                    placeholder="Marca"
                    value={item.brand ?? ''}
                    onChange={(event) => updateItem(index, { brand: event.target.value })}
                    className={inputClass}
                  />
                  <input
                    aria-label="Referencia"
                    placeholder="Referencia"
                    value={item.part_number ?? ''}
                    onChange={(event) => updateItem(index, { part_number: event.target.value })}
                    className={inputClass}
                  />
                  <input
                    aria-label="Cantidad"
                    type="number"
                    min={0.01}
                    step="0.01"
                    placeholder="Cant."
                    value={item.quantity}
                    onChange={(event) => updateItem(index, { quantity: event.target.value })}
                    className={inputClass}
                  />
                  <input
                    aria-label="Valor unitario"
                    type="number"
                    min={0}
                    step="0.01"
                    placeholder="Valor unitario"
                    value={item.unit_cost}
                    onChange={(event) => updateItem(index, { unit_cost: event.target.value })}
                    className={inputClass}
                  />
                  <input
                    aria-label="Garantía en meses"
                    type="number"
                    min={0}
                    placeholder="Garantía meses"
                    value={item.warranty_months ?? ''}
                    onChange={(event) =>
                      updateItem(index, {
                        warranty_months: event.target.value === '' ? null : Number(event.target.value),
                      })
                    }
                    className={inputClass}
                  />
                  <div className="flex gap-2">
                    <input
                      aria-label="Garantía en km"
                      type="number"
                      min={0}
                      placeholder="Garantía km"
                      value={item.warranty_km ?? ''}
                      onChange={(event) =>
                        updateItem(index, {
                          warranty_km: event.target.value === '' ? null : Number(event.target.value),
                        })
                      }
                      className={inputClass}
                    />
                    <button
                      type="button"
                      aria-label="Quitar ítem"
                      className="rounded-lg border border-line px-2 text-sm font-semibold text-danger hover:bg-danger-soft"
                      onClick={() =>
                        setItems((current) =>
                          current.length === 1 ? [emptyItem()] : current.filter((_, i) => i !== index),
                        )
                      }
                    >
                      ×
                    </button>
                  </div>
                </div>
              ))}
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-4">
            <button type="submit" disabled={createLog.isPending} className={primaryButtonClass}>
              {createLog.isPending ? 'Guardando…' : 'Guardar mantenimiento'}
            </button>
            <label className="flex items-center gap-2 text-xs text-muted">
              <input type="checkbox" name="manual_odometer_correction" />
              Corrección manual de odómetro
            </label>
          </div>
        </form>
      </Section>

      <Section title="Historial de mantenimiento" description={`${logs.length} registro(s)`}>
        {logs.length === 0 ? (
          <EmptyState
            title="Sin mantenimientos"
            description="Registra cambios de aceite, frenos, llantas y más para construir la hoja de vida del vehículo."
          />
        ) : (
          <ul className="space-y-3">
            {logs.map((log) => (
              <li key={log.id} className="rounded-lg border border-line p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="font-semibold text-ink">
                      {labelFor(categoryLabels, log.category)}
                      <span className="ml-2 text-xs font-normal text-muted">
                        {labelFor(maintenanceTypeLabels, log.type)}
                      </span>
                    </p>
                    <p className="mt-0.5 text-xs text-muted">
                      {formatDate(log.date)} · {numberLabel(log.odometer)} km
                      {log.shop_name ? ` · ${log.shop_name}` : ''}
                    </p>
                  </div>
                  <div className="flex items-center gap-3">
                    <span className="font-semibold tabular-nums text-ink">
                      {formatMoney(log.total_cost, currency)}
                    </span>
                    <button
                      type="button"
                      className="text-xs font-medium text-danger hover:underline"
                      onClick={() => deleteLog.mutate(log.id)}
                    >
                      Eliminar
                    </button>
                  </div>
                </div>
                <div className="mt-2 flex flex-wrap gap-2 text-xs text-muted">
                  <span>Mano de obra: {formatMoney(log.labor_cost, currency)}</span>
                  <span>Repuestos: {formatMoney(log.parts_cost, currency)}</span>
                </div>
                {log.notes ? <p className="mt-2 text-sm text-ink-soft">{log.notes}</p> : null}
                {log.items.length > 0 ? (
                  <ul className="mt-3 space-y-1 border-t border-line pt-3 text-xs text-muted">
                    {log.items.map((item, index) => (
                      <li key={item.id ?? index}>
                        <span className="font-medium text-ink">{item.part_name}</span>
                        {item.brand ? ` · ${item.brand}` : ''}
                        {item.part_number ? ` · ${item.part_number}` : ''} · {numberLabel(item.quantity, 2)} ×{' '}
                        {formatMoney(item.unit_cost, currency)}
                        {item.warranty_months ? ` · garantía ${item.warranty_months} mes(es)` : ''}
                        {item.warranty_km ? ` · ${numberLabel(item.warranty_km)} km` : ''}
                      </li>
                    ))}
                  </ul>
                ) : null}
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}

function RulesTab({
  vehicleId,
  settings,
  notify,
  onChanged,
}: {
  vehicleId: number
  settings: VehicleSettings
  notify: Notify
  onChanged: () => void
}) {
  const rulesQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'maintenance-rules'],
    queryFn: () => fetchRules(vehicleId),
  })

  const createRule = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      await api.post(`/vehicles/${vehicleId}/maintenance-rules`, payload)
    },
    onSuccess: () => {
      notify('success', 'Regla creada.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteRule = useMutation({
    mutationFn: async (ruleId: number) => {
      await api.delete(`/vehicles/${vehicleId}/maintenance-rules/${ruleId}`)
    },
    onSuccess: () => {
      notify('success', 'Regla eliminada.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const formElement = event.currentTarget
    const form = new FormData(formElement)
    const intervalKm = String(form.get('interval_km') ?? '').trim()
    const intervalMonths = String(form.get('interval_months') ?? '').trim()
    const lastOdometer = String(form.get('last_done_odometer') ?? '').trim()
    const lastDate = String(form.get('last_done_date') ?? '').trim()
    const category = String(form.get('category') ?? '').trim()

    createRule.mutate(
      {
        title: String(form.get('title') ?? '').trim(),
        category: category === '' ? null : category,
        interval_km: intervalKm === '' ? null : Number(intervalKm),
        interval_months: intervalMonths === '' ? null : Number(intervalMonths),
        last_done_odometer: lastOdometer === '' ? null : lastOdometer,
        last_done_date: lastDate === '' ? null : lastDate,
      },
      { onSuccess: () => formElement.reset() },
    )
  }

  if (rulesQuery.isLoading) return <p className="text-sm text-muted">Cargando plan…</p>
  if (rulesQuery.isError || !rulesQuery.data) {
    return <ErrorNote message={getErrorMessage(rulesQuery.error)} />
  }

  const rules = rulesQuery.data

  return (
    <div className="space-y-6">
      <Section
        title="Nueva regla de mantenimiento"
        description={`Doble disparador “lo que ocurra primero”. Umbral de aviso: ${settings.near_km_pct}% de km o ${settings.near_days} días (configurable en Ajustes).`}
      >
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div>
            <label className={labelClass} htmlFor="rule-title">
              Título
            </label>
            <input
              id="rule-title"
              name="title"
              required
              placeholder="Cambio de aceite"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="rule-category">
              Categoría
            </label>
            <select id="rule-category" name="category" className={inputClass} defaultValue="">
              <option value="">General</option>
              {settings.maintenance_categories.map((category) => (
                <option key={category} value={category}>
                  {labelFor(categoryLabels, category)}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="rule-interval-km">
              Cada cuántos km
            </label>
            <input
              id="rule-interval-km"
              name="interval_km"
              type="number"
              min={1}
              step={1}
              placeholder="5000"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="rule-interval-months">
              Cada cuántos meses
            </label>
            <input
              id="rule-interval-months"
              name="interval_months"
              type="number"
              min={1}
              step={1}
              placeholder="6"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="rule-last-odometer">
              Último cambio (km)
            </label>
            <input
              id="rule-last-odometer"
              name="last_done_odometer"
              type="number"
              min={0}
              step="0.01"
              className={inputClass}
            />
            <p className={helperClass}>Si lo dejas vacío usamos el odómetro actual.</p>
          </div>
          <div>
            <label className={labelClass} htmlFor="rule-last-date">
              Fecha del último cambio
            </label>
            <input
              id="rule-last-date"
              name="last_done_date"
              type="date"
              className={inputClass}
            />
          </div>
          <div className="sm:col-span-2 lg:col-span-3">
            <button type="submit" disabled={createRule.isPending} className={primaryButtonClass}>
              {createRule.isPending ? 'Guardando…' : 'Crear regla'}
            </button>
          </div>
        </form>
      </Section>

      <Section title="Semáforo" description={`${rules.length} regla(s)`}>
        {rules.length === 0 ? (
          <EmptyState
            title="Sin reglas"
            description="Crea tu primera regla para que el semáforo te avise antes de que se venza un servicio."
          />
        ) : (
          <ul className="grid gap-3 md:grid-cols-2">
            {rules.map((rule) => (
              <li key={rule.id} className="rounded-lg border border-line p-4">
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <p className="font-semibold text-ink">{rule.title}</p>
                    <p className="mt-0.5 text-xs text-muted">
                      {rule.category ? labelFor(categoryLabels, rule.category) : 'General'}
                    </p>
                  </div>
                  <div className="flex items-center gap-2">
                    <Badge tone={statusTones[rule.status]}>{statusLabels[rule.status]}</Badge>
                    <button
                      type="button"
                      className="text-xs font-medium text-danger hover:underline"
                      onClick={() => deleteRule.mutate(rule.id)}
                    >
                      Eliminar
                    </button>
                  </div>
                </div>
                <dl className="mt-3 grid grid-cols-2 gap-2 text-xs text-muted">
                  <div>
                    <dt>Kilometraje</dt>
                    <dd className="font-medium text-ink">
                      {rule.interval_km ? `Cada ${numberLabel(rule.interval_km)} km` : '—'}
                      {rule.km_remaining !== null ? ` · faltan ${numberLabel(rule.km_remaining)} km` : ''}
                    </dd>
                  </div>
                  <div>
                    <dt>Tiempo</dt>
                    <dd className="font-medium text-ink">
                      {rule.interval_months ? `Cada ${rule.interval_months} mes(es)` : '—'}
                      {rule.days_remaining !== null ? ` · ${rule.days_remaining} día(s)` : ''}
                    </dd>
                  </div>
                  <div>
                    <dt>Último servicio</dt>
                    <dd className="font-medium text-ink">
                      {rule.last_done_date ? formatDate(rule.last_done_date) : '—'}
                      {rule.last_done_odometer ? ` · ${numberLabel(rule.last_done_odometer)} km` : ''}
                    </dd>
                  </div>
                  <div>
                    <dt>Próximo vencimiento</dt>
                    <dd className="font-medium text-ink">
                      {rule.next_due_date ? formatDate(rule.next_due_date) : '—'}
                      {rule.next_due_odometer ? ` · ${numberLabel(rule.next_due_odometer)} km` : ''}
                    </dd>
                  </div>
                </dl>
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}

function DocumentsTab({
  vehicleId,
  settings,
  currency,
  notify,
  onChanged,
}: {
  vehicleId: number
  settings: VehicleSettings
  currency: string
  notify: Notify
  onChanged: () => void
}) {
  const documentsQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'documents'],
    queryFn: () => fetchDocuments(vehicleId),
  })

  const createDocument = useMutation({
    mutationFn: async (payload: FormData) => {
      await api.post(`/vehicles/${vehicleId}/documents`, payload, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
    },
    onSuccess: () => {
      notify('success', 'Documento guardado en la bóveda legal.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteDocument = useMutation({
    mutationFn: async (documentId: number) => {
      await api.delete(`/vehicles/${vehicleId}/documents/${documentId}`)
    },
    onSuccess: () => {
      notify('success', 'Documento eliminado.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const formElement = event.currentTarget
    const form = new FormData(formElement)
    const payload = new FormData()
    payload.append('type', String(form.get('type') ?? 'soat'))
    payload.append('expiry_date', String(form.get('expiry_date') ?? ''))
    const issueDate = String(form.get('issue_date') ?? '').trim()
    if (issueDate !== '') payload.append('issue_date', issueDate)
    payload.append('cost', String(form.get('cost') ?? '0'))
    const notes = String(form.get('notes') ?? '').trim()
    if (notes !== '') payload.append('notes', notes)
    const file = form.get('file')
    if (file instanceof File && file.size > 0) {
      payload.append('file', file)
    }

    createDocument.mutate(payload, { onSuccess: () => formElement.reset() })
  }

  if (documentsQuery.isLoading) return <p className="text-sm text-muted">Cargando documentos…</p>
  if (documentsQuery.isError || !documentsQuery.data) {
    return <ErrorNote message={getErrorMessage(documentsQuery.error)} />
  }

  const documents = documentsQuery.data

  return (
    <div className="space-y-6">
      <Section
        title="Bóveda legal y kit de carretera"
        description={`SOAT, RTM, impuesto, póliza y extintor con alertas a ${settings.document_warning_days.join(', ')} días y el día del vencimiento. Guarda PDF o imagen (máx. 10 MB).`}
      >
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className={labelClass} htmlFor="doc-type">
              Tipo de documento
            </label>
            <select id="doc-type" name="type" className={inputClass}>
              {settings.document_types.map((type) => (
                <option key={type} value={type}>
                  {labelFor(documentTypeLabels, type)}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="doc-issue-date">
              Fecha de expedición
            </label>
            <input id="doc-issue-date" name="issue_date" type="date" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="doc-expiry-date">
              Fecha de vencimiento
            </label>
            <input id="doc-expiry-date" name="expiry_date" type="date" required className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="doc-cost">
              Costo
            </label>
            <input
              id="doc-cost"
              name="cost"
              type="number"
              min={0}
              step="0.01"
              defaultValue={0}
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="doc-file">
              Archivo (PDF o imagen)
            </label>
            <input
              id="doc-file"
              name="file"
              type="file"
              accept="application/pdf,image/jpeg,image/png"
              className={inputClass}
            />
          </div>
          <div className="sm:col-span-2">
            <label className={labelClass} htmlFor="doc-notes">
              Observaciones
            </label>
            <input id="doc-notes" name="notes" className={inputClass} />
          </div>
          <div className="flex items-end">
            <button type="submit" disabled={createDocument.isPending} className={primaryButtonClass}>
              {createDocument.isPending ? 'Guardando…' : 'Guardar documento'}
            </button>
          </div>
        </form>
      </Section>

      <Section title="Documentos registrados" description={`${documents.length} documento(s)`}>
        {documents.length === 0 ? (
          <EmptyState
            title="Sin documentos"
            description="Carga tu SOAT, RTM, impuesto vehicular, póliza y extintor para recibir avisos antes de que venzan."
          />
        ) : (
          <ul className="grid gap-3 md:grid-cols-2">
            {documents.map((document) => (
              <li key={document.id} className="rounded-lg border border-line p-4">
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <p className="font-semibold text-ink">
                      {labelFor(documentTypeLabels, document.type)}
                    </p>
                    <p className="mt-0.5 text-xs text-muted">
                      Vence {formatDate(document.expiry_date)} ·{' '}
                      {document.days_remaining < 0
                        ? `vencido hace ${Math.abs(document.days_remaining)} día(s)`
                        : `faltan ${document.days_remaining} día(s)`}
                    </p>
                  </div>
                  <Badge
                    tone={
                      document.status === 'expired'
                        ? 'danger'
                        : document.status === 'due'
                          ? 'accent'
                          : 'success'
                    }
                  >
                    {document.status === 'expired'
                      ? 'Vencido'
                      : document.status === 'due'
                        ? 'Próximo'
                        : 'Al día'}
                  </Badge>
                </div>
                <dl className="mt-3 grid grid-cols-2 gap-2 text-xs text-muted">
                  <div>
                    <dt>Costo</dt>
                    <dd className="font-medium text-ink">{formatMoney(document.cost, currency)}</dd>
                  </div>
                  <div>
                    <dt>Expedido</dt>
                    <dd className="font-medium text-ink">
                      {document.issue_date ? formatDate(document.issue_date) : '—'}
                    </dd>
                  </div>
                </dl>
                {document.notes ? <p className="mt-2 text-sm text-ink-soft">{document.notes}</p> : null}
                <div className="mt-3 flex items-center justify-between gap-2">
                  {document.has_file ? (
                    <a
                      href={`/api/v1/vehicles/${vehicleId}/documents/${document.id}/file`}
                      className="text-xs font-medium text-brand hover:underline"
                      target="_blank"
                      rel="noreferrer"
                    >
                      Ver {document.file_name ?? 'archivo'}
                    </a>
                  ) : (
                    <span className="text-xs text-muted">Sin archivo adjunto</span>
                  )}
                  <button
                    type="button"
                    className="text-xs font-medium text-danger hover:underline"
                    onClick={() => deleteDocument.mutate(document.id)}
                  >
                    Eliminar
                  </button>
                </div>
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}

function TiresTab({
  vehicleId,
  settings,
  currency,
  notify,
  onChanged,
}: {
  vehicleId: number
  settings: VehicleSettings
  currency: string
  notify: Notify
  onChanged: () => void
}) {
  const tiresQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'tire-logs'],
    queryFn: () => fetchTireLogs(vehicleId),
  })

  const createTireLog = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      await api.post(`/vehicles/${vehicleId}/tire-logs`, payload)
    },
    onSuccess: () => {
      notify('success', 'Registro de llantas guardado.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteTireLog = useMutation({
    mutationFn: async (tireLogId: number) => {
      await api.delete(`/vehicles/${vehicleId}/tire-logs/${tireLogId}`)
    },
    onSuccess: () => {
      notify('success', 'Registro eliminado.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const formElement = event.currentTarget
    const form = new FormData(formElement)
    const nullable = (key: string): string | null => {
      const value = String(form.get(key) ?? '').trim()
      return value === '' ? null : value
    }

    createTireLog.mutate(
      {
        action: String(form.get('action') ?? 'purchase'),
        date: String(form.get('date') ?? ''),
        odometer: String(form.get('odometer') ?? ''),
        brand: nullable('brand'),
        reference: nullable('reference'),
        size: nullable('size'),
        cost: String(form.get('cost') ?? '0'),
        notes: nullable('notes'),
      },
      { onSuccess: () => formElement.reset() },
    )
  }

  if (tiresQuery.isLoading) return <p className="text-sm text-muted">Cargando llantas…</p>
  if (tiresQuery.isError || !tiresQuery.data) {
    return <ErrorNote message={getErrorMessage(tiresQuery.error)} />
  }

  const { logs, status } = tiresQuery.data
  const rotationInterval = status.rotation_interval_km ?? settings.tire_rotation_km

  return (
    <div className="space-y-6">
      <div className="grid gap-4 sm:grid-cols-3">
        <Stat
          label="Juego actual"
          value={
            status.current_tires
              ? `${status.current_tires.brand ?? 'Llanta'} ${status.current_tires.size ?? ''}`.trim()
              : 'Sin compra registrada'
          }
          hint={
            status.current_tires
              ? `${status.current_tires.reference ?? ''} · compra ${formatDate(status.current_tires.purchase_date)} a ${numberLabel(status.current_tires.purchase_odometer)} km`.trim()
              : 'Registra la compra del juego actual'
          }
        />
        <Stat
          label="Rotación"
          value={
            status.rotation.km_since
              ? `${numberLabel(status.rotation.km_since)} km desde el último servicio`
              : 'Sin línea base'
          }
          hint={`Cada ${numberLabel(rotationInterval)} km${
            status.rotation.km_remaining ? ` · faltan ${numberLabel(status.rotation.km_remaining)} km` : ''
          }`}
          tone={status.rotation.needs_rotation ? 'danger' : 'neutral'}
        />
        <Stat
          label="Alineación y balanceo"
          value={
            status.last_alignment
              ? `Alineado ${formatDate(status.last_alignment.date)}`
              : 'Sin alineación registrada'
          }
          hint={
            status.last_balancing
              ? `Balanceo ${formatDate(status.last_balancing.date)}`
              : 'Sin balanceo registrado'
          }
        />
      </div>

      <Section
        title="Registrar evento de llantas"
        description="Compra, rotación, alineación y balanceo con kilometraje. El recordatorio de rotación usa el intervalo configurable en Ajustes."
      >
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className={labelClass} htmlFor="tire-action">
              Acción
            </label>
            <select id="tire-action" name="action" className={inputClass}>
              {settings.tire_actions.map((action) => (
                <option key={action} value={action}>
                  {labelFor(tireActionLabels, action)}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-date">
              Fecha
            </label>
            <input
              id="tire-date"
              name="date"
              type="date"
              required
              defaultValue={isoDate(new Date())}
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-odometer">
              Odómetro (km)
            </label>
            <input
              id="tire-odometer"
              name="odometer"
              type="number"
              min={0}
              step="0.01"
              required
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-cost">
              Costo
            </label>
            <input
              id="tire-cost"
              name="cost"
              type="number"
              min={0}
              step="0.01"
              defaultValue={0}
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-brand">
              Marca
            </label>
            <input id="tire-brand" name="brand" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-reference">
              Referencia
            </label>
            <input id="tire-reference" name="reference" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-size">
              Medida
            </label>
            <input id="tire-size" name="size" placeholder="185/60R15" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="tire-notes">
              Notas
            </label>
            <input id="tire-notes" name="notes" className={inputClass} />
          </div>
          <div className="sm:col-span-2 lg:col-span-4">
            <button type="submit" disabled={createTireLog.isPending} className={primaryButtonClass}>
              {createTireLog.isPending ? 'Guardando…' : 'Guardar registro'}
            </button>
          </div>
        </form>
      </Section>

      <Section title="Historial de llantas" description={`${logs.length} registro(s)`}>
        {logs.length === 0 ? (
          <EmptyState
            title="Sin registros de llantas"
            description="Registra la compra del juego actual y cada rotación, alineación o balanceo para recibir recordatorios por kilometraje."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="border-b border-line text-xs uppercase tracking-wide text-muted">
                <tr>
                  <th className="py-2 pr-3">Fecha</th>
                  <th className="py-2 pr-3">Acción</th>
                  <th className="py-2 pr-3">Odómetro</th>
                  <th className="py-2 pr-3">Llanta</th>
                  <th className="py-2 pr-3">Costo</th>
                  <th className="py-2" />
                </tr>
              </thead>
              <tbody>
                {logs.map((log) => (
                  <tr key={log.id} className="border-b border-line/60 last:border-0">
                    <td className="py-2.5 pr-3">{formatDate(log.date)}</td>
                    <td className="py-2.5 pr-3">
                      <Badge tone={log.action === 'purchase' ? 'brand' : 'neutral'}>
                        {labelFor(tireActionLabels, log.action)}
                      </Badge>
                    </td>
                    <td className="py-2.5 pr-3 tabular-nums">{numberLabel(log.odometer)} km</td>
                    <td className="py-2.5 pr-3 text-muted">
                      {[log.brand, log.reference, log.size].filter(Boolean).join(' · ') || '—'}
                    </td>
                    <td className="py-2.5 pr-3 tabular-nums">{formatMoney(log.cost, currency)}</td>
                    <td className="py-2.5 text-right">
                      <button
                        type="button"
                        className="text-xs font-medium text-danger hover:underline"
                        onClick={() => deleteTireLog.mutate(log.id)}
                      >
                        Eliminar
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Section>
    </div>
  )
}
