import { useQueryClient } from '@tanstack/react-query'
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react'
import { useAuth } from '../auth/AuthProvider'
import { api } from '../lib/api'
import type { Language, User, UserSettings } from '../lib/types'

export type { Language }

type TranslationMap = Record<string, string>

interface TranslationBundle {
  en?: TranslationMap
  es?: TranslationMap
  pt?: TranslationMap
}

const STORAGE_KEY = 'veyralife-language'

const modules = import.meta.glob<{ default: TranslationBundle }>('./translations/*.ts', {
  eager: true,
})

const dictionaries: Record<Language, TranslationMap> = { en: {}, es: {}, pt: {} }

for (const mod of Object.values(modules)) {
  const bundle = mod.default
  if (!bundle) continue
  for (const language of ['en', 'es', 'pt'] as const) {
    if (bundle[language]) {
      Object.assign(dictionaries[language], bundle[language])
    }
  }
}

export const languages: { value: Language; label: string }[] = [
  { value: 'en', label: 'English' },
  { value: 'es', label: 'Español' },
  { value: 'pt', label: 'Português' },
]

export function isLanguage(value: unknown): value is Language {
  return value === 'en' || value === 'es' || value === 'pt'
}

function readStoredLanguage(): Language | null {
  if (typeof window === 'undefined') return null
  try {
    const stored = window.localStorage.getItem(STORAGE_KEY)
    return isLanguage(stored) ? stored : null
  } catch {
    return null
  }
}

let activeLanguage: Language = readStoredLanguage() ?? 'en'

export function getLanguage(): Language {
  return activeLanguage
}

export function getLocale(language: Language = activeLanguage): string {
  if (language === 'es') return 'es-CO'
  if (language === 'pt') return 'pt-BR'
  return 'en-US'
}

function interpolate(template: string, params?: Record<string, string | number>): string {
  if (!params) return template
  return template.replace(/\{(\w+)\}/g, (match, key: string) =>
    params[key] !== undefined ? String(params[key]) : match,
  )
}

export function translate(
  key: string,
  params?: Record<string, string | number>,
  language: Language = activeLanguage,
): string {
  const template = dictionaries[language][key] ?? dictionaries.en[key] ?? key
  return interpolate(template, params)
}

export function translateIn(
  language: Language,
  key: string,
  params?: Record<string, string | number>,
): string {
  const template = dictionaries[language][key] ?? dictionaries.en[key] ?? key
  return interpolate(template, params)
}

interface I18nContextValue {
  language: Language
  setLanguage: (language: Language) => void
  t: (key: string, params?: Record<string, string | number>) => string
  locale: string
}

const I18nContext = createContext<I18nContextValue | null>(null)

export function I18nProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth()
  const queryClient = useQueryClient()
  const [language, setLanguageState] = useState<Language>(() => readStoredLanguage() ?? 'en')
  const hasExplicitChoice = useRef<boolean>(readStoredLanguage() !== null)

  activeLanguage = language

  useEffect(() => {
    document.documentElement.lang = language
    document.title = `VeyraLife | ${translate('Finance and discipline', undefined, language)}`
    const description = document.querySelector('meta[name="description"]')
    if (description) {
      description.setAttribute(
        'content',
        translate(
          'VeyraLife brings your cash flow and daily discipline into one calm, configurable workspace.',
          undefined,
          language,
        ),
      )
    }
    try {
      window.localStorage.setItem(STORAGE_KEY, language)
    } catch {
      // localStorage can be unavailable in private mode.
    }
  }, [language])

  // Keep the account preference in sync on a fresh device (no local choice yet).
  useEffect(() => {
    const preferred = user?.settings?.language
    if (!hasExplicitChoice.current && isLanguage(preferred) && preferred !== activeLanguage) {
      setLanguageState(preferred)
    }
    // Only react to a different authenticated user, not to local changes.
  }, [user?.id])

  const setLanguage = useCallback(
    (next: Language) => {
      hasExplicitChoice.current = true
      setLanguageState(next)
      activeLanguage = next
      try {
        window.localStorage.setItem(STORAGE_KEY, next)
      } catch {
        // Ignore storage failures.
      }

      if (user && user.settings.language !== next) {
        void api
          .patch<{ data: UserSettings }>('/settings', { language: next })
          .then((response) => {
            queryClient.setQueryData<User | null>(['me'], (previous) =>
              previous
                ? { ...previous, settings: response.data.data ?? { ...previous.settings, language: next } }
                : previous,
            )
          })
          .catch(() => {
            // The local switch still applies if persistence fails.
          })
      }
    },
    [queryClient, user],
  )

  const value = useMemo<I18nContextValue>(
    () => ({
      language,
      setLanguage,
      t: (key, params) => translate(key, params, language),
      locale: getLocale(language),
    }),
    [language, setLanguage],
  )

  return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>
}

export function useI18n(): I18nContextValue {
  const context = useContext(I18nContext)

  if (!context) {
    throw new Error('useI18n must be used within an I18nProvider')
  }

  return context
}
