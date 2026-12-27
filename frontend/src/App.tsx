import { Navigate, Route, Routes } from 'react-router-dom'
import { Layout } from './components/Layout'
import { ProtectedRoute, SuperAdminRoute } from './components/ProtectedRoute'
import { AdminUsersPage } from './pages/AdminUsersPage'
import { AboutPage } from './pages/AboutPage'
import { DashboardPage } from './pages/DashboardPage'
import { FinancePage } from './pages/FinancePage'
import { FinanceInvestmentsPage } from './pages/FinanceInvestmentsPage'
import { ForgotPasswordPage } from './pages/ForgotPasswordPage'
import { LoginPage } from './pages/LoginPage'
import { GuidePage } from './pages/GuidePage'
import { PrivacyPage } from './pages/PrivacyPage'
import { RegisterPage } from './pages/RegisterPage'
import { ResetPasswordPage } from './pages/ResetPasswordPage'
import { RewardsPage } from './pages/RewardsPage'
import { SchedulePage } from './pages/SchedulePage'
import { SettingsPage } from './pages/SettingsPage'
import { SimulatorPage } from './pages/SimulatorPage'
import { TermsPage } from './pages/TermsPage'
import { VehiclesPage } from './pages/VehiclesPage'

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/register" element={<RegisterPage />} />
      <Route path="/forgot-password" element={<ForgotPasswordPage />} />
      <Route path="/reset-password" element={<ResetPasswordPage />} />
      <Route path="/privacidad" element={<PrivacyPage />} />
      <Route path="/terminos" element={<TermsPage />} />

      <Route element={<ProtectedRoute />}>
        <Route path="guia" element={<GuidePage />} />
        <Route path="onboarding" element={<Navigate to="/guia" replace />} />
        <Route element={<Layout />}>
          <Route index element={<DashboardPage />} />
          <Route path="finance" element={<FinancePage />} />
          <Route path="finance/investments" element={<FinanceInvestmentsPage />} />
          <Route path="vehicles" element={<VehiclesPage />} />
          <Route path="simulator" element={<SimulatorPage />} />
          <Route path="schedule" element={<SchedulePage />} />
          <Route path="rewards" element={<RewardsPage />} />
          <Route path="about" element={<AboutPage />} />
          <Route path="advisor" element={<Navigate to="/guia" replace />} />
          <Route path="settings" element={<SettingsPage />} />
          <Route element={<SuperAdminRoute />}>
            <Route path="admin/users" element={<AdminUsersPage />} />
          </Route>
        </Route>
      </Route>

      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
