import { useQuery, useQueryClient } from '@tanstack/react-query'
import axios from 'axios'
import { createContext, useCallback, useContext, useMemo, type ReactNode } from 'react'
import { api, ensureCsrfCookie } from '../lib/api'
import type { User } from '../lib/types'

export interface LoginPayload {
  email: string
  password: string
  remember?: boolean
}

export interface RegisterPayload {
  name: string
  email: string
  password: string
  password_confirmation: string
  accept_terms: boolean
}

interface AuthContextValue {
  user: User | null
  isLoading: boolean
  login: (payload: LoginPayload) => Promise<User>
  register: (payload: RegisterPayload) => Promise<User>
  logout: () => Promise<void>
  deleteAccount: (payload: { password: string; confirm_delete: boolean }) => Promise<void>
}

const AuthContext = createContext<AuthContextValue | null>(null)

async function fetchCurrentUser(): Promise<User | null> {
  try {
    const response = await api.get<{ data: User }>('/me')
    return response.data.data
  } catch (error) {
    if (axios.isAxiosError(error) && error.response?.status === 401) {
      return null
    }
    throw error
  }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient()

  const { data, isLoading } = useQuery<User | null>({
    queryKey: ['me'],
    queryFn: fetchCurrentUser,
    retry: false,
    staleTime: 30_000,
  })

  const login = useCallback(
    async (payload: LoginPayload) => {
      await ensureCsrfCookie()
      const response = await api.post<{ data: User }>('/auth/login', payload)
      queryClient.setQueryData(['me'], response.data.data)
      return response.data.data
    },
    [queryClient],
  )

  const register = useCallback(
    async (payload: RegisterPayload) => {
      await ensureCsrfCookie()
      const response = await api.post<{ data: User }>('/auth/register', payload)
      queryClient.setQueryData(['me'], response.data.data)
      return response.data.data
    },
    [queryClient],
  )

  const logout = useCallback(async () => {
    await ensureCsrfCookie()
    await api.post('/auth/logout')
    queryClient.setQueryData(['me'], null)
  }, [queryClient])

  const deleteAccount = useCallback(
    async (payload: { password: string; confirm_delete: boolean }) => {
      await ensureCsrfCookie()
      await api.delete('/auth/account', { data: payload })
      queryClient.clear()
      queryClient.setQueryData(['me'], null)
    },
    [queryClient],
  )

  const value = useMemo<AuthContextValue>(
    () => ({ user: data ?? null, isLoading, login, register, logout, deleteAccount }),
    [data, isLoading, login, register, logout, deleteAccount],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext)

  if (!context) {
    throw new Error('useAuth must be used within an AuthProvider')
  }

  return context
}
