import { Navigate, Outlet } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
import { hasModuleAccess } from '../lib/modules'
import type { ModuleKey } from '../lib/types'
import { LoadingScreen } from './LoadingScreen'

export function ProtectedRoute() {
  const { user, isLoading } = useAuth()

  if (isLoading) {
    return <LoadingScreen />
  }

  if (!user) {
    return <Navigate to="/login" replace />
  }

  return <Outlet />
}

export function SuperAdminRoute() {
  const { user } = useAuth()

  if (user?.role !== 'super_admin') {
    return <Navigate to="/" replace />
  }

  return <Outlet />
}

export function ModuleRoute({ module }: { module: ModuleKey }) {
  const { user, isLoading } = useAuth()

  if (isLoading) {
    return <LoadingScreen />
  }

  if (!user || !hasModuleAccess(user, module)) {
    return <Navigate to="/" replace />
  }

  return <Outlet />
}
