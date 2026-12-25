import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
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
import type { UserRole } from '../lib/types'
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
}

interface EditForm {
  name: string
  email: string
  role: UserRole
}

const emptyCreateForm: CreateForm = { name: '', email: '', password: '', role: 'user' }

export function AdminUsersPage() {
  const queryClient = useQueryClient()
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [showCreate, setShowCreate] = useState(false)
  const [createForm, setCreateForm] = useState<CreateForm>(emptyCreateForm)
  const [editing, setEditing] = useState<AdminUser | null>(null)
  const [editForm, setEditForm] = useState<EditForm>({ name: '', email: '', role: 'user' })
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
    setEditForm({ name: user.name, email: user.email, role: user.role })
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
    if (window.confirm(`Delete ${user.email}? This permanently removes the account and its data.`)) {
      deleteMutation.mutate(user)
    }
  }

  const users = query.data?.data ?? []
  const meta = query.data?.meta

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Super admin"
        title="Users"
        description="Manage LifeOS accounts, roles, access and password resets."
        actions={
          <button
            type="button"
            className={primaryButtonClass}
            onClick={() => {
              clearFeedback()
              setCreateForm(emptyCreateForm)
              setShowCreate(true)
            }}
          >
            New user
          </button>
        }
      />

      {message ? <p className={successClass}>{message}</p> : null}
      {error ? <p className={errorClass}>{error}</p> : null}

      {temporaryPassword ? (
        <div className={cardClass}>
          <p className="text-sm font-semibold text-ink">New password (shown once)</p>
          <p className="mt-2 break-all rounded-lg bg-paper px-3 py-2 font-mono text-sm text-ink">
            {temporaryPassword}
          </p>
          <p className={helperClass}>Copy it now; it will not be displayed again.</p>
        </div>
      ) : null}

      <div className="flex flex-wrap items-center gap-3">
        <input
          type="search"
          value={search}
          onChange={(event) => {
            setSearch(event.target.value)
            setPage(1)
          }}
          placeholder="Search by name or email"
          aria-label="Search users"
          className={`${inputClass} max-w-sm`}
        />
        <span className="text-sm text-muted">
          {meta ? `${meta.total} user${meta.total === 1 ? '' : 's'}` : ''}
        </span>
      </div>

      {query.isLoading ? (
        <p className="text-sm text-muted">Loading users…</p>
      ) : query.isError ? (
        <p role="alert" className={errorClass}>
          {getErrorMessage(query.error)}
        </p>
      ) : users.length === 0 ? (
        <EmptyState title="No users found" description="Try a different search or create a new user." />
      ) : (
        <div className="overflow-x-auto rounded-xl border border-line bg-surface">
          <table className="w-full min-w-[760px] text-left text-sm">
            <thead className="border-b border-line bg-paper text-xs uppercase tracking-wide text-muted">
              <tr>
                <th className="px-4 py-3 font-medium">User</th>
                <th className="px-4 py-3 font-medium">Role</th>
                <th className="px-4 py-3 font-medium">Status</th>
                <th className="px-4 py-3 font-medium">Activity</th>
                <th className="px-4 py-3 text-right font-medium">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {users.map((user) => (
                <tr key={user.id} className="align-middle">
                  <td className="px-4 py-3">
                    <p className="font-medium text-ink">{user.name}</p>
                    <p className="text-xs text-muted">{user.email}</p>
                  </td>
                  <td className="px-4 py-3">
                    <Badge tone={user.role === 'super_admin' ? 'brand' : 'neutral'}>
                      {user.role === 'super_admin' ? 'Super admin' : 'User'}
                    </Badge>
                  </td>
                  <td className="px-4 py-3">
                    <Badge tone={user.is_active ? 'success' : 'danger'}>
                      {user.is_active ? 'Active' : 'Inactive'}
                    </Badge>
                  </td>
                  <td className="px-4 py-3 text-xs leading-5 text-muted">
                    <span className="font-medium text-ink">{user.wallet_points}</span> pts ·{' '}
                    {user.current_streak} day streak
                    <br />
                    {user.accounts_count} accounts · {user.debts_count} debts
                  </td>
                  <td className="px-4 py-3">
                    <div className="flex flex-wrap justify-end gap-2">
                      <button type="button" className={secondaryButtonClass} onClick={() => openEdit(user)}>
                        Edit
                      </button>
                      <button type="button" className={secondaryButtonClass} onClick={() => openReset(user)}>
                        Reset password
                      </button>
                      <button
                        type="button"
                        className={secondaryButtonClass}
                        onClick={() => toggleMutation.mutate(user)}
                        disabled={toggleMutation.isPending}
                      >
                        {user.is_active ? 'Deactivate' : 'Activate'}
                      </button>
                      <button
                        type="button"
                        className="inline-flex items-center justify-center rounded-lg border border-danger/30 bg-surface px-4 py-2.5 text-sm font-semibold text-danger transition-colors hover:bg-danger-soft disabled:opacity-60"
                        onClick={() => handleDelete(user)}
                        disabled={deleteMutation.isPending}
                      >
                        Delete
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {meta && meta.last_page > 1 ? (
        <div className="flex items-center justify-between gap-3 text-sm text-muted">
          <button
            type="button"
            className={secondaryButtonClass}
            disabled={meta.current_page <= 1}
            onClick={() => setPage((current) => Math.max(1, current - 1))}
          >
            Previous
          </button>
          <span>
            Page {meta.current_page} of {meta.last_page}
          </span>
          <button
            type="button"
            className={secondaryButtonClass}
            disabled={meta.current_page >= meta.last_page}
            onClick={() => setPage((current) => current + 1)}
          >
            Next
          </button>
        </div>
      ) : null}

      {showCreate ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4">
          <div className="w-full max-w-md rounded-xl border border-line bg-surface p-6 shadow-xl">
            <h2 className="text-lg font-semibold text-ink">New user</h2>
            <form onSubmit={handleCreate} className="mt-4 space-y-4">
              <div>
                <label htmlFor="create-name" className={labelClass}>
                  Name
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
                  Email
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
                  Password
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
                <p className={helperClass}>Minimum 8 characters.</p>
              </div>
              <div>
                <label htmlFor="create-role" className={labelClass}>
                  Role
                </label>
                <select
                  id="create-role"
                  className={inputClass}
                  value={createForm.role}
                  onChange={(event) =>
                    setCreateForm({ ...createForm, role: event.target.value as UserRole })
                  }
                >
                  <option value="user">User</option>
                  <option value="super_admin">Super admin</option>
                </select>
              </div>
              <div className="flex justify-end gap-2">
                <button type="button" className={secondaryButtonClass} onClick={() => setShowCreate(false)}>
                  Cancel
                </button>
                <button type="submit" className={primaryButtonClass} disabled={createMutation.isPending}>
                  Create user
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}

      {editing ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4">
          <div className="w-full max-w-md rounded-xl border border-line bg-surface p-6 shadow-xl">
            <h2 className="text-lg font-semibold text-ink">Edit user</h2>
            <form onSubmit={handleEdit} className="mt-4 space-y-4">
              <div>
                <label htmlFor="edit-name" className={labelClass}>
                  Name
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
                  Email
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
                  Role
                </label>
                <select
                  id="edit-role"
                  className={inputClass}
                  value={editForm.role}
                  onChange={(event) =>
                    setEditForm({ ...editForm, role: event.target.value as UserRole })
                  }
                >
                  <option value="user">User</option>
                  <option value="super_admin">Super admin</option>
                </select>
              </div>
              <div className="flex justify-end gap-2">
                <button type="button" className={secondaryButtonClass} onClick={() => setEditing(null)}>
                  Cancel
                </button>
                <button type="submit" className={primaryButtonClass} disabled={updateMutation.isPending}>
                  Save changes
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}

      {resetting ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4">
          <div className="w-full max-w-md rounded-xl border border-line bg-surface p-6 shadow-xl">
            <h2 className="text-lg font-semibold text-ink">Reset password</h2>
            <p className="mt-1 text-sm text-muted">
              Set a new password for {resetting.email}. Leave it empty to generate a random one.
            </p>
            <form onSubmit={handleReset} className="mt-4 space-y-4">
              <div>
                <label htmlFor="reset-password" className={labelClass}>
                  New password (optional)
                </label>
                <input
                  id="reset-password"
                  type="text"
                  minLength={8}
                  className={inputClass}
                  autoComplete="off"
                  placeholder="Generate automatically"
                  value={resetPassword}
                  onChange={(event) => setResetPassword(event.target.value)}
                />
                <p className={helperClass}>Minimum 8 characters. Existing sessions will be revoked.</p>
              </div>
              <div className="flex justify-end gap-2">
                <button type="button" className={secondaryButtonClass} onClick={() => setResetting(null)}>
                  Cancel
                </button>
                <button type="submit" className={primaryButtonClass} disabled={resetMutation.isPending}>
                  Reset password
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}
    </div>
  )
}
