import { useEffect, useRef, useState } from 'react'
import { useI18n } from '../i18n'

interface SpeechAlternative {
  transcript: string
}

interface SpeechResult {
  isFinal: boolean
  0: SpeechAlternative
  length: number
}

interface SpeechResultEvent {
  resultIndex: number
  results: ArrayLike<SpeechResult>
}

interface SpeechErrorEvent {
  error?: string
}

interface SpeechRecognitionLike {
  lang: string
  continuous: boolean
  interimResults: boolean
  maxAlternatives: number
  onresult: ((event: SpeechResultEvent) => void) | null
  onerror: ((event: SpeechErrorEvent) => void) | null
  onend: (() => void) | null
  start: () => void
  stop: () => void
  abort: () => void
}

type SpeechRecognitionConstructor = new () => SpeechRecognitionLike

function getSpeechRecognition(): SpeechRecognitionConstructor | null {
  if (typeof window === 'undefined') return null
  const candidate = window as unknown as {
    SpeechRecognition?: SpeechRecognitionConstructor
    webkitSpeechRecognition?: SpeechRecognitionConstructor
  }
  return candidate.SpeechRecognition ?? candidate.webkitSpeechRecognition ?? null
}

export function VoiceDictation({
  onTranscript,
  label,
  className = '',
}: {
  onTranscript: (text: string) => void
  label?: string
  className?: string
}) {
  const { t, language } = useI18n()
  const recognitionRef = useRef<SpeechRecognitionLike | null>(null)
  const [listening, setListening] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const supported = getSpeechRecognition() !== null

  useEffect(() => {
    return () => {
      recognitionRef.current?.abort()
      recognitionRef.current = null
    }
  }, [])

  function stop() {
    recognitionRef.current?.stop()
    setListening(false)
  }

  function start() {
    const Recognition = getSpeechRecognition()

    if (!Recognition) {
      setError(t('Voice dictation is not supported in this browser.'))
      return
    }

    try {
      const recognition = new Recognition()
      recognition.lang = language === 'es' ? 'es-CO' : language === 'pt' ? 'pt-BR' : 'en-US'
      recognition.continuous = true
      recognition.interimResults = false
      recognition.maxAlternatives = 1

      recognition.onresult = (event) => {
        let transcript = ''
        for (let index = event.resultIndex; index < event.results.length; index++) {
          const result = event.results[index]
          if (result.isFinal) {
            transcript += result[0]?.transcript ?? ''
          }
        }
        const clean = transcript.trim()
        if (clean !== '') {
          onTranscript(clean)
        }
      }

      recognition.onerror = (event) => {
        const code = event.error ?? ''
        if (code === 'not-allowed' || code === 'service-not-allowed') {
          setError(t('Microphone permission was denied.'))
        } else if (code === 'no-speech') {
          setError(t('No speech was detected.'))
        } else if (code !== 'aborted') {
          setError(t('Voice dictation is unavailable right now.'))
        }
        setListening(false)
      }

      recognition.onend = () => {
        setListening(false)
        recognitionRef.current = null
      }

      recognitionRef.current = recognition
      setError(null)
      setListening(true)
      recognition.start()
    } catch {
      setError(t('Voice dictation is unavailable right now.'))
      setListening(false)
    }
  }

  return (
    <span className={`inline-flex flex-wrap items-center gap-2 ${className}`}>
      <button
        type="button"
        onClick={listening ? stop : start}
        disabled={!supported}
        aria-pressed={listening}
        title={supported ? (label ?? t('Dictate')) : t('Voice dictation is not supported in this browser.')}
        className={`inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand/15 ${
          listening
            ? 'border-danger/50 bg-danger-soft text-danger'
            : 'border-line-strong bg-surface text-ink hover:border-brand/40 hover:bg-brand-soft/60 disabled:cursor-not-allowed disabled:opacity-50'
        }`}
      >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-3.5 w-3.5" aria-hidden="true">
          <rect x="9" y="3" width="6" height="11" rx="3" />
          <path d="M5 11a7 7 0 0 0 14 0M12 18v3M8 21h8" strokeLinecap="round" />
        </svg>
        {listening ? t('Listening…') : (label ?? t('Dictate'))}
      </button>
      {error ? <span className="text-[11px] text-danger">{error}</span> : null}
    </span>
  )
}
