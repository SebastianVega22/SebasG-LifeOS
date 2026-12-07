export function LoadingScreen() {
  return (
    <div className="flex min-h-screen items-center justify-center">
      <div className="flex items-center gap-3 text-slate-400">
        <span className="h-2 w-2 animate-pulse rounded-full bg-indigo-400" />
        <span className="text-sm">Loading LifeOS…</span>
      </div>
    </div>
  )
}
