import { useMemo, useState } from 'react'
import { applyImport, previewImport, rejectsUrl, type Action, type Preview, type Summary } from './api'

const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict']

function total(summary: Summary): number {
  return ACTIONS.reduce((sum, action) => sum + summary[action], 0)
}

export function App() {
  const [file, setFile] = useState<File | null>(null)
  const [preview, setPreview] = useState<Preview | null>(null)
  const [filter, setFilter] = useState<Action | 'all'>('all')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [applied, setApplied] = useState<Summary | null>(null)

  const rows = useMemo(() => {
    if (!preview) {
      return []
    }
    if (filter === 'all') {
      return preview.rows
    }
    return preview.rows.filter((row) => row.action === filter)
  }, [preview, filter])

  async function onPreview() {
    if (!file) {
      return
    }
    setBusy(true)
    setError(null)
    setApplied(null)
    try {
      setPreview(await previewImport(file))
      setFilter('all')
    } catch (caught) {
      setPreview(null)
      setError(caught instanceof Error ? caught.message : 'Preview failed')
    } finally {
      setBusy(false)
    }
  }

  async function onApply() {
    if (!preview) {
      return
    }
    setBusy(true)
    setError(null)
    try {
      const result = await applyImport(preview.token)
      setApplied(result.summary)
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'Apply failed')
    } finally {
      setBusy(false)
    }
  }

  return (
    <main>
      <h1>Enrolment sync</h1>
      <p>Upload a CSV, check what would change, then apply it.</p>
      <label>
        CSV file
        <input
          type="file"
          accept=".csv,text/csv"
          onChange={(event) => {
            setFile(event.target.files?.[0] ?? null)
          }}
        />
      </label>
      <button type="button" onClick={() => void onPreview()} disabled={!file || busy}>
        Preview
      </button>
      {error && <p role="alert">{error}</p>}
      {preview && (
        <section>
          <h2>Preview</h2>
          <p>
            {ACTIONS.map((action) => (
              <span key={action}>
                {action}: {preview.summary[action]}{' '}
              </span>
            ))}
          </p>
          {preview.rows.length < total(preview.summary) && (
            <p>Showing the first {preview.rows.length} rows. The summary covers the whole file.</p>
          )}
          <div>
            <button type="button" onClick={() => setFilter('all')} aria-pressed={filter === 'all'}>
              all
            </button>
            {ACTIONS.map((action) => (
              <button
                key={action}
                type="button"
                onClick={() => setFilter(action)}
                aria-pressed={filter === action}
              >
                {action}
              </button>
            ))}
          </div>
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Line</th>
                  <th>Action</th>
                  <th>Reason</th>
                  <th>Email</th>
                  <th>Name</th>
                  <th>Course</th>
                  <th>Role</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.line}>
                    <td>{row.line}</td>
                    <td>{row.action}</td>
                    <td>{row.reason}</td>
                    <td>{row.email}</td>
                    <td>{`${row.first_name} ${row.last_name}`.trim()}</td>
                    <td>{row.course_code}</td>
                    <td>{row.role}</td>
                    <td>{row.status}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {rows.length === 0 && <p>No rows for this filter in the loaded preview.</p>}
          <p>
            <a href={rejectsUrl(preview.token)}>Download rejects.csv</a>
          </p>
          <button type="button" onClick={() => void onApply()} disabled={busy || applied !== null}>
            Apply import
          </button>
          {applied && (
            <p role="status">
              Applied. create {applied.create}, update {applied.update}, unchanged {applied.unchanged},
              skip {applied.skip}, conflict {applied.conflict}.
            </p>
          )}
        </section>
      )}
    </main>
  )
}
