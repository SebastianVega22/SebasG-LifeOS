import { Navigate, Outlet } from 'react-router-dom'
import { useAuth } from '../auth/AuthProvider'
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
