import { Navigate, Route, Routes } from 'react-router-dom'
import { Layout } from './components/Layout'
import { ModuleRoute, ProtectedRoute, SuperAdminRoute } from './components/ProtectedRoute'
import { AdminUsersPage } from './pages/AdminUsersPage'
import { AboutPage } from './pages/AboutPage'
import { CalendarGuidePage } from './pages/CalendarGuidePage'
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
import { VehicleGuidePage } from './pages/VehicleGuidePage'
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
        <Route element={<ModuleRoute module="finance" />}>
          <Route path="guia" element={<GuidePage />} />
          <Route path="guia/finanzas" element={<GuidePage />} />
        </Route>
        <Route element={<ModuleRoute module="auto" />}>
          <Route path="guia/auto" element={<VehicleGuidePage />} />
        </Route>
        <Route element={<ModuleRoute module="calendar" />}>
          <Route path="guia/calendario" element={<CalendarGuidePage />} />
        </Route>
        <Route path="onboarding" element={<Navigate to="/guia" replace />} />
        <Route element={<Layout />}>
          <Route index element={<DashboardPage />} />
          <Route element={<ModuleRoute module="finance" />}>
            <Route path="finance" element={<FinancePage />} />
            <Route path="finance/investments" element={<FinanceInvestmentsPage />} />
            <Route path="simulator" element={<SimulatorPage />} />
          </Route>
          <Route element={<ModuleRoute module="auto" />}>
            <Route path="vehicles" element={<VehiclesPage />} />
          </Route>
          <Route element={<ModuleRoute module="calendar" />}>
            <Route path="schedule" element={<SchedulePage />} />
            <Route path="rewards" element={<RewardsPage />} />
          </Route>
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
