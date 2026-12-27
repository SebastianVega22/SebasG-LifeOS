import { useMutation, useQuery } from '@tanstack/react-query'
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
import type { PicoPlacaCity, Vehicle, VehicleCatalogModel, VehicleSettings, VolumeUnit } from '../lib/types'

interface AutoDraft {
  step: 0 | 1
  catalog_model_id: string
  brand: string
  model: string
  year: string
  plate: string
  odometer: string
  fuel_type: string
  engine_displacement: string
  tank_capacity: string
  volume_unit: VolumeUnit
  pico_placa_city_id: string
  vehicle_id: number | null
  soat_expiry: string
  rtm_expiry: string
  tax_expiry: string
  insurance_expiry: string
  extinguisher_expiry: string
  notes: string
}

function defaultDraft(): AutoDraft {
  return {
    step: 0,
    catalog_model_id: '',
    brand: '',
    model: '',
    year: String(new Date().getFullYear()),
    plate: '',
    odometer: '0',
    fuel_type: 'gasoline',
    engine_displacement: '',
    tank_capacity: '',
    volume_unit: 'gal',
    pico_placa_city_id: '',
    vehicle_id: null,
    soat_expiry: '',
    rtm_expiry: '',
    tax_expiry: '',
    insurance_expiry: '',
    extinguisher_expiry: '',
    notes: '',
  }
}

function loadDraft(key: string): AutoDraft {
  try {
    const raw = window.localStorage.getItem(key)
    if (raw) {
      return { ...defaultDraft(), ...(JSON.parse(raw) as Partial<AutoDraft>) }
    }
  } catch {
    // ignore corrupted draft
  }
  return defaultDraft()
}

async function fetchCatalog(): Promise<VehicleCatalogModel[]> {
  const response = await api.get<{ data: VehicleCatalogModel[] }>('/vehicle-catalog')
  return response.data.data
}

async function fetchPicoCities(): Promise<PicoPlacaCity[]> {
  const response = await api.get<{ data: PicoPlacaCity[] }>('/vehicles/pico-placa-cities')
  return response.data.data
}

export function VehicleGuidePage() {
  const { user, completeGuide } = useAuth()
  const navigate = useNavigate()
  const storageKey = user ? `veyralife:guide:auto:${user.id}` : 'veyralife:guide:auto'
  const [draft, setDraft] = useState<AutoDraft>(() => loadDraft(storageKey))
  const [error, setError] = useState<string | null>(null)
  const [aiText, setAiText] = useState('')
  const [aiMessage, setAiMessage] = useState<string | null>(null)

  const catalogQuery = useQuery({ queryKey: ['vehicle-catalog', 'all'], queryFn: fetchCatalog })
  const citiesQuery = useQuery({ queryKey: ['pico-placa-cities'], queryFn: fetchPicoCities })
  const catalogModels = catalogQuery.data ?? []
  const cities = citiesQuery.data ?? []
  const settings: VehicleSettings = user?.settings.vehicle ?? {
    default_volume_unit: 'gal',
    near_km_pct: 10,
    near_days: 30,
    consumption_anomaly_pct: 20,
    fuel_types: ['gasoline', 'diesel', 'hybrid', 'gas', 'electric'],
    fuel_grades: ['corriente', 'extra', 'diesel'],
    maintenance_types: ['preventive', 'corrective'],
    maintenance_categories: ['oil_filters', 'brakes', 'suspension', 'timing_belt', 'tires', 'electrical', 'bodywork', 'other'],
    document_types: ['soat', 'rtm', 'tax', 'insurance', 'extinguisher'],
    document_warning_days: [30, 15, 7],
    odometer_reminder_days: 15,
    tire_rotation_km: 10000,
    tire_actions: ['purchase', 'rotation', 'alignment', 'balancing'],
    expense_categories: ['tolls', 'parking', 'car_wash', 'accessories', 'fines', 'insurance', 'tax', 'other'],
    checklist_oil_km: 5000,
    checklist_items: [],
  }

  useEffect(() => {
    if (user) {
      window.localStorage.setItem(storageKey, JSON.stringify(draft))
    }
  }, [draft, storageKey, user])

  function setField<K extends keyof AutoDraft>(key: K, value: AutoDraft[K]) {
    setDraft((current) => ({ ...current, [key]: value }))
  }

  function handleCatalogChange(value: string) {
    const selected = catalogModels.find((item) => String(item.id) === value)
    setDraft((current) => {
      if (!selected) return { ...current, catalog_model_id: value }
      const suggestedYear = Math.min(Math.max(new Date().getFullYear(), selected.year_from), selected.year_to)
      const liters = selected.tank_capacity_liters ?? selected.tank_capacity
      const gallons = selected.tank_capacity_gallons
      return {
        ...current,
        catalog_model_id: value,
        brand: selected.brand,
        model: selected.model,
        year: String(suggestedYear),
        fuel_type: settings.fuel_types.includes(selected.fuel_type) ? selected.fuel_type : 'gasoline',
        engine_displacement: selected.engine_displacement !== null ? String(selected.engine_displacement) : '',
        tank_capacity:
          current.volume_unit === 'l'
            ? (liters ?? '')
            : (gallons ?? (liters ? String(Number((Number(liters) / 3.785411784).toFixed(1))) : '')),
      }
    })
  }

  const aiExtract = useMutation({
    mutationFn: async () => {
      const response = await api.post<{ data: Record<string, unknown> }>('/ai/guides/auto', {
        section: draft.step === 0 ? 'vehicle' : 'documents',
        text: aiText,
        context: { brand: draft.brand, model: draft.model, year: draft.year },
      })
      return response.data.data
    },
    onSuccess: (data) => {
      setDraft((current) => {
        if (current.step === 0) {
          return {
            ...current,
            brand: typeof data.brand === 'string' ? data.brand : current.brand,
            model: typeof data.model === 'string' ? data.model : current.model,
            year: typeof data.year === 'number' ? String(data.year) : current.year,
            plate: typeof data.plate === 'string' ? data.plate : current.plate,
            odometer: typeof data.odometer === 'string' ? data.odometer : current.odometer,
            fuel_type: typeof data.fuel_type === 'string' && settings.fuel_types.includes(data.fuel_type) ? data.fuel_type : current.fuel_type,
            tank_capacity: typeof data.tank_capacity === 'string' ? data.tank_capacity : current.tank_capacity,
          }
        }
        return {
          ...current,
          soat_expiry: typeof data.soat_expiry === 'string' ? data.soat_expiry : current.soat_expiry,
          rtm_expiry: typeof data.rtm_expiry === 'string' ? data.rtm_expiry : current.rtm_expiry,
          tax_expiry: typeof data.tax_expiry === 'string' ? data.tax_expiry : current.tax_expiry,
          insurance_expiry: typeof data.insurance_expiry === 'string' ? data.insurance_expiry : current.insurance_expiry,
          extinguisher_expiry: typeof data.extinguisher_expiry === 'string' ? data.extinguisher_expiry : current.extinguisher_expiry,
          notes: typeof data.notes === 'string' ? data.notes : current.notes,
        }
      })
      if (draft.step === 0 && typeof data.plate === 'string' && data.plate !== '') {
        const match = catalogModels.find(
          (item) =>
            item.brand.toLowerCase() === String(data.brand ?? '').toLowerCase() &&
            item.model.toLowerCase() === String(data.model ?? '').toLowerCase(),
        )
        if (match) {
          setDraft((current) => ({
            ...current,
            catalog_model_id: String(match.id),
            brand: match.brand,
            model: match.model,
            year: typeof data.year === 'number' ? String(data.year) : current.year,
            fuel_type: settings.fuel_types.includes(match.fuel_type) ? match.fuel_type : current.fuel_type,
            engine_displacement: match.engine_displacement !== null ? String(match.engine_displacement) : current.engine_displacement,
          }))
        }
      }
      setAiText('')
      setAiMessage('Datos extraídos. Revisa y corrige antes de continuar.')
      setError(null)
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const createVehicle = useMutation({
    mutationFn: async () => {
      if (!draft.brand.trim() || !draft.model.trim() || !draft.plate.trim()) {
        throw new Error('Completa marca, modelo y placa del vehículo.')
      }
      const payload: Record<string, unknown> = {
        catalog_model_id: draft.catalog_model_id ? Number(draft.catalog_model_id) : null,
        brand: draft.brand.trim(),
        model: draft.model.trim(),
        year: Number(draft.year),
        plate: draft.plate,
        fuel_type: draft.fuel_type,
        volume_unit: draft.volume_unit,
        current_odometer: draft.odometer.trim() === '' ? '0' : draft.odometer,
        engine_displacement: draft.engine_displacement.trim() === '' ? null : draft.engine_displacement,
        tank_capacity: draft.tank_capacity.trim() === '' ? null : draft.tank_capacity,
        pico_placa_city_id: draft.pico_placa_city_id === '' ? null : Number(draft.pico_placa_city_id),
      }
      const response = await api.post<{ data: Vehicle }>('/vehicles', payload)
      return response.data.data
    },
    onSuccess: (vehicle) => {
      setDraft((current) => ({ ...current, step: 1, vehicle_id: vehicle.id }))
      setError(null)
      setAiMessage(null)
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const finishGuide = useMutation({
    mutationFn: async () => {
      const vehicleId = draft.vehicle_id

      if (!vehicleId) {
        throw new Error('Primero guarda el vehículo en el paso 1.')
      }

      const documents: { type: string; expiry_date: string }[] = [
        { type: 'soat', expiry_date: draft.soat_expiry },
        { type: 'rtm', expiry_date: draft.rtm_expiry },
        { type: 'tax', expiry_date: draft.tax_expiry },
        { type: 'insurance', expiry_date: draft.insurance_expiry },
        { type: 'extinguisher', expiry_date: draft.extinguisher_expiry },
      ].filter((item) => item.expiry_date !== '')

      for (const document of documents) {
        await api.post(`/vehicles/${vehicleId}/documents`, {
          type: document.type,
          expiry_date: document.expiry_date,
          cost: 0,
          notes: draft.notes.trim() === '' ? null : draft.notes.trim(),
        })
      }

      return completeGuide('auto', 'completed')
    },
    onSuccess: (updatedUser) => {
      navigate(nextPendingGuide(updatedUser) ?? '/vehicles', { replace: true })
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const skip = useMutation({
    mutationFn: () => completeGuide('auto', 'skipped'),
    onSuccess: (updatedUser) => navigate(nextPendingGuide(updatedUser) ?? '/vehicles', { replace: true }),
    onError: (err) => setError(getErrorMessage(err)),
  })

  if (!user) return null

  const status = guideStatus(user, 'auto')

  if (status === 'completed' || status === 'skipped') {
    return (
      <div className="min-h-screen bg-paper">
        <div className="mx-auto flex max-w-3xl flex-col items-center px-4 py-16 text-center">
          <Badge tone="success">Guía de VeyraLife Auto completada</Badge>
          <h1 className="mt-4 text-2xl font-semibold text-ink">Tu vehículo ya está configurado</h1>
          <p className="mt-3 max-w-xl text-sm leading-6 text-muted">
            Puedes registrar tanqueadas, mantenimientos, documentos y alertas desde VeyraLife Auto.
          </p>
          <div className="mt-6 flex flex-wrap justify-center gap-3">
            <Link to="/vehicles" className={primaryButtonClass}>
              Ir a VeyraLife Auto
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
        <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-4 py-5 sm:px-6">
          <div className="flex items-center gap-3">
            <img src="/logo-mark.png" alt="VeyraLife" className="h-9 w-9 rounded-lg object-cover" />
            <span>
              <span className="block text-sm font-semibold text-ink">Guía de VeyraLife Auto</span>
              <span className="block text-xs text-muted">VeyraLife · Auto</span>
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
            {draft.step === 0 ? 'Configura tu vehículo' : 'Documentos y vencimientos'}
          </h1>
          <p className="mt-2 max-w-2xl text-sm leading-6 text-muted">
            {draft.step === 0
              ? 'Elige un modelo del catálogo o completa los datos básicos. Se clonarán las referencias y reglas de mantenimiento compatibles.'
              : 'Opcional: agrega fechas de SOAT, RTM, impuesto, póliza y kit para que VeyraLife Auto te avise a tiempo.'}
          </p>
        </div>

        <section className="rounded-xl border border-line bg-surface p-4 sm:p-5">
          <p className="text-sm font-semibold text-ink">Asistente IA + dictado por voz</p>
          <p className={helperClass}>
            {draft.step === 0
              ? 'Ej: «Tengo un Renault Duster 2016 placa ABC123 con 85000 km, gasolina, tanque de 50 litros».'
              : 'Ej: «El SOAT vence el 30 de junio de 2027, la RTM en marzo de 2027 y el impuesto en abril».'}
          </p>
          <textarea
            rows={2}
            value={aiText}
            onChange={(event) => setAiText(event.target.value)}
            className={`${inputClass} mt-3`}
            placeholder="Escríbeme o dicta los datos..."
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
          <section className="grid gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2 sm:p-5">
            <div className="sm:col-span-2">
              <label className={labelClass} htmlFor="guide-auto-catalog">Catálogo maestro (opcional)</label>
              <select
                id="guide-auto-catalog"
                value={draft.catalog_model_id}
                onChange={(event) => handleCatalogChange(event.target.value)}
                className={inputClass}
              >
                <option value="">Sin catálogo: registro manual</option>
                {catalogModels.map((item) => (
                  <option key={item.id} value={item.id}>
                    {item.brand} {item.model} {item.year_from}-{item.year_to} · {item.engine ?? ''}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-brand">Marca</label>
              <input
                id="guide-auto-brand"
                value={draft.brand}
                onChange={(event) => setField('brand', event.target.value)}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-model">Modelo</label>
              <input
                id="guide-auto-model"
                value={draft.model}
                onChange={(event) => setField('model', event.target.value)}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-year">Año</label>
              <input
                id="guide-auto-year"
                type="number"
                min={1995}
                max={2027}
                value={draft.year}
                onChange={(event) => setField('year', event.target.value)}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-plate">Placa</label>
              <input
                id="guide-auto-plate"
                value={draft.plate}
                onChange={(event) => setField('plate', event.target.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase())}
                className={inputClass}
                placeholder="ABC123"
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-odometer">Odómetro actual (km)</label>
              <input
                id="guide-auto-odometer"
                type="number"
                min={0}
                step="0.01"
                value={draft.odometer}
                onChange={(event) => setField('odometer', event.target.value)}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-fuel">Combustible</label>
              <select
                id="guide-auto-fuel"
                value={draft.fuel_type}
                onChange={(event) => setField('fuel_type', event.target.value)}
                className={inputClass}
              >
                {settings.fuel_types.map((fuel) => (
                  <option key={fuel} value={fuel}>
                    {fuel === 'gasoline' ? 'Gasolina' : fuel === 'diesel' ? 'Diésel' : fuel === 'hybrid' ? 'Híbrido' : fuel === 'gas' ? 'Gas' : 'Eléctrico'}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-tank">Capacidad del tanque ({draft.volume_unit === 'l' ? 'L' : 'gal'})</label>
              <input
                id="guide-auto-tank"
                type="number"
                min={0}
                step="0.01"
                value={draft.tank_capacity}
                onChange={(event) => setField('tank_capacity', event.target.value)}
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-unit">Unidad de volumen</label>
              <select
                id="guide-auto-unit"
                value={draft.volume_unit}
                onChange={(event) => setField('volume_unit', event.target.value as VolumeUnit)}
                className={inputClass}
              >
                <option value="gal">Galones (gal)</option>
                <option value="l">Litros (L)</option>
              </select>
            </div>
            <div>
              <label className={labelClass} htmlFor="guide-auto-city">Ciudad pico y placa</label>
              <select
                id="guide-auto-city"
                value={draft.pico_placa_city_id}
                onChange={(event) => setField('pico_placa_city_id', event.target.value)}
                className={inputClass}
              >
                <option value="">Sin configurar</option>
                {cities.map((city) => (
                  <option key={city.id} value={city.id}>{city.name}</option>
                ))}
              </select>
            </div>
            <div className="sm:col-span-2 flex justify-end">
              <button
                type="button"
                className={primaryButtonClass}
                disabled={createVehicle.isPending}
                onClick={() => createVehicle.mutate()}
              >
                {createVehicle.isPending ? 'Guardando…' : 'Guardar vehículo y continuar'}
              </button>
            </div>
          </section>
        ) : (
          <section className="grid gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2 sm:p-5">
            {[
              ['soat_expiry', 'Vencimiento SOAT'],
              ['rtm_expiry', 'Vencimiento RTM'],
              ['tax_expiry', 'Vencimiento impuesto vehicular'],
              ['insurance_expiry', 'Vencimiento póliza todo riesgo'],
              ['extinguisher_expiry', 'Vencimiento extintor / kit'],
            ].map(([key, label]) => (
              <div key={key}>
                <label className={labelClass} htmlFor={`guide-auto-${key}`}>{label}</label>
                <input
                  id={`guide-auto-${key}`}
                  type="date"
                  value={String(draft[key as keyof AutoDraft] ?? '')}
                  onChange={(event) => setField(key as keyof AutoDraft, event.target.value as never)}
                  className={inputClass}
                />
              </div>
            ))}
            <div className="sm:col-span-2">
              <label className={labelClass} htmlFor="guide-auto-notes">Notas</label>
              <input
                id="guide-auto-notes"
                value={draft.notes}
                onChange={(event) => setField('notes', event.target.value)}
                className={inputClass}
                placeholder="Observaciones opcionales"
              />
            </div>
            <div className="sm:col-span-2 flex flex-wrap justify-between gap-2">
              <button
                type="button"
                className={secondaryButtonClass}
                onClick={() => setDraft((current) => ({ ...current, step: 0 }))}
              >
                Volver al vehículo
              </button>
              <button
                type="button"
                className={primaryButtonClass}
                disabled={finishGuide.isPending}
                onClick={() => finishGuide.mutate()}
              >
                {finishGuide.isPending ? 'Guardando…' : 'Guardar documentos y terminar'}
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
