export default function App() {
  return (
    <main className="flex min-h-screen items-center justify-center px-6">
      <section className="max-w-xl text-center">
        <p className="text-sm font-semibold tracking-widest text-indigo-400 uppercase">LifeOS</p>
        <h1 className="mt-4 text-4xl font-semibold tracking-tight sm:text-5xl">
          Finance and discipline, in one place.
        </h1>
        <p className="mt-4 text-balance text-slate-400">
          Debt payoff projections, a gamified weekly calendar and a rewards store that respects
          your leisure budget.
        </p>
        <p className="mt-8 text-xs text-slate-500">
          Frontend running. API healthcheck at{' '}
          <a className="text-indigo-400 underline" href="/up">
            /up
          </a>
          .
        </p>
      </section>
    </main>
  )
}
