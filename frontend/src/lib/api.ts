import axios from 'axios'
import { translate } from '../i18n'

export const api = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  withXSRFToken: true,
  headers: {
    Accept: 'application/json',
  },
})

export async function ensureCsrfCookie(): Promise<void> {
  await axios.get('/sanctum/csrf-cookie', { withCredentials: true })
}

interface ValidationPayload {
  message?: string
  errors?: Record<string, string[]>
}

export function getErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const payload = error.response?.data as ValidationPayload | undefined
    const firstValidationError = payload?.errors
      ? Object.values(payload.errors)[0]?.[0]
      : undefined

    if (firstValidationError) return firstValidationError
    if (payload?.message) return payload.message
    if (error.response?.status === 401) {
      return translate('Your session expired. Please sign in again.')
    }
  }

  return translate('Something went wrong. Please try again.')
}
