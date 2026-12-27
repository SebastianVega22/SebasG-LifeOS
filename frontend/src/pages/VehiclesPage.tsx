import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'
import type { FormEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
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
  PicoPlacaCity,
  ReceiptScanItem,
  ReceiptScanResult,
  TelegramIntegrationStatus,
  TelegramLinkToken,
  TireLog,
  TireStatus,
  UserSettings,
  Vehicle,
  VehicleCatalogDetail,
  VehicleCatalogModel,
  VehicleChecklist,
  VehicleDocument,
  VehicleExpense,
  VehicleNotification,
  VehicleOverview,
  VehiclePrediction,
  VehicleSettings,
  VehicleSpec,
  VolumeUnit,
} from '../lib/types'
import { Badge, EmptyState, ErrorNote, PageHeader, Section, Stat } from '../components/ui'

type Tab = 'overview' | 'fuel' | 'maintenance' | 'rules' | 'documents' | 'tires' | 'expenses' | 'specs' | 'checklist'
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
  expense_categories: ['tolls', 'parking', 'car_wash', 'accessories', 'fines', 'insurance', 'tax', 'other'],
  checklist_oil_km: 5000,
  checklist_items: [
    'Refrigerante',
    'Luces',
    'Limpiaparabrisas',
    'Presión de llantas (incluido repuesto)',
    'Estado físico del kit de carretera',
  ],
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

const expenseCategoryLabels: Record<string, string> = {
  tolls: 'Peajes',
  parking: 'Parqueadero',
  car_wash: 'Lavado',
  accessories: 'Accesorios',
  fines: 'Multas',
  insurance: 'Seguro',
  tax: 'Impuestos',
  other: 'Otros',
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
  { id: 'expenses', label: 'Gastos' },
  { id: 'specs', label: 'Ficha y referencias' },
  { id: 'checklist', label: 'Antes de viajar' },
]

const STANDARD_BRANDS = [
  'Renault',
  'Chevrolet',
  'Mazda',
  'Kia',
  'Hyundai',
  'Suzuki',
  'Nissan',
  'Toyota',
  'Volkswagen',
  'Ford',
  'Honda',
  'Mitsubishi',
]
const OTHER_OPTION = '__other__'
const VEHICLE_YEARS = Array.from({ length: 2027 - 1995 + 1 }, (_, index) => 2027 - index)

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

async function fetchExpenses(vehicleId: number): Promise<{ expenses: VehicleExpense[]; total: string }> {
  const response = await api.get<{ data: { expenses: VehicleExpense[]; total: string } }>(
    `/vehicles/${vehicleId}/expenses`,
  )
  return response.data.data
}

async function fetchNotifications(vehicleId: number): Promise<VehicleNotification[]> {
  const response = await api.get<{ data: VehicleNotification[] }>('/notifications', {
    params: { vehicle_id: vehicleId },
  })
  return response.data.data
}

async function fetchPrediction(vehicleId: number): Promise<VehiclePrediction> {
  const response = await api.get<{ data: VehiclePrediction }>(`/vehicles/${vehicleId}/prediction`)
  return response.data.data
}

async function fetchPicoPlacaCities(): Promise<PicoPlacaCity[]> {
  const response = await api.get<{ data: PicoPlacaCity[] }>('/vehicles/pico-placa-cities')
  return response.data.data
}

async function fetchTelegramStatus(): Promise<TelegramIntegrationStatus> {
  const response = await api.get<{ data: TelegramIntegrationStatus }>('/integrations/telegram')
  return response.data.data
}

async function fetchChecklist(vehicleId: number): Promise<VehicleChecklist> {
  const response = await api.get<{ data: VehicleChecklist }>(`/vehicles/${vehicleId}/checklist`)
  return response.data.data
}

async function fetchSpecs(vehicleId: number): Promise<VehicleSpec[]> {
  const response = await api.get<{ data: VehicleSpec[] }>(`/vehicles/${vehicleId}/specs`)
  return response.data.data
}

async function searchCatalog(params: {
  q?: string
  brand?: string
  year?: number
}): Promise<VehicleCatalogModel[]> {
  const response = await api.get<{ data: VehicleCatalogModel[] }>('/vehicle-catalog', { params })
  return response.data.data
}

async function fetchCatalogDetail(catalogModelId: number): Promise<VehicleCatalogDetail> {
  const response = await api.get<{ data: VehicleCatalogDetail }>(
    `/vehicle-catalog/${catalogModelId}`,
  )
  return response.data.data
}

async function downloadVehicleFile(url: string, filename: string): Promise<void> {
  const response = await api.get<Blob>(url, { responseType: 'blob' })
  const href = URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = href
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(href)
}

export function VehiclesPage() {
  const queryClient = useQueryClient()
  const [searchParams, setSearchParams] = useSearchParams()
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [tab, setTab] = useState<Tab>(() => {
    const section = searchParams.get('section')
    return tabs.some((item) => item.id === section) ? (section as Tab) : 'overview'
  })
  const [message, setMessage] = useState<{ tone: 'error' | 'success'; text: string } | null>(null)

  useEffect(() => {
    const section = searchParams.get('section')
    if (section && tabs.some((item) => item.id === section)) {
      setTab(section as Tab)
    }
  }, [searchParams])

  function selectTab(next: Tab) {
    setTab(next)
    const params = new URLSearchParams(searchParams)
    params.set('section', next)
    setSearchParams(params, { replace: true })
  }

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
        eyebrow="VeyraLife Auto"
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
                onClick={() => selectTab(item.id)}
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
              currentOdometer={selected.current_odometer}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'maintenance' && (
            <MaintenanceTab
              vehicleId={selected.id}
              settings={vehicleSettings}
              currency={currency}
              currentOdometer={selected.current_odometer}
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

          {tab === 'expenses' && (
            <ExpensesTab
              vehicleId={selected.id}
              settings={vehicleSettings}
              currency={currency}
              currentOdometer={selected.current_odometer}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'specs' && (
            <SpecsTab
              vehicleId={selected.id}
              vehicleYear={selected.year}
              catalogModelId={selected.catalog_model_id}
              notify={notify}
              onChanged={invalidateVehicles}
            />
          )}

          {tab === 'checklist' && (
            <ChecklistTab vehicleId={selected.id} notify={notify} />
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
  const [catalogModelId, setCatalogModelId] = useState('')
  const [brandChoice, setBrandChoice] = useState('')
  const [customBrand, setCustomBrand] = useState('')
  const [modelChoice, setModelChoice] = useState('')
  const [customModel, setCustomModel] = useState('')
  const [year, setYear] = useState(String(new Date().getFullYear()))
  const [plate, setPlate] = useState('')
  const [vin, setVin] = useState('')
  const [engineNumber, setEngineNumber] = useState('')
  const [engineDisplacement, setEngineDisplacement] = useState('')
  const [fuelType, setFuelType] = useState(
    settings.fuel_types.includes('gasoline') ? 'gasoline' : (settings.fuel_types[0] ?? 'gasoline'),
  )
  const [tankCapacity, setTankCapacity] = useState('')
  const [volumeUnit, setVolumeUnit] = useState<VolumeUnit>(settings.default_volume_unit)
  const [currentOdometer, setCurrentOdometer] = useState('0')
  const [picoPlacaCityId, setPicoPlacaCityId] = useState('')

  const catalogQuery = useQuery({
    queryKey: ['vehicle-catalog', 'all'],
    queryFn: () => searchCatalog({}),
  })
  const picoCitiesQuery = useQuery({
    queryKey: ['pico-placa-cities'],
    queryFn: fetchPicoPlacaCities,
  })
  const catalogModels = catalogQuery.data ?? []
  const picoCities = picoCitiesQuery.data ?? []
  const selectedCatalog = catalogModels.find((item) => String(item.id) === catalogModelId) ?? null
  const effectiveBrand = brandChoice === OTHER_OPTION ? customBrand.trim() : brandChoice
  const brandModels = Array.from(
    new Set(
      catalogModels
        .filter((item) => item.brand.toLowerCase() === effectiveBrand.toLowerCase())
        .map((item) => item.model),
    ),
  ).sort((a, b) => a.localeCompare(b))
  const modelOptions =
    selectedCatalog && !brandModels.includes(selectedCatalog.model)
      ? [...brandModels, selectedCatalog.model]
      : brandModels
  const effectiveModel = modelChoice === OTHER_OPTION ? customModel.trim() : modelChoice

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

  function resetForm() {
    setCatalogModelId('')
    setBrandChoice('')
    setCustomBrand('')
    setModelChoice('')
    setCustomModel('')
    setYear(String(new Date().getFullYear()))
    setPlate('')
    setVin('')
    setEngineNumber('')
    setEngineDisplacement('')
    setFuelType(
      settings.fuel_types.includes('gasoline') ? 'gasoline' : (settings.fuel_types[0] ?? 'gasoline'),
    )
    setTankCapacity('')
    setVolumeUnit(settings.default_volume_unit)
    setCurrentOdometer('0')
    setPicoPlacaCityId('')
  }

  function handleCatalogChange(value: string) {
    setCatalogModelId(value)
    const selected = catalogModels.find((item) => String(item.id) === value)
    if (!selected) return

    const brand = STANDARD_BRANDS.includes(selected.brand) ? selected.brand : OTHER_OPTION
    setBrandChoice(brand)
    setCustomBrand(brand === OTHER_OPTION ? selected.brand : '')
    setModelChoice(selected.model)
    setCustomModel('')

    const currentYear = new Date().getFullYear()
    const suggestedYear = Math.min(Math.max(currentYear, selected.year_from), selected.year_to)
    setYear(String(suggestedYear))
    setEngineDisplacement(
      selected.engine_displacement !== null ? String(selected.engine_displacement) : '',
    )
    setFuelType(
      settings.fuel_types.includes(selected.fuel_type)
        ? selected.fuel_type
        : (settings.fuel_types[0] ?? selected.fuel_type),
    )
    const liters = selected.tank_capacity_liters ?? selected.tank_capacity
    const gallons = selected.tank_capacity_gallons
    if (volumeUnit === 'l') {
      setTankCapacity(liters ?? '')
    } else {
      setTankCapacity(
        gallons ?? (liters ? String(Number((Number(liters) / 3.785411784).toFixed(1))) : ''),
      )
    }
  }

  function handleBrandChange(value: string) {
    setBrandChoice(value)
    setModelChoice('')
    setCustomModel('')
    setCatalogModelId('')
    if (value !== OTHER_OPTION) {
      setCustomBrand('')
    }
  }

  function handleModelChange(value: string) {
    setModelChoice(value)
    setCatalogModelId('')
    if (value !== OTHER_OPTION) {
      setCustomModel('')
    }
  }

  function handleVolumeUnitChange(next: VolumeUnit) {
    if (next !== volumeUnit && tankCapacity !== '' && Number.isFinite(Number(tankCapacity))) {
      const numeric = Number(tankCapacity)
      const converted = next === 'l' ? numeric * 3.785411784 : numeric / 3.785411784
      setTankCapacity(String(Number(converted.toFixed(2))))
    }
    setVolumeUnit(next)
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!effectiveBrand || !effectiveModel) {
      onError('Selecciona o especifica la marca y el modelo del vehículo.')
      return
    }

    createVehicle.mutate(
      {
        catalog_model_id: catalogModelId === '' ? null : Number(catalogModelId),
        brand: effectiveBrand,
        model: effectiveModel,
        year: Number(year),
        plate,
        vin: vin.trim() === '' ? null : vin.trim().toUpperCase(),
        engine_number: engineNumber.trim() === '' ? null : engineNumber.trim().toUpperCase(),
        engine_displacement: engineDisplacement.trim() === '' ? null : engineDisplacement,
        fuel_type: fuelType,
        tank_capacity: tankCapacity.trim() === '' ? null : tankCapacity,
        volume_unit: volumeUnit,
        current_odometer: currentOdometer.trim() === '' ? '0' : currentOdometer,
        pico_placa_city_id: picoPlacaCityId === '' ? null : Number(picoPlacaCityId),
      },
      {
        onSuccess: () => resetForm(),
      },
    )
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
          <div className="sm:col-span-2 lg:col-span-3">
            <label className={labelClass} htmlFor="vehicle-catalog">
              Catálogo maestro (opcional): clona referencias compatibles y plan de mantenimiento
            </label>
            <select
              id="vehicle-catalog"
              name="catalog_model_id"
              value={catalogModelId}
              onChange={(event) => handleCatalogChange(event.target.value)}
              className={inputClass}
            >
              <option value="">Sin catálogo: registro manual</option>
              {catalogModels.map((item) => (
                <option key={item.id} value={item.id}>
                  {item.brand} {item.model} {item.year_from}-{item.year_to} · {item.engine ?? ''}
                  {item.engine_displacement ? ` · ${item.engine_displacement} cc` : ''} ·{' '}
                  {item.specs_count} referencia(s), {item.rules_count} regla(s)
                </option>
              ))}
            </select>
            <p className={helperClass}>
              {selectedCatalog
                ? `Años compatibles: ${selectedCatalog.year_from}–${selectedCatalog.year_to}. Tanque: ${selectedCatalog.tank_capacity_liters ?? selectedCatalog.tank_capacity ?? '—'} L / ${selectedCatalog.tank_capacity_gallons ?? '—'} gal. Las referencias se pueden ajustar luego en "Ficha y referencias".`
                : 'Si eliges un modelo del catálogo, se completan marca, modelo, cilindraje, combustible y capacidad del tanque. Las referencias se pueden ajustar luego en "Ficha y referencias".'}
            </p>
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-brand">
              Marca
            </label>
            <select
              id="vehicle-brand"
              name="brand"
              required
              value={brandChoice}
              onChange={(event) => handleBrandChange(event.target.value)}
              className={inputClass}
            >
              <option value="">Selecciona marca</option>
              {STANDARD_BRANDS.map((brand) => (
                <option key={brand} value={brand}>
                  {brand}
                </option>
              ))}
              <option value={OTHER_OPTION}>Otra (especificar)</option>
            </select>
            {brandChoice === OTHER_OPTION ? (
              <input
                id="vehicle-brand-custom"
                aria-label="Otra marca"
                required
                value={customBrand}
                onChange={(event) => setCustomBrand(event.target.value)}
                placeholder="Escribe la marca"
                className={`${inputClass} mt-2`}
              />
            ) : null}
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-model">
              Modelo
            </label>
            <select
              id="vehicle-model"
              name="model"
              required
              value={modelChoice}
              onChange={(event) => handleModelChange(event.target.value)}
              disabled={brandChoice === ''}
              className={inputClass}
            >
              <option value="">
                {brandChoice === ''
                  ? 'Selecciona marca primero'
                  : modelOptions.length === 0
                    ? 'Sin modelos en catálogo'
                    : 'Selecciona modelo'}
              </option>
              {modelOptions.map((model) => (
                <option key={model} value={model}>
                  {model}
                </option>
              ))}
              <option value={OTHER_OPTION}>Otro (especificar)</option>
            </select>
            {modelChoice === OTHER_OPTION ? (
              <input
                id="vehicle-model-custom"
                aria-label="Otro modelo"
                required
                value={customModel}
                onChange={(event) => setCustomModel(event.target.value)}
                placeholder="Escribe el modelo"
                className={`${inputClass} mt-2`}
              />
            ) : null}
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-year">
              Año
            </label>
            <select
              id="vehicle-year"
              name="year"
              required
              value={year}
              onChange={(event) => setYear(event.target.value)}
              className={inputClass}
            >
              {VEHICLE_YEARS.map((item) => (
                <option key={item} value={item}>
                  {item}
                </option>
              ))}
            </select>
            {selectedCatalog ? (
              <p className={helperClass}>
                Rango sugerido del catálogo: {selectedCatalog.year_from}–{selectedCatalog.year_to}.
              </p>
            ) : null}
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
              value={plate}
              onChange={(event) =>
                setPlate(event.target.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase())
              }
              className={inputClass}
            />
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-vin">
              VIN / Chasis
            </label>
            <input
              id="vehicle-vin"
              name="vin"
              value={vin}
              onChange={(event) => setVin(event.target.value.toUpperCase())}
              className={inputClass}
            />
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-engine-number">
              Número de motor
            </label>
            <input
              id="vehicle-engine-number"
              name="engine_number"
              value={engineNumber}
              onChange={(event) => setEngineNumber(event.target.value.toUpperCase())}
              className={inputClass}
            />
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
              value={engineDisplacement}
              onChange={(event) => setEngineDisplacement(event.target.value)}
              className={inputClass}
            />
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-fuel-type">
              Tipo de combustible
            </label>
            <select
              id="vehicle-fuel-type"
              name="fuel_type"
              value={fuelType}
              onChange={(event) => setFuelType(event.target.value)}
              className={inputClass}
            >
              {settings.fuel_types.map((item) => (
                <option key={item} value={item}>
                  {labelFor(fuelTypeLabels, item)}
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
              value={tankCapacity}
              onChange={(event) => setTankCapacity(event.target.value)}
              className={inputClass}
            />
            {selectedCatalog ? (
              <p className={helperClass}>
                Catálogo: {selectedCatalog.tank_capacity_liters ?? selectedCatalog.tank_capacity ?? '—'} L /{' '}
                {selectedCatalog.tank_capacity_gallons ?? '—'} gal.
              </p>
            ) : null}
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-volume-unit">
              Unidad de volumen
            </label>
            <select
              id="vehicle-volume-unit"
              name="volume_unit"
              value={volumeUnit}
              onChange={(event) => handleVolumeUnitChange(event.target.value as VolumeUnit)}
              className={inputClass}
            >
              <option value="gal">Galones (gal)</option>
              <option value="l">Litros (L)</option>
            </select>
          </div>

          <div>
            <label className={labelClass} htmlFor="vehicle-pico-city">
              Ciudad pico y placa
            </label>
            <select
              id="vehicle-pico-city"
              name="pico_placa_city_id"
              value={picoPlacaCityId}
              onChange={(event) => setPicoPlacaCityId(event.target.value)}
              className={inputClass}
            >
              <option value="">Sin configurar</option>
              {picoCities.map((city) => (
                <option key={city.id} value={city.id}>
                  {city.name}
                </option>
              ))}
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
              required
              value={currentOdometer}
              onChange={(event) => setCurrentOdometer(event.target.value)}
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
  const [picoCityId, setPicoCityId] = useState('')
  const overviewQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'overview'],
    queryFn: () => fetchOverview(vehicleId),
  })
  const picoCitiesQuery = useQuery({
    queryKey: ['pico-placa-cities'],
    queryFn: fetchPicoPlacaCities,
  })

  useEffect(() => {
    const current = overviewQuery.data?.vehicle.pico_placa_city_id
    setPicoCityId(current !== null && current !== undefined ? String(current) : '')
  }, [overviewQuery.data?.vehicle.pico_placa_city_id])

  const updatePicoCity = useMutation({
    mutationFn: async () => {
      await api.patch(`/vehicles/${vehicleId}`, {
        pico_placa_city_id: picoCityId === '' ? null : Number(picoCityId),
      })
    },
    onSuccess: async () => {
      notify('success', 'Ciudad de pico y placa actualizada.')
      await overviewQuery.refetch()
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })
  const notificationsQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'notifications'],
    queryFn: () => fetchNotifications(vehicleId),
  })
  const predictionQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'prediction'],
    queryFn: () => fetchPrediction(vehicleId),
  })
  const [telegramLink, setTelegramLink] = useState<TelegramLinkToken | null>(null)
  const telegramQuery = useQuery({
    queryKey: ['integrations', 'telegram'],
    queryFn: fetchTelegramStatus,
  })
  const historyPdf = useMutation({
    mutationFn: async (plate: string) => {
      await downloadVehicleFile(
        `/vehicles/${vehicleId}/history-pdf`,
        `hoja-de-vida-${plate}.pdf`,
      )
    },
    onSuccess: () => notify('success', 'Hoja de vida descargada en PDF.'),
    onError: (error) => notify('error', getErrorMessage(error)),
  })
  const emailHistoryPdf = useMutation({
    mutationFn: async () => {
      const response = await api.post<{ data: { sent_to: string } }>(
        `/vehicles/${vehicleId}/history-pdf/email`,
      )
      return response.data.data
    },
    onSuccess: (data) => notify('success', `Hoja de vida enviada a ${data.sent_to}.`),
    onError: (error) => notify('error', getErrorMessage(error)),
  })
  const linkTelegram = useMutation({
    mutationFn: async () => {
      const response = await api.post<{ data: TelegramLinkToken }>('/integrations/telegram/link')
      return response.data.data
    },
    onSuccess: (data) => {
      setTelegramLink(data)
      if (data.url) {
        window.open(data.url, '_blank', 'noopener,noreferrer')
      }
      notify(
        'success',
        data.url
          ? 'Abre el enlace de Telegram para vincular tu chat. El código vence en 15 minutos.'
          : 'Código generado. Envía /start y el código al bot de Telegram.',
      )
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })
  const unlinkTelegram = useMutation({
    mutationFn: async () => {
      await api.delete('/integrations/telegram/link')
    },
    onSuccess: () => {
      setTelegramLink(null)
      telegramQuery.refetch()
      notify('success', 'Telegram desconectado de tu cuenta.')
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })
  const telegram = telegramQuery.data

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

  const { vehicle, fuel_metrics: metrics, pico_placa: picoPlaca, maintenance_rules: rules, summary } = overviewQuery.data
  const picoCities = picoCitiesQuery.data ?? []
  const unit = metrics.efficiency_unit
  const notifications = notificationsQuery.data ?? []
  const prediction = predictionQuery.data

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

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Stat
          label="Gasto total del vehículo"
          value={formatMoney(summary.total_vehicle_cost ?? '0.00', currency)}
          hint={`Combustible + mantenimiento + documentos (${formatMoney(summary.documents_cost ?? '0.00', currency)}) + llantas (${formatMoney(summary.tires_cost ?? '0.00', currency)}) + otros gastos (${formatMoney(summary.other_expenses_cost ?? '0.00', currency)})`}
          tone="brand"
        />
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
        title="Pico y placa"
        description="Consulta la restricción vigente para la ciudad configurada. La información es orientativa y puede cambiar por decisión de la autoridad de movilidad."
      >
        <div className="grid gap-4 lg:grid-cols-[1fr_auto] lg:items-end">
          <div>
            <p className="text-sm font-medium text-ink">
              {picoPlaca.configured ? `${picoPlaca.city?.name} · Placa ${vehicle.plate}` : 'Sin ciudad configurada'}
            </p>
            <p className="mt-1 text-sm leading-6 text-ink-soft">{picoPlaca.message}</p>
            {picoPlaca.configured ? (
              <div className="mt-3 flex flex-wrap items-center gap-2">
                <Badge tone={picoPlaca.currently_restricted ? 'danger' : picoPlaca.restricted ? 'accent' : 'success'}>
                  {picoPlaca.currently_restricted
                    ? 'Restringido ahora'
                    : picoPlaca.restricted
                      ? 'Aplica hoy'
                      : 'Sin restricción hoy'}
                </Badge>
                {picoPlaca.hours ? (
                  <span className="text-xs text-muted">
                    Horario: {picoPlaca.hours.start}–{picoPlaca.hours.end}
                  </span>
                ) : null}
                {picoPlaca.last_digit !== undefined ? (
                  <span className="text-xs text-muted">Último dígito: {picoPlaca.last_digit}</span>
                ) : null}
                {picoPlaca.next_restriction ? (
                  <span className="text-xs text-muted">
                    Próxima: {formatDate(picoPlaca.next_restriction.date)}
                  </span>
                ) : null}
              </div>
            ) : null}
            {picoPlaca.disclaimer ? (
              <p className="mt-2 text-xs text-muted">{picoPlaca.disclaimer}</p>
            ) : null}
          </div>

          <div className="flex flex-wrap items-end gap-2">
            <div>
              <label className={labelClass} htmlFor="vehicle-pico-city-edit">
                Ciudad
              </label>
              <select
                id="vehicle-pico-city-edit"
                value={picoCityId}
                onChange={(event) => setPicoCityId(event.target.value)}
                className={inputClass}
              >
                <option value="">Sin configurar</option>
                {picoCities.map((city) => (
                  <option key={city.id} value={city.id}>
                    {city.name}
                  </option>
                ))}
              </select>
            </div>
            <button
              type="button"
              className={primaryButtonClass}
              disabled={updatePicoCity.isPending}
              onClick={() => updatePicoCity.mutate()}
            >
              {updatePicoCity.isPending ? 'Guardando…' : 'Guardar ciudad'}
            </button>
          </div>
        </div>
      </Section>

      <Section
        title="Predicción del próximo servicio"
        description="Estimación con tu promedio real de km/mes calculado desde las tanqueadas llenas. Lo que ocurra primero: kilometraje proyectado o fecha del plan."
      >
        {predictionQuery.isLoading ? (
          <p className="text-sm text-muted">Calculando predicción…</p>
        ) : predictionQuery.isError ? (
          <ErrorNote message={getErrorMessage(predictionQuery.error)} />
        ) : !prediction || prediction.predictions.length === 0 ? (
          <p className={helperClass}>
            Crea reglas de mantenimiento para ver cuándo te toca el próximo servicio.
          </p>
        ) : (
          <>
            <p className="mb-3 text-xs text-muted">
              {prediction.monthly_km
                ? `Ritmo actual: ${numberLabel(prediction.monthly_km, 1)} km/mes (aprox. ${numberLabel(
                    Number(prediction.monthly_km) / 30.4375,
                    1,
                  )} km/día).`
                : 'Aún no hay suficientes tanqueadas llenas para estimar por kilometraje; se muestra la fecha del plan.'}
            </p>
            <ul className="grid gap-3 md:grid-cols-2">
              {prediction.predictions.map((item) => (
                <li key={item.rule_id} className="rounded-lg border border-line p-4">
                  <div className="flex items-start justify-between gap-3">
                    <p className="font-semibold text-ink">{item.title}</p>
                    <Badge tone={statusTones[item.status]}>{statusLabels[item.status]}</Badge>
                  </div>
                  <p className="mt-2 text-sm text-ink-soft">{item.message}</p>
                  <p className="mt-2 text-xs text-muted">
                    {item.estimated_date
                      ? `Fecha estimada: ${formatDate(item.estimated_date)}${
                          item.estimated_months !== null
                            ? ` · ~${item.estimated_months.toFixed(1)} mes(es)`
                            : ''
                        }`
                      : 'Sin fecha estimada todavía'}
                  </p>
                </li>
              ))}
            </ul>
          </>
        )}
      </Section>

      <Section
        title="Avisos del vehículo"
        description="Alertas generadas por el escáner diario: vencimientos legales, mantenimiento, consumo, llantas y odómetro. Se entregan en la app, por correo (Resend) y por Telegram si vinculaste tu chat."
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
        title="Integraciones — VeyraLife Auto"
        description="Conecta Telegram para registrar tanqueadas por texto o foto con confirmación, y envía la hoja de vida o las alertas a tu correo con Resend."
      >
        <div className="grid gap-4 lg:grid-cols-2">
          <div className="rounded-lg border border-line p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <p className="font-semibold text-ink">Bot de Telegram</p>
                <p className={helperClass}>
                  Escribe una tanqueada o envía la foto de la factura. La IA extrae los datos y tú
                  confirmas con Guardar / Corregir / Cancelar.
                </p>
              </div>
              {telegram?.linked ? (
                <Badge tone="success">Conectado</Badge>
              ) : (
                <Badge>Sin conectar</Badge>
              )}
            </div>
            <div className="mt-3 flex flex-wrap items-center gap-2">
              {telegram?.linked ? (
                <>
                  {telegram.linked_at ? (
                    <span className="text-xs text-muted">
                      Vinculado el {formatDateTime(telegram.linked_at)}
                    </span>
                  ) : null}
                  <button
                    type="button"
                    disabled={unlinkTelegram.isPending}
                    className={secondaryButtonClass}
                    onClick={() => unlinkTelegram.mutate()}
                  >
                    {unlinkTelegram.isPending ? 'Desconectando…' : 'Desconectar Telegram'}
                  </button>
                </>
              ) : (
                <button
                  type="button"
                  disabled={linkTelegram.isPending || telegram?.configured === false}
                  className={primaryButtonClass}
                  onClick={() => linkTelegram.mutate()}
                >
                  {linkTelegram.isPending ? 'Generando enlace…' : 'Conectar Telegram'}
                </button>
              )}
              {telegram?.configured === false ? (
                <span className="text-xs text-danger">
                  Telegram no está configurado en el servidor.
                </span>
              ) : null}
            </div>
            {telegramLink?.url ? (
              <p className="mt-3 text-sm">
                <a
                  href={telegramLink.url}
                  target="_blank"
                  rel="noreferrer"
                  className="font-medium text-brand hover:underline"
                >
                  Abrir chat con {telegramLink.bot_username ?? 'el bot'} y vincular
                </a>
              </p>
            ) : null}
          </div>

          <div className="rounded-lg border border-line p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <p className="font-semibold text-ink">Correo con Resend</p>
                <p className={helperClass}>
                  Las alertas del vehículo y la hoja de vida en PDF se envían al correo de tu cuenta.
                </p>
              </div>
              <Badge tone="brand">Email</Badge>
            </div>
            <div className="mt-3">
              <button
                type="button"
                disabled={emailHistoryPdf.isPending}
                className={secondaryButtonClass}
                onClick={() => emailHistoryPdf.mutate()}
              >
                {emailHistoryPdf.isPending ? 'Enviando correo…' : 'Enviar hoja de vida por correo'}
              </button>
            </div>
          </div>
        </div>
      </Section>

      <Section
        title="Semáforo de mantenimiento"
        description="Lo que ocurra primero: kilómetros o meses. Verde al día, amarillo próximo (menos del 10% de km o 30 días) y rojo vencido."
        action={
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              disabled={historyPdf.isPending}
              className={primaryButtonClass}
              onClick={() => historyPdf.mutate(vehicle.plate)}
            >
              {historyPdf.isPending ? 'Generando PDF…' : 'Descargar hoja de vida (PDF)'}
            </button>
            <button
              type="button"
              disabled={emailHistoryPdf.isPending}
              className={secondaryButtonClass}
              onClick={() => emailHistoryPdf.mutate()}
            >
              {emailHistoryPdf.isPending ? 'Enviando…' : 'Enviar PDF por correo'}
            </button>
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
  currentOdometer,
  notify,
  onChanged,
}: {
  vehicleId: number
  volumeUnit: VolumeUnit
  settings: VehicleSettings
  currency: string
  currentOdometer: string
  notify: Notify
  onChanged: () => void
}) {
  const queryClient = useQueryClient()
  const formRef = useRef<HTMLFormElement>(null)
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

  const scanReceipt = useMutation({
    mutationFn: async (file: File) => {
      const data = new FormData()
      data.append('image', file)
      data.append('vehicle_id', String(vehicleId))
      const response = await api.post<{ data: ReceiptScanResult }>('/vehicles/receipts/scan', data)
      return response.data.data
    },
    onSuccess: (data) => {
      if (data.document_type === 'maintenance') {
        notify('error', 'Esta factura parece de mantenimiento. Escanéala en la pestaña Mantenimiento.')
        return
      }

      const form = formRef.current
      if (form) {
        const setField = (name: string, value: string | null) => {
          const field = form.elements.namedItem(name)
          if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) {
            field.value = value ?? ''
          }
        }
        setField('date', data.date ?? isoDate(new Date()))
        const odometer = data.odometer && Number(data.odometer) > 0 ? data.odometer : currentOdometer
        setField('odometer', odometer)
        setField('volume', data.volume)
        setField('unit_price', data.unit_price)
        setField('total_cost', data.total_cost)
        setField('station', data.station)
        if (data.fuel_grade && settings.fuel_grades.includes(data.fuel_grade)) {
          setField('fuel_grade', data.fuel_grade)
        }
        const fullTank = form.elements.namedItem('is_full_tank')
        if (fullTank instanceof HTMLInputElement) {
          fullTank.checked = data.is_full_tank
        }
      }
      notify('success', 'Factura leída con IA. Revisa los datos y guarda la tanqueada.')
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
        <div className="mb-4 rounded-lg border border-dashed border-line bg-paper p-4">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <p className="text-sm font-semibold text-ink">Escanear factura con IA (NVIDIA NIM)</p>
              <p className={helperClass}>
                Sube una foto de la factura (JPG, PNG o WEBP). La IA extrae fecha, odómetro, volumen,
                precio y estación, y rellena el formulario para que lo revises antes de guardar.
              </p>
            </div>
            {scanReceipt.isPending ? <Badge tone="brand">Leyendo factura…</Badge> : null}
          </div>
          <div className="mt-3">
            <label className={labelClass} htmlFor="fuel-receipt-scan">
              Foto de la factura o recibo
            </label>
            <input
              id="fuel-receipt-scan"
              type="file"
              accept="image/jpeg,image/png,image/webp"
              disabled={scanReceipt.isPending}
              className={inputClass}
              onChange={(event) => {
                const file = event.target.files?.[0]
                if (file) {
                  scanReceipt.mutate(file)
                }
                event.target.value = ''
              }}
            />
          </div>
        </div>
        <form
          ref={formRef}
          onSubmit={handleSubmit}
          className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4"
        >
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
                      {log.source === 'telegram' ? ' · Telegram' : ''}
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
  kind: 'part',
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
  currentOdometer,
  notify,
  onChanged,
}: {
  vehicleId: number
  settings: VehicleSettings
  currency: string
  currentOdometer: string
  notify: Notify
  onChanged: () => void
}) {
  const [items, setItems] = useState<MaintenanceItem[]>([emptyItem()])
  const formRef = useRef<HTMLFormElement>(null)
  const logsQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'maintenance-logs'],
    queryFn: () => fetchMaintenanceLogs(vehicleId),
  })

  const createLog = useMutation({
    mutationFn: async (payload: Record<string, unknown> | FormData) => {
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

  const scanReceipt = useMutation({
    mutationFn: async (file: File) => {
      const data = new FormData()
      data.append('image', file)
      data.append('vehicle_id', String(vehicleId))
      data.append('kind', 'maintenance')
      const response = await api.post<{ data: ReceiptScanResult }>('/vehicles/receipts/scan', data)
      return response.data.data
    },
    onSuccess: (data) => {
      if (data.document_type === 'fuel') {
        notify('error', 'Esta factura parece de combustible. Escanéala en la pestaña Tanqueadas.')
        return
      }

      const form = formRef.current
      if (form) {
        const setField = (name: string, value: string | null | undefined) => {
          const field = form.elements.namedItem(name)
          if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) {
            field.value = value ?? ''
          }
        }
        setField('date', data.date ?? isoDate(new Date()))
        const odometer = data.odometer && Number(data.odometer) > 0 ? data.odometer : currentOdometer
        setField('odometer', odometer)
        setField('shop_name', data.shop_name)
        setField('labor_cost', data.labor_cost ?? '0')
        setField('notes', data.notes ?? '')
        if (data.category && settings.maintenance_categories.includes(data.category)) {
          setField('category', data.category)
        }
        const typeField = form.elements.namedItem('type')
        if (typeField instanceof HTMLSelectElement && settings.maintenance_types.includes('corrective')) {
          typeField.value = 'corrective'
        }
      }

      if (data.items.length > 0) {
        setItems(
          data.items.map((item: ReceiptScanItem) => ({
            part_name: item.part_name,
            kind: item.kind === 'service' ? 'service' : 'part',
            brand: item.brand ?? '',
            part_number: item.part_number ?? '',
            quantity: item.quantity || '1',
            unit_cost: item.unit_cost || '0',
            warranty_months: null,
            warranty_km: null,
          })),
        )
      }

      notify('success', 'Factura de mantenimiento leída con IA. Revisa los datos y guarda el registro.')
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
        kind: item.kind === 'service' ? 'service' : 'part',
        brand: item.brand?.trim() || null,
        part_number: item.part_number?.trim() || null,
        quantity: item.quantity || '1',
        unit_cost: item.unit_cost || '0',
        warranty_months: item.warranty_months === null || Number.isNaN(item.warranty_months)
          ? null
          : item.warranty_months,
        warranty_km: item.warranty_km === null || Number.isNaN(item.warranty_km) ? null : item.warranty_km,
      }))

    const payload: Record<string, unknown> = {
      date: String(form.get('date') ?? ''),
      odometer: String(form.get('odometer') ?? ''),
      type: String(form.get('type') ?? 'preventive'),
      category: String(form.get('category') ?? 'other'),
      shop_name: nullable('shop_name'),
      labor_cost: String(form.get('labor_cost') ?? '0'),
      notes: nullable('notes'),
      manual_odometer_correction: form.get('manual_odometer_correction') === 'on',
      items: cleanItems,
    }
    const onDone = {
      onSuccess: () => {
        formElement.reset()
        setItems([emptyItem()])
      },
    }
    const file = form.get('attachment')

    if (file instanceof File && file.size > 0) {
      const data = new FormData()
      Object.entries(payload).forEach(([key, value]) => {
        if (key === 'items') {
          ;(value as Array<Record<string, unknown>>).forEach((item, index) => {
            Object.entries(item).forEach(([field, fieldValue]) => {
              if (fieldValue !== null && fieldValue !== undefined) {
                data.append(`items[${index}][${field}]`, String(fieldValue))
              }
            })
          })
        } else if (typeof value === 'boolean') {
          data.append(key, value ? '1' : '0')
        } else if (value !== null && value !== undefined) {
          data.append(key, String(value))
        }
      })
      data.append('attachment', file)
      createLog.mutate(data, onDone)
      return
    }

    createLog.mutate(payload, onDone)
  }

  const estimatedPartsTotal = items
    .filter((item) => (item.kind ?? 'part') === 'part')
    .reduce((total, item) => {
      const quantity = Number(item.quantity)
      const unitCost = Number(item.unit_cost)
      if (!Number.isFinite(quantity) || !Number.isFinite(unitCost)) return total
      return total + quantity * unitCost
    }, 0)
  const estimatedServicesTotal = items
    .filter((item) => item.kind === 'service')
    .reduce((total, item) => {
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
        <div className="mb-4 rounded-lg border border-dashed border-line bg-paper p-4">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <p className="text-sm font-semibold text-ink">Escanear factura u orden de taller con IA</p>
              <p className={helperClass}>
                Sube una foto de la factura (JPG, PNG o WEBP). La IA extrae taller, fecha, ítems,
                mano de obra y costos, y rellena el formulario para que lo revises antes de guardar.
              </p>
            </div>
            {scanReceipt.isPending ? <Badge tone="brand">Leyendo factura…</Badge> : null}
          </div>
          <div className="mt-3">
            <label className={labelClass} htmlFor="maintenance-receipt-scan">
              Foto de la factura u orden de trabajo
            </label>
            <input
              id="maintenance-receipt-scan"
              type="file"
              accept="image/jpeg,image/png,image/webp"
              disabled={scanReceipt.isPending}
              className={inputClass}
              onChange={(event) => {
                const file = event.target.files?.[0]
                if (file) {
                  scanReceipt.mutate(file)
                }
                event.target.value = ''
              }}
            />
          </div>
        </div>
        <form ref={formRef} onSubmit={handleSubmit} className="space-y-4">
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
                <p className="text-sm font-semibold text-ink">Repuestos y servicios</p>
                <p className={helperClass}>
                  Repuestos: <span className="font-medium text-ink">{formatMoney(estimatedPartsTotal, currency)}</span>
                  {' · '}Servicios: <span className="font-medium text-ink">{formatMoney(estimatedServicesTotal, currency)}</span>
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
                <div key={index} className="grid gap-3 rounded-lg border border-line bg-surface p-3 sm:grid-cols-2 lg:grid-cols-8">
                  <select
                    aria-label="Tipo de ítem"
                    value={item.kind ?? 'part'}
                    onChange={(event) =>
                      updateItem(index, { kind: event.target.value === 'service' ? 'service' : 'part' })
                    }
                    className={inputClass}
                  >
                    <option value="part">Repuesto</option>
                    <option value="service">Servicio</option>
                  </select>
                  <input
                    aria-label="Nombre del repuesto o servicio"
                    placeholder="Repuesto o servicio *"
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

          <div className="grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
            <div>
              <label className={labelClass} htmlFor="maintenance-attachment">
                Factura o caja del repuesto (PDF o imagen, máx. 10 MB)
              </label>
              <input
                id="maintenance-attachment"
                name="attachment"
                type="file"
                accept="application/pdf,image/jpeg,image/png"
                className={inputClass}
              />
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
                  {Number(log.services_cost ?? 0) > 0 ? (
                    <span>Servicios: {formatMoney(log.services_cost, currency)}</span>
                  ) : null}
                  <span>Repuestos: {formatMoney(log.parts_cost, currency)}</span>
                </div>
                {log.notes ? <p className="mt-2 text-sm text-ink-soft">{log.notes}</p> : null}
                {log.attachment_path ? (
                  <button
                    type="button"
                    className="mt-2 text-xs font-medium text-brand hover:underline"
                    onClick={() =>
                      downloadVehicleFile(
                        `/vehicles/${vehicleId}/maintenance-logs/${log.id}/attachment`,
                        log.attachment_name ?? 'adjunto',
                      ).catch((error) => notify('error', getErrorMessage(error)))
                    }
                  >
                    Ver adjunto: {log.attachment_name ?? 'archivo'}
                  </button>
                ) : null}
                {log.items.length > 0 ? (
                  <ul className="mt-3 space-y-1 border-t border-line pt-3 text-xs text-muted">
                    {log.items.map((item, index) => (
                      <li key={item.id ?? index}>
                        <span className="mr-1 rounded bg-paper px-1.5 py-0.5 text-[10px] font-semibold uppercase text-muted">
                          {item.kind === 'service' ? 'Servicio' : 'Repuesto'}
                        </span>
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

function ExpensesTab({
  vehicleId,
  settings,
  currency,
  currentOdometer,
  notify,
  onChanged,
}: {
  vehicleId: number
  settings: VehicleSettings
  currency: string
  currentOdometer: string
  notify: Notify
  onChanged: () => void
}) {
  const expensesQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'expenses'],
    queryFn: () => fetchExpenses(vehicleId),
  })

  const createExpense = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      await api.post(`/vehicles/${vehicleId}/expenses`, payload)
    },
    onSuccess: () => {
      notify('success', 'Gasto del vehículo guardado.')
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteExpense = useMutation({
    mutationFn: async (expenseId: number) => {
      await api.delete(`/vehicles/${vehicleId}/expenses/${expenseId}`)
    },
    onSuccess: () => {
      notify('success', 'Gasto eliminado.')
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

    createExpense.mutate(
      {
        category: String(form.get('category') ?? 'other'),
        description: String(form.get('description') ?? '').trim(),
        date: String(form.get('date') ?? ''),
        amount: String(form.get('amount') ?? '0'),
        odometer: nullable('odometer'),
        notes: nullable('notes'),
      },
      { onSuccess: () => formElement.reset() },
    )
  }

  if (expensesQuery.isLoading) return <p className="text-sm text-muted">Cargando gastos…</p>
  if (expensesQuery.isError || !expensesQuery.data) {
    return <ErrorNote message={getErrorMessage(expensesQuery.error)} />
  }

  const { expenses, total } = expensesQuery.data
  const categories =
    settings.expense_categories.length > 0 ? settings.expense_categories : fallbackVehicleSettings.expense_categories

  return (
    <div className="space-y-6">
      <div className="grid gap-4 sm:grid-cols-3">
        <Stat label="Otros gastos del vehículo" value={formatMoney(total, currency)} hint="Peajes, parqueadero, lavado, accesorios, multas y más" tone="brand" />
        <Stat label="Registros" value={`${expenses.length}`} hint="Gastos adicionales aparte de combustible y mantenimiento" />
        <Stat label="Odómetro actual" value={`${numberLabel(currentOdometer, 0)} km`} hint="Se sugiere al registrar un gasto si aplica" />
      </div>

      <Section
        title="Registrar gasto del vehículo"
        description="Lleva el control de todos los gastos adicionales del carro. El total consolidado se suma al gasto total del vehículo en el resumen."
      >
        <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className={labelClass} htmlFor="expense-category">
              Categoría
            </label>
            <select id="expense-category" name="category" className={inputClass}>
              {categories.map((category) => (
                <option key={category} value={category}>
                  {labelFor(expenseCategoryLabels, category)}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="expense-description">
              Descripción
            </label>
            <input
              id="expense-description"
              name="description"
              required
              maxLength={150}
              placeholder="Ej. Peaje Bogotá - Tunja"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="expense-date">
              Fecha
            </label>
            <input
              id="expense-date"
              name="date"
              type="date"
              required
              defaultValue={isoDate(new Date())}
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="expense-amount">
              Monto
            </label>
            <input
              id="expense-amount"
              name="amount"
              type="number"
              min={0}
              step="0.01"
              required
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="expense-odometer">
              Odómetro (km)
            </label>
            <input
              id="expense-odometer"
              name="odometer"
              type="number"
              min={0}
              step="0.01"
              placeholder={numberLabel(currentOdometer, 0)}
              className={inputClass}
            />
          </div>
          <div className="sm:col-span-2 lg:col-span-3">
            <label className={labelClass} htmlFor="expense-notes">
              Notas
            </label>
            <input id="expense-notes" name="notes" className={inputClass} />
          </div>
          <div className="sm:col-span-2 lg:col-span-4">
            <button type="submit" disabled={createExpense.isPending} className={primaryButtonClass}>
              {createExpense.isPending ? 'Guardando…' : 'Guardar gasto'}
            </button>
          </div>
        </form>
      </Section>

      <Section title="Gastos registrados" description={`${expenses.length} gasto(s) · Total ${formatMoney(total, currency)}`}>
        {expenses.length === 0 ? (
          <EmptyState
            title="Sin otros gastos registrados"
            description="Registra peajes, parqueadero, lavado, accesorios, multas, seguro o impuestos para llevar el gasto total real del carro."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="border-b border-line text-xs uppercase tracking-wide text-muted">
                <tr>
                  <th className="py-2 pr-3">Fecha</th>
                  <th className="py-2 pr-3">Categoría</th>
                  <th className="py-2 pr-3">Descripción</th>
                  <th className="py-2 pr-3">Odómetro</th>
                  <th className="py-2 pr-3">Monto</th>
                  <th className="py-2 pr-3">Notas</th>
                  <th className="py-2" />
                </tr>
              </thead>
              <tbody>
                {expenses.map((expense) => (
                  <tr key={expense.id} className="border-b border-line/60 last:border-0">
                    <td className="py-2.5 pr-3">{formatDate(expense.date)}</td>
                    <td className="py-2.5 pr-3">
                      <Badge tone="neutral">{labelFor(expenseCategoryLabels, expense.category)}</Badge>
                    </td>
                    <td className="py-2.5 pr-3 font-medium text-ink">{expense.description}</td>
                    <td className="py-2.5 pr-3 tabular-nums">
                      {expense.odometer ? `${numberLabel(expense.odometer)} km` : '—'}
                    </td>
                    <td className="py-2.5 pr-3 tabular-nums">{formatMoney(expense.amount, currency)}</td>
                    <td className="py-2.5 pr-3 text-muted">{expense.notes ?? '—'}</td>
                    <td className="py-2.5 text-right">
                      <button
                        type="button"
                        className="text-xs font-medium text-danger hover:underline"
                        onClick={() => deleteExpense.mutate(expense.id)}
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

const specCategoryLabels: Record<string, string> = {
  oil: 'Aceite de motor',
  oil_filter: 'Filtro de aceite',
  air_filter: 'Filtro de aire',
  fuel_filter: 'Filtro de combustible',
  cabin_filter: 'Filtro de cabina (A/C)',
  spark_plugs: 'Bujías',
  timing_belt: 'Kit de distribución',
  coolant: 'Refrigerante',
  battery: 'Batería',
  tires: 'Llantas',
  tire_pressure: 'Presión de llantas',
  bulbs: 'Bombillos',
  custom: 'Personalizado',
}

function SpecsTab({
  vehicleId,
  vehicleYear,
  catalogModelId,
  notify,
  onChanged,
}: {
  vehicleId: number
  vehicleYear: number
  catalogModelId: number | null
  notify: Notify
  onChanged: () => void
}) {
  const queryClient = useQueryClient()
  const [query, setQuery] = useState('')
  const [brand, setBrand] = useState('')
  const [year, setYear] = useState(String(vehicleYear))
  const [selectedCatalogId, setSelectedCatalogId] = useState<string>(catalogModelId ? String(catalogModelId) : '')

  const specsQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'specs'],
    queryFn: () => fetchSpecs(vehicleId),
  })
  const catalogQuery = useQuery({
    queryKey: ['vehicle-catalog', 'search', query, brand, year],
    queryFn: () =>
      searchCatalog({
        q: query.trim() === '' ? undefined : query.trim(),
        brand: brand.trim() === '' ? undefined : brand.trim(),
        year: year.trim() === '' || !Number.isFinite(Number(year)) ? undefined : Number(year),
      }),
  })
  const catalogDetailQuery = useQuery({
    queryKey: ['vehicle-catalog', 'detail', selectedCatalogId],
    queryFn: () => fetchCatalogDetail(Number(selectedCatalogId)),
    enabled: selectedCatalogId !== '',
  })

  const applyCatalog = useMutation({
    mutationFn: async (payload: { catalog_model_id: number; overwrite: boolean }) => {
      await api.post(`/vehicles/${vehicleId}/catalog`, payload)
    },
    onSuccess: () => {
      notify('success', 'Ficha técnica y reglas del catálogo aplicadas al vehículo.')
      queryClient.invalidateQueries({ queryKey: ['vehicles'] })
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const createSpec = useMutation({
    mutationFn: async (payload: Record<string, unknown>) => {
      await api.post(`/vehicles/${vehicleId}/specs`, payload)
    },
    onSuccess: () => {
      notify('success', 'Referencia agregada a la ficha.')
      queryClient.invalidateQueries({ queryKey: ['vehicles', vehicleId, 'specs'] })
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const updateSpec = useMutation({
    mutationFn: async ({ specId, payload }: { specId: number; payload: Record<string, unknown> }) => {
      await api.patch(`/vehicles/${vehicleId}/specs/${specId}`, payload)
    },
    onSuccess: () => {
      notify('success', 'Referencia actualizada.')
      queryClient.invalidateQueries({ queryKey: ['vehicles', vehicleId, 'specs'] })
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const deleteSpec = useMutation({
    mutationFn: async (specId: number) => {
      await api.delete(`/vehicles/${vehicleId}/specs/${specId}`)
    },
    onSuccess: () => {
      notify('success', 'Referencia eliminada.')
      queryClient.invalidateQueries({ queryKey: ['vehicles', vehicleId, 'specs'] })
      onChanged()
    },
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  const catalogModels = catalogQuery.data ?? []
  const specs = specsQuery.data ?? []
  const catalogDetail = catalogDetailQuery.data

  return (
    <div className="space-y-6">
      <Section
        title="Catálogo maestro de referencias"
        description="Busca por marca, modelo o año y clona las referencias compatibles (aceite, filtros, bujías, batería, llantas, bombillos) y el plan de mantenimiento sugerido. Luego ajusta cada valor a tu vehículo."
      >
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className={labelClass} htmlFor="catalog-q">
              Marca o modelo
            </label>
            <input
              id="catalog-q"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Spark, Logan, Mazda 2…"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="catalog-brand">
              Marca exacta
            </label>
            <input
              id="catalog-brand"
              value={brand}
              onChange={(event) => setBrand(event.target.value)}
              placeholder="Chevrolet"
              className={inputClass}
            />
          </div>
          <div>
            <label className={labelClass} htmlFor="catalog-year">
              Año
            </label>
            <input
              id="catalog-year"
              type="number"
              min={1900}
              max={2100}
              value={year}
              onChange={(event) => setYear(event.target.value)}
              className={inputClass}
            />
          </div>
          <div className="flex items-end">
            <button
              type="button"
              className={secondaryButtonClass}
              onClick={() => catalogQuery.refetch()}
            >
              Buscar en catálogo
            </button>
          </div>
        </div>

        <div className="mt-4 grid gap-4 lg:grid-cols-[1.2fr_1fr]">
          <div className="rounded-lg border border-line bg-paper p-3">
            <p className="text-xs font-semibold uppercase tracking-wide text-muted">
              Modelos encontrados ({catalogModels.length})
            </p>
            {catalogQuery.isLoading ? (
              <p className="mt-2 text-sm text-muted">Buscando…</p>
            ) : catalogModels.length === 0 ? (
              <p className="mt-2 text-sm text-muted">
                Sin coincidencias. Ajusta la búsqueda o registra tus referencias manualmente abajo.
              </p>
            ) : (
              <ul className="mt-2 max-h-72 space-y-2 overflow-y-auto pr-1">
                {catalogModels.map((model) => (
                  <li key={model.id}>
                    <button
                      type="button"
                      onClick={() => setSelectedCatalogId(String(model.id))}
                      className={
                        selectedCatalogId === String(model.id)
                          ? 'w-full rounded-lg border border-brand bg-brand-soft px-3 py-2 text-left text-sm text-brand'
                          : 'w-full rounded-lg border border-line bg-surface px-3 py-2 text-left text-sm text-ink hover:border-brand'
                      }
                    >
                      <span className="font-semibold">
                        {model.brand} {model.model}
                      </span>{' '}
                      <span className="text-xs text-muted">
                        {model.year_from}-{model.year_to} · {model.engine ?? '—'} · {model.fuel_type}
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>

          <div className="rounded-lg border border-line bg-paper p-3">
            {selectedCatalogId === '' ? (
              <p className="text-sm text-muted">
                Selecciona un modelo del catálogo para ver sus referencias recomendadas.
              </p>
            ) : catalogDetailQuery.isLoading || !catalogDetail ? (
              <p className="text-sm text-muted">Cargando ficha del catálogo…</p>
            ) : (
              <>
                <p className="text-sm font-semibold text-ink">
                  {catalogDetail.brand} {catalogDetail.model} {catalogDetail.year_from}-
                  {catalogDetail.year_to}
                </p>
                <p className="mt-1 text-xs text-muted">
                  {catalogDetail.engine ?? 'Motor no especificado'} · Tanque{' '}
                  {catalogDetail.tank_capacity ?? '—'} {catalogDetail.tank_capacity ? 'gal' : ''}
                </p>
                <ul className="mt-3 space-y-1 text-xs text-ink-soft">
                  {catalogDetail.specs.slice(0, 6).map((spec) => (
                    <li key={spec.id}>
                      <span className="font-medium">{spec.label}:</span> {spec.recommended_value}
                    </li>
                  ))}
                  {catalogDetail.specs.length > 6 ? (
                    <li className="text-muted">+{catalogDetail.specs.length - 6} referencia(s) más…</li>
                  ) : null}
                </ul>
                <p className="mt-2 text-xs text-muted">
                  {catalogDetail.rules.length} regla(s) de mantenimiento sugeridas.
                </p>
                <div className="mt-3 flex flex-wrap gap-2">
                  <button
                    type="button"
                    disabled={applyCatalog.isPending}
                    className={primaryButtonClass}
                    onClick={() =>
                      applyCatalog.mutate({ catalog_model_id: catalogDetail.id, overwrite: false })
                    }
                  >
                    {applyCatalog.isPending ? 'Aplicando…' : 'Clonar referencias y reglas'}
                  </button>
                  <button
                    type="button"
                    disabled={applyCatalog.isPending}
                    className={secondaryButtonClass}
                    onClick={() =>
                      applyCatalog.mutate({ catalog_model_id: catalogDetail.id, overwrite: true })
                    }
                  >
                    Actualizar valores existentes
                  </button>
                </div>
              </>
            )}
          </div>
        </div>
      </Section>

      <Section
        title="Ficha técnica del vehículo"
        description={`${specs.length} referencia(s). Edita el valor recomendado o agrega tus propias referencias.`}
      >
        {specsQuery.isLoading ? (
          <p className="text-sm text-muted">Cargando ficha…</p>
        ) : specsQuery.isError ? (
          <ErrorNote message={getErrorMessage(specsQuery.error)} />
        ) : specs.length === 0 ? (
          <EmptyState
            title="Sin referencias en la ficha"
            description="Aplica un modelo del catálogo maestro o agrega manualmente el aceite, filtros, bujías, batería y llantas de tu vehículo."
          />
        ) : (
          <ul className="space-y-2">
            {specs.map((spec) => (
              <SpecRow
                key={spec.id}
                spec={spec}
                saving={updateSpec.isPending || deleteSpec.isPending}
                onSave={(value) => updateSpec.mutate({ specId: spec.id, payload: { value } })}
                onDelete={() => deleteSpec.mutate(spec.id)}
              />
            ))}
          </ul>
        )}

        <form
          className="mt-5 grid gap-3 rounded-lg border border-line bg-paper p-4 sm:grid-cols-2 lg:grid-cols-5"
          onSubmit={(event) => {
            event.preventDefault()
            const formElement = event.currentTarget
            const form = new FormData(formElement)
            const value = String(form.get('value') ?? '').trim()
            const notes = String(form.get('notes') ?? '').trim()
            createSpec.mutate(
              {
                category: String(form.get('category') ?? 'custom'),
                label: String(form.get('label') ?? '').trim(),
                value: value === '' ? null : value,
                notes: notes === '' ? null : notes,
              },
              { onSuccess: () => formElement.reset() },
            )
          }}
        >
          <div>
            <label className={labelClass} htmlFor="spec-category">
              Categoría
            </label>
            <select id="spec-category" name="category" className={inputClass} defaultValue="custom">
              {['custom', 'oil', 'oil_filter', 'air_filter', 'fuel_filter', 'cabin_filter', 'spark_plugs', 'timing_belt', 'coolant', 'battery', 'tires', 'tire_pressure', 'bulbs'].map(
                (category) => (
                  <option key={category} value={category}>
                    {labelFor(specCategoryLabels, category)}
                  </option>
                ),
              )}
            </select>
          </div>
          <div>
            <label className={labelClass} htmlFor="spec-label">
              Ítem
            </label>
            <input id="spec-label" name="label" required className={inputClass} placeholder="Ej. Llave de ruedas" />
          </div>
          <div>
            <label className={labelClass} htmlFor="spec-value">
              Valor recomendado
            </label>
            <input id="spec-value" name="value" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="spec-notes">
              Notas
            </label>
            <input id="spec-notes" name="notes" className={inputClass} />
          </div>
          <div className="flex items-end">
            <button type="submit" disabled={createSpec.isPending} className={secondaryButtonClass}>
              {createSpec.isPending ? 'Agregando…' : 'Agregar referencia'}
            </button>
          </div>
        </form>
      </Section>
    </div>
  )
}

function SpecRow({
  spec,
  saving,
  onSave,
  onDelete,
}: {
  spec: VehicleSpec
  saving: boolean
  onSave: (value: string | null) => void
  onDelete: () => void
}) {
  const [value, setValue] = useState(spec.value ?? '')

  useEffect(() => {
    setValue(spec.value ?? '')
  }, [spec.value])

  return (
    <li className="grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-[1fr_1.6fr_auto] sm:items-center">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wide text-muted">
          {labelFor(specCategoryLabels, spec.category)}
        </p>
        <p className="text-sm font-semibold text-ink">{spec.label}</p>
        {spec.notes ? <p className="mt-0.5 text-xs text-muted">{spec.notes}</p> : null}
      </div>
      <input
        aria-label={`Valor de ${spec.label}`}
        value={value}
        onChange={(event) => setValue(event.target.value)}
        className={inputClass}
      />
      <div className="flex items-center gap-3">
        <button
          type="button"
          disabled={saving}
          className={secondaryButtonClass}
          onClick={() => onSave(value.trim() === '' ? null : value.trim())}
        >
          Guardar
        </button>
        <button
          type="button"
          disabled={saving}
          className="text-xs font-medium text-danger hover:underline"
          onClick={() => onDelete()}
        >
          Eliminar
        </button>
      </div>
    </li>
  )
}

function ChecklistTab({ vehicleId, notify }: { vehicleId: number; notify: Notify }) {
  const [checked, setChecked] = useState<Record<string, boolean>>({})
  const checklistQuery = useQuery({
    queryKey: ['vehicles', vehicleId, 'checklist'],
    queryFn: () => fetchChecklist(vehicleId),
  })

  if (checklistQuery.isLoading) return <p className="text-sm text-muted">Armando checklist…</p>
  if (checklistQuery.isError || !checklistQuery.data) {
    return <ErrorNote message={getErrorMessage(checklistQuery.error)} />
  }

  const checklist = checklistQuery.data
  const pendingManual = checklist.manual_items.filter((item) => !checked[item.key]).length
  const canTravel = checklist.ready && pendingManual === 0

  return (
    <div className="space-y-6">
      <Section
        title="Checklist inteligente “Antes de viajar”"
        description="Cruza el historial real del vehículo (documentos, mantenimiento, aceite y llantas) con la revisión visual que haces antes de salir a carretera."
        action={
          <button
            type="button"
            className={secondaryButtonClass}
            onClick={() => checklistQuery.refetch()}
          >
            Actualizar
          </button>
        }
      >
        <div
          className={
            canTravel
              ? 'rounded-lg border border-success/40 bg-success-soft p-4 text-sm text-ink'
              : 'rounded-lg border border-danger/40 bg-danger-soft p-4 text-sm text-ink'
          }
        >
          <p className="font-semibold">
            {canTravel
              ? 'Listo para viajar: sin alertas pendientes y revisión visual completa.'
              : checklist.ready
                ? `Faltan ${pendingManual} punto(s) de revisión visual para salir.`
                : 'Hay alertas prioritarias del vehículo antes de salir a carretera.'}
          </p>
          <p className="mt-1 text-xs text-ink-soft">
            Odómetro actual: {numberLabel(checklist.current_odometer)} km · Fecha:{' '}
            {formatDate(checklist.date)}
          </p>
        </div>

        <div className="mt-5">
          <h3 className="text-sm font-semibold text-ink">Alertas prioritarias automáticas</h3>
          {checklist.alerts.length === 0 ? (
            <p className="mt-2 text-sm text-muted">
              Sin alertas prioritarias: documentos al día, mantenimiento en verde y llantas rotadas.
            </p>
          ) : (
            <ul className="mt-2 space-y-2">
              {checklist.alerts.map((alert, index) => (
                <li
                  key={`${alert.type}-${alert.reference_id ?? index}`}
                  className={
                    alert.severity === 'danger'
                      ? 'rounded-lg border border-danger/40 bg-danger-soft px-3 py-2 text-sm text-ink'
                      : 'rounded-lg border border-accent/40 bg-accent-soft px-3 py-2 text-sm text-ink'
                  }
                >
                  <span className="mr-1" aria-hidden="true">
                    {alert.icon}
                  </span>
                  {alert.message}
                </li>
              ))}
            </ul>
          )}
        </div>
      </Section>

      <Section
        title="Revisión visual manual"
        description="Marca cada punto cuando lo hayas verificado físicamente. La lista se configura en users.settings.vehicle.checklist_items."
      >
        {checklist.manual_items.length === 0 ? (
          <p className={helperClass}>No hay puntos manuales configurados.</p>
        ) : (
          <ul className="space-y-2">
            {checklist.manual_items.map((item) => (
              <li key={item.key}>
                <label className="flex cursor-pointer items-center gap-3 rounded-lg border border-line bg-surface px-3 py-2.5 text-sm text-ink">
                  <input
                    type="checkbox"
                    checked={checked[item.key] ?? false}
                    onChange={(event) => {
                      const next = event.target.checked
                      setChecked((current) => ({ ...current, [item.key]: next }))
                      if (next) notify('success', `${item.label}: revisado.`)
                    }}
                    className="h-4 w-4 rounded border-line-strong accent-brand"
                  />
                  <span className={checked[item.key] ? 'text-muted line-through' : ''}>{item.label}</span>
                </label>
              </li>
            ))}
          </ul>
        )}
      </Section>
    </div>
  )
}
