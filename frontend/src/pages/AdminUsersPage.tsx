import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { useI18n } from '../i18n'
import { api, getErrorMessage } from '../lib/api'
import {
  cardClass,
  errorClass,
  helperClass,
  inputClass,
  labelClass,
  primaryButtonClass,
  secondaryButtonClass,
  successClass,
} from '../lib/styles'
import { MODULE_DEFINITIONS } from '../lib/modules'
import type { ModuleKey, UserRole } from '../lib/types'
import { Badge, EmptyState, PageHeader } from '../components/ui'

interface AdminUser {
  id: number
  name: string
  email: string
  role: UserRole
  is_active: boolean
  wallet_points: number
  current_streak: number
  longest_streak: number
  accounts_count: number
  debts_count: number
  tasks_count: number
  modules?: ModuleKey[]
  guides?: Record<string, string>
  created_at: string | null
}

interface AdminUsersResponse {
  data: AdminUser[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

interface CreateForm {
  name: string
  email: string
  password: string
  role: UserRole
  modules: ModuleKey[]
}

interface EditForm {
  name: string
  email: string
  role: UserRole
  modules: ModuleKey[]
}

const ALL_MODULES: ModuleKey[] = ['finance', 'auto', 'calendar']
const emptyCreateForm: CreateForm = { name: '', email: '', password: '', role: 'user', modules: [...ALL_MODULES] }

export function AdminUsersPage() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [showCreate, setShowCreate] = useState(false)
  const [createForm, setCreateForm] = useState<CreateForm>(emptyCreateForm)
  const [editing, setEditing] = useState<AdminUser | null>(null)
  const [editForm, setEditForm] = useState<EditForm>({ name: '', email: '', role: 'user', modules: [...ALL_MODULES] })
  const [resetting, setResetting] = useState<AdminUser | null>(null)
  const [resetPassword, setResetPassword] = useState('')
  const [temporaryPassword, setTemporaryPassword] = useState<string | null>(null)
  const [message, setMessage] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  const query = useQuery({
    queryKey: ['admin-users', search, page],
    queryFn: async () => {
      const response = await api.get<AdminUsersResponse>('/admin/users', {
        params: { search: search || undefined, page },
      })
      return response.data
    },
  })

  function invalidate() {
    return queryClient.invalidateQueries({ queryKey: ['admin-users'] })
  }

  function clearFeedback() {
    setError(null)
    setMessage(null)
  }

  const createMutation = useMutation({
    mutationFn: async (payload: CreateForm) => {
      const response = await api.post('/admin/users', payload)
      return response.data
    },
    onSuccess: () => {
      clearFeedback()
      setShowCreate(false)
      setCreateForm(emptyCreateForm)
      setMessage('User created.')
      void invalidate()
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const updateMutation = useMutation({
    mutationFn: async ({ id, payload }: { id: number; payload: EditForm }) => {
      const response = await api.patch(`/admin/users/${id}`, payload)
      return response.data
    },
    onSuccess: () => {
      clearFeedback()
      setEditing(null)
      setMessage('User updated.')
      void invalidate()
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const resetMutation = useMutation({
    mutationFn: async ({ id, password }: { id: number; password: string }) => {
      const response = await api.post<{ data: { password: string } }>(
        `/admin/users/${id}/reset-password`,
        password ? { password } : {},
      )
      return response.data.data
    },
    onSuccess: (data) => {
      clearFeedback()
      setResetting(null)
      setResetPassword('')
      setTemporaryPassword(data.password)
      setMessage('Password reset. Share the new password securely.')
      void invalidate()
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const toggleMutation = useMutation({
    mutationFn: async (user: AdminUser) => {
      const response = await api.post(`/admin/users/${user.id}/toggle-active`)
      return response.data
    },
    onSuccess: () => {
      clearFeedback()
      setMessage('User status updated.')
      void invalidate()
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  const deleteMutation = useMutation({
    mutationFn: async (user: AdminUser) => {
      await api.delete(`/admin/users/${user.id}`)
    },
    onSuccess: () => {
      clearFeedback()
      setMessage('User deleted.')
      void invalidate()
    },
    onError: (err) => setError(getErrorMessage(err)),
  })

  function openEdit(user: AdminUser) {
    clearFeedback()
    setEditing(user)
    setEditForm({
      name: user.name,
      email: user.email,
      role: user.role,
      modules: user.modules && user.modules.length > 0 ? [...user.modules] : [...ALL_MODULES],
    })
  }

  function toggleFormModule(
    modules: ModuleKey[],
    key: ModuleKey,
  ): ModuleKey[] {
    return modules.includes(key) ? modules.filter((item) => item !== key) : [...modules, key]
  }

  function ModulePicker({
    value,
    onChange,
  }: {
    value: ModuleKey[]
    onChange: (modules: ModuleKey[]) => void
  }) {
    return (
      <div>
        <p className={labelClass}>{t('Enabled modules')}</p>
        <p className={helperClass}>
          {t('Check modules in the order the user should complete their guides.')}
        </p>
        <div className="mt-2 grid gap-2">
          {MODULE_DEFINITIONS.map((module) => {
            const index = value.indexOf(module.key)
            const checked = index >= 0
            return (
              <label
                key={module.key}
                className={`flex cursor-pointer items-start gap-3 rounded-lg border p-2.5 text-sm ${
                  checked ? 'border-brand bg-brand-soft/50' : 'border-line bg-surface'
                }`}
              >
                <input
                  type="checkbox"
                  checked={checked}
                  onChange={() => onChange(toggleFormModule(value, module.key))}
                  className="mt-1 h-4 w-4 rounded border-line-strong accent-brand"
                />
                <span className="flex-1">
                  <span className="flex items-center justify-between gap-2 font-medium text-ink">
                    <span>{module.icon} {t(module.labelKey)}</span>
                    {checked ? <span className="rounded-full bg-brand px-2 py-0.5 text-[11px] text-brand-contrast">{index + 1}</span> : null}
                  </span>
                  <span className="mt-0.5 block text-xs leading-5 text-muted">{t(module.descriptionKey)}</span>
                </span>
              </label>
            )
          })}
        </div>
      </div>
    )
  }

  function openReset(user: AdminUser) {
    clearFeedback()
    setTemporaryPassword(null)
    setResetPassword('')
    setResetting(user)
  }

  function handleCreate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    createMutation.mutate(createForm)
  }

  function handleEdit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (editing) {
      updateMutation.mutate({ id: editing.id, payload: editForm })
    }
  }

  function handleReset(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (resetting) {
      resetMutation.mutate({ id: resetting.id, password: resetPassword })
    }
  }

  function handleDelete(user: AdminUser) {
    if (
      window.confirm(
        t('Delete {email}? This permanently removes the account and its data.', {
          email: user.email,
        }),
      )
    ) {
      deleteMutation.mutate(user)
    }
  }

  const users = query.data?.data ?? []
  const meta = query.data?.meta

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow={t('Super admin')}
        title={t('Users')}
        description={t('Manage VeyraLife accounts, roles, access and password resets.')}
        actions={
          <button
            type="button"
            className={`${primaryButtonClass} w-full sm:w-auto`}
            onClick={() => {
              clearFeedback()
              setCreateForm(emptyCreateForm)
              setShowCreate(true)
            }}
          >
            {t('New user')}
          </button>
        }
      />

      {message ? <p className={successClass}>{t(message)}</p> : null}
      {error ? <p className={errorClass}>{error}</p> : null}

      {temporaryPassword ? (
        <div className={cardClass}>
          <p className="text-sm font-semibold text-ink">{t('New password (shown once)')}</p>
          <p className="mt-2 break-all rounded-lg bg-paper px-3 py-2 font-mono text-sm text-ink">
            {temporaryPassword}
          </p>
          <p className={helperClass}>{t('Copy it now; it will not be displayed again.')}</p>
        </div>
      ) : null}

      <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
        <input
          type="search"
          value={search}
          onChange={(event) => {
            setSearch(event.target.value)
            setPage(1)
          }}
          placeholder={t('Search by name or email')}
          aria-label={t('Search users')}
          className={`${inputClass} w-full sm:max-w-sm`}
        />
        <span className="text-sm text-muted">
          {meta
            ? meta.total === 1
              ? t('{count} user', { count: meta.total })
              : t('{count} users', { count: meta.total })
            : ''}
        </span>
      </div>

      {query.isLoading ? (
        <p className="text-sm text-muted">{t('Loading users…')}</p>
      ) : query.isError ? (
        <p role="alert" className={errorClass}>
          {getErrorMessage(query.error)}
        </p>
      ) : users.length === 0 ? (
        <EmptyState
          title={t('No users found')}
          description={t('Try a different search or create a new user.')}
        />
      ) : (
        <>
          <ul className="space-y-3 md:hidden">
            {users.map((user) => {
              const accountsLabel =
                user.accounts_count === 1
                  ? t('{count} account', { count: user.accounts_count })
                  : t('{count} accounts', { count: user.accounts_count })
              const debtsLabel =
                user.debts_count === 1
                  ? t('{count} debt', { count: user.debts_count })
                  : t('{count} debts', { count: user.debts_count })

              return (
                <li key={user.id} className="rounded-xl border border-line bg-surface p-4">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium text-ink">{user.name}</p>
                      <p className="break-all text-xs text-muted">{user.email}</p>
                    </div>
                    <Badge tone={user.is_active ? 'success' : 'danger'}>
                      {user.is_active ? t('Active') : t('Inactive')}
                    </Badge>
                  </div>

                  <div className="mt-2 flex flex-wrap items-center gap-2">
                    <Badge tone={user.role === 'super_admin' ? 'brand' : 'neutral'}>
                      {user.role === 'super_admin' ? t('Super admin') : t('User')}
                    </Badge>
                  </div>

                  <p className="mt-2 text-xs leading-5 text-muted">
                    <span className="font-medium text-ink">{user.wallet_points}</span>{' '}
                    {user.current_streak === 1
                      ? t('pts · {days} day streak', { days: user.current_streak })
                      : t('pts · {days} days streak', { days: user.current_streak })}
                    <br />
                    {accountsLabel} · {debtsLabel}
                  </p>

                  <div className="mt-3 grid grid-cols-2 gap-2">
                    <button
                      type="button"
                      className={`${secondaryButtonClass} px-3 text-xs`}
                      onClick={() => openEdit(user)}
                    >
                      {t('Edit')}
                    </button>
                    <button
                      type="button"
                      className={`${secondaryButtonClass} px-3 text-xs`}
                      onClick={() => openReset(user)}
                    >
                      {t('Reset password')}
                    </button>
                    <button
                      type="button"
                      className={`${secondaryButtonClass} px-3 text-xs`}
                      onClick={() => toggleMutation.mutate(user)}
                      disabled={toggleMutation.isPending}
                    >
                      {user.is_active ? t('Deactivate') : t('Activate')}
                    </button>
                    <button
                      type="button"
                      className="inline-flex min-h-11 items-center justify-center rounded-lg border border-danger/30 bg-surface px-3 py-2.5 text-xs font-semibold text-danger transition-colors hover:bg-danger-soft disabled:opacity-60"
                      onClick={() => handleDelete(user)}
                      disabled={deleteMutation.isPending}
                    >
                      {t('Delete')}
                    </button>
                  </div>
                </li>
              )
            })}
          </ul>

          <div className="hidden overflow-x-auto rounded-xl border border-line bg-surface md:block">
            <table className="w-full min-w-[760px] text-left text-sm">
            <thead className="border-b border-line bg-paper text-xs uppercase tracking-wide text-muted">
              <tr>
                <th className="px-4 py-3 font-medium">{t('User')}</th>
                <th className="px-4 py-3 font-medium">{t('Role')}</th>
                <th className="px-4 py-3 font-medium">{t('Status')}</th>
                <th className="px-4 py-3 font-medium">{t('Activity')}</th>
                <th className="px-4 py-3 text-right font-medium">{t('Actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {users.map((user) => {
                const accountsLabel =
                  user.accounts_count === 1
                    ? t('{count} account', { count: user.accounts_count })
                    : t('{count} accounts', { count: user.accounts_count })
                const debtsLabel =
                  user.debts_count === 1
                    ? t('{count} debt', { count: user.debts_count })
                    : t('{count} debts', { count: user.debts_count })

                return (
                  <tr key={user.id} className="align-middle">
                    <td className="px-4 py-3">
                      <p className="font-medium text-ink">{user.name}</p>
                      <p className="text-xs text-muted">{user.email}</p>
                    </td>
                    <td className="px-4 py-3">
                      <Badge tone={user.role === 'super_admin' ? 'brand' : 'neutral'}>
                        {user.role === 'super_admin' ? t('Super admin') : t('User')}
                      </Badge>
                    </td>
                    <td className="px-4 py-3">
                      <Badge tone={user.is_active ? 'success' : 'danger'}>
                        {user.is_active ? t('Active') : t('Inactive')}
                      </Badge>
                    </td>
                    <td className="px-4 py-3 text-xs leading-5 text-muted">
                      <span className="font-medium text-ink">{user.wallet_points}</span>{' '}
                      {user.current_streak === 1
                        ? t('pts · {days} day streak', { days: user.current_streak })
                        : t('pts · {days} days streak', { days: user.current_streak })}
                      <br />
                      {accountsLabel} · {debtsLabel}
                    </td>
                    <td className="px-4 py-3">
                      <div className="flex flex-wrap justify-end gap-2">
                        <button type="button" className={secondaryButtonClass} onClick={() => openEdit(user)}>
                          {t('Edit')}
                        </button>
                        <button type="button" className={secondaryButtonClass} onClick={() => openReset(user)}>
                          {t('Reset password')}
                        </button>
                        <button
                          type="button"
                          className={secondaryButtonClass}
                          onClick={() => toggleMutation.mutate(user)}
                          disabled={toggleMutation.isPending}
                        >
                          {user.is_active ? t('Deactivate') : t('Activate')}
                        </button>
                        <button
                          type="button"
                          className="inline-flex items-center justify-center rounded-lg border border-danger/30 bg-surface px-4 py-2.5 text-sm font-semibold text-danger transition-colors hover:bg-danger-soft disabled:opacity-60"
                          onClick={() => handleDelete(user)}
                          disabled={deleteMutation.isPending}
                        >
                          {t('Delete')}
                        </button>
                      </div>
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
          </div>
        </>
      )}

      {meta && meta.last_page > 1 ? (
        <div className="flex flex-wrap items-center justify-between gap-3 text-sm text-muted">
          <button
            type="button"
            className={secondaryButtonClass}
            disabled={meta.current_page <= 1}
            onClick={() => setPage((current) => Math.max(1, current - 1))}
          >
            {t('Previous')}
          </button>
          <span>
            {t('Page {current} of {last}', {
              current: meta.current_page,
              last: meta.last_page,
            })}
          </span>
          <button
            type="button"
            className={secondaryButtonClass}
            disabled={meta.current_page >= meta.last_page}
            onClick={() => setPage((current) => current + 1)}
          >
            {t('Next')}
          </button>
        </div>
      ) : null}

      {showCreate ? (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 sm:items-center">
          <div className="max-h-[calc(100dvh-2rem)] w-full max-w-md overflow-y-auto rounded-xl border border-line bg-surface p-5 shadow-xl sm:p-6">
            <h2 className="text-lg font-semibold text-ink">{t('New user')}</h2>
            <form onSubmit={handleCreate} className="mt-4 space-y-4">
              <div>
                <label htmlFor="create-name" className={labelClass}>
                  {t('Name')}
                </label>
                <input
                  id="create-name"
                  required
                  className={inputClass}
                  value={createForm.name}
                  onChange={(event) => setCreateForm({ ...createForm, name: event.target.value })}
                />
              </div>
              <div>
                <label htmlFor="create-email" className={labelClass}>
                  {t('Email')}
                </label>
                <input
                  id="create-email"
                  type="email"
                  required
                  className={inputClass}
                  value={createForm.email}
                  onChange={(event) => setCreateForm({ ...createForm, email: event.target.value })}
                />
              </div>
              <div>
                <label htmlFor="create-password" className={labelClass}>
                  {t('Password')}
                </label>
                <input
                  id="create-password"
                  type="text"
                  minLength={8}
                  required
                  className={inputClass}
                  value={createForm.password}
                  onChange={(event) => setCreateForm({ ...createForm, password: event.target.value })}
                />
                <p className={helperClass}>{t('Minimum 8 characters.')}</p>
              </div>
              <div>
                <label htmlFor="create-role" className={labelClass}>
                  {t('Role')}
                </label>
                <select
                  id="create-role"
                  className={inputClass}
                  value={createForm.role}
                  onChange={(event) =>
                    setCreateForm({ ...createForm, role: event.target.value as UserRole })
                  }
                >
                  <option value="user">{t('User')}</option>
                  <option value="super_admin">{t('Super admin')}</option>
                </select>
              </div>
              <ModulePicker
                value={createForm.modules}
                onChange={(modules) => setCreateForm({ ...createForm, modules })}
              />
              <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" className={secondaryButtonClass} onClick={() => setShowCreate(false)}>
                  {t('Cancel')}
                </button>
                <button type="submit" className={primaryButtonClass} disabled={createMutation.isPending}>
                  {t('Create user')}
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}

      {editing ? (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 sm:items-center">
          <div className="max-h-[calc(100dvh-2rem)] w-full max-w-md overflow-y-auto rounded-xl border border-line bg-surface p-5 shadow-xl sm:p-6">
            <h2 className="text-lg font-semibold text-ink">{t('Edit user')}</h2>
            <form onSubmit={handleEdit} className="mt-4 space-y-4">
              <div>
                <label htmlFor="edit-name" className={labelClass}>
                  {t('Name')}
                </label>
                <input
                  id="edit-name"
                  required
                  className={inputClass}
                  value={editForm.name}
                  onChange={(event) => setEditForm({ ...editForm, name: event.target.value })}
                />
              </div>
              <div>
                <label htmlFor="edit-email" className={labelClass}>
                  {t('Email')}
                </label>
                <input
                  id="edit-email"
                  type="email"
                  required
                  className={inputClass}
                  value={editForm.email}
                  onChange={(event) => setEditForm({ ...editForm, email: event.target.value })}
                />
              </div>
              <div>
                <label htmlFor="edit-role" className={labelClass}>
                  {t('Role')}
                </label>
                <select
                  id="edit-role"
                  className={inputClass}
                  value={editForm.role}
                  onChange={(event) =>
                    setEditForm({ ...editForm, role: event.target.value as UserRole })
                  }
                >
                  <option value="user">{t('User')}</option>
                  <option value="super_admin">{t('Super admin')}</option>
                </select>
              </div>
              <ModulePicker
                value={editForm.modules}
                onChange={(modules) => setEditForm({ ...editForm, modules })}
              />
              <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" className={secondaryButtonClass} onClick={() => setEditing(null)}>
                  {t('Cancel')}
                </button>
                <button type="submit" className={primaryButtonClass} disabled={updateMutation.isPending}>
                  {t('Save changes')}
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}

      {resetting ? (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 sm:items-center">
          <div className="max-h-[calc(100dvh-2rem)] w-full max-w-md overflow-y-auto rounded-xl border border-line bg-surface p-5 shadow-xl sm:p-6">
            <h2 className="text-lg font-semibold text-ink">{t('Reset password')}</h2>
            <p className="mt-1 text-sm text-muted">
              {t('Set a new password for {email}. Leave it empty to generate a random one.', {
                email: resetting.email,
              })}
            </p>
            <form onSubmit={handleReset} className="mt-4 space-y-4">
              <div>
                <label htmlFor="reset-password" className={labelClass}>
                  {t('New password (optional)')}
                </label>
                <input
                  id="reset-password"
                  type="text"
                  minLength={8}
                  className={inputClass}
                  autoComplete="off"
                  placeholder={t('Generate automatically')}
                  value={resetPassword}
                  onChange={(event) => setResetPassword(event.target.value)}
                />
                <p className={helperClass}>
                  {t('Minimum 8 characters. Existing sessions will be revoked.')}
                </p>
              </div>
              <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" className={secondaryButtonClass} onClick={() => setResetting(null)}>
                  {t('Cancel')}
                </button>
                <button type="submit" className={primaryButtonClass} disabled={resetMutation.isPending}>
                  {t('Reset password')}
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}
    </div>
  )
}
