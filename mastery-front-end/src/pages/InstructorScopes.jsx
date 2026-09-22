import { Loader2, ShieldCheck, Trash2, UserCog } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { assignInstructorScope, getInstructorScopes, removeInstructorScope } from '../api/portal'
import { EmptyState, PageIntro, Panel, SectionHeader } from '../components/ui'

/**
 * Which courses each instructor is responsible for.
 *
 * This is read wherever teaching scope is enforced — an instructor editing
 * their own session, previewing a Smart Group, opening the weakness map — and
 * nothing in the application ever wrote it. Rows arrived from a demo seeder,
 * and in production are expected from a CRM sync that is not connected yet, so
 * an instructor without one is refused everywhere and no screen could fix it.
 */
export default function InstructorScopes() {
  const [data, setData] = useState({ items: [], instructors: [], courses: [], crm_groups: [] })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [saving, setSaving] = useState(false)
  const [form, setForm] = useState({ instructor_id: '', course_id: '', crm_group_id: '' })

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      setData(await getInstructorScopes())
    } catch (err) {
      setError(err?.message || 'Instructor scopes could not be loaded.')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => { load() }, [load])

  const assign = async (event) => {
    event.preventDefault()
    setError('')
    setNotice('')

    if (!form.instructor_id) {
      setError('Choose an instructor.')
      return
    }
    if (!form.course_id && !form.crm_group_id) {
      setError('Choose a course, a group, or both.')
      return
    }

    setSaving(true)
    try {
      await assignInstructorScope({
        instructor_id: Number(form.instructor_id),
        ...(form.course_id ? { course_id: form.course_id } : {}),
        ...(form.crm_group_id ? { crm_group_id: form.crm_group_id } : {}),
      })
      setForm({ instructor_id: '', course_id: '', crm_group_id: '' })
      setNotice('Scope assigned.')
      await load()
    } catch (err) {
      setError(err?.message || 'The scope could not be assigned.')
    } finally {
      setSaving(false)
    }
  }

  const remove = async (scope) => {
    const who = scope.instructor?.name || scope.instructor?.email || 'this instructor'
    const what = scope.course?.name || scope.crm_group?.name || 'this scope'
    if (!window.confirm(`Remove ${what} from ${who}? They lose access to its sessions and students.`)) return

    setError('')
    try {
      await removeInstructorScope(scope.id)
      await load()
    } catch (err) {
      setError(err?.message || 'The scope could not be removed.')
    }
  }

  const field = 'w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm text-ink-950 focus:border-teal-400 focus:outline-none'

  return <div className="animate-in">
    <PageIntro
      eyebrow="Access"
      title="Instructor teaching scope"
      description="An instructor can only manage the sessions, groups and students of a course assigned to them here."
    />

    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
    {notice && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{notice}</p>}

    <Panel className="mb-6">
      <SectionHeader title="Assign a course" subtitle="Name a course, a CRM group, or both." />
      <form onSubmit={assign} className="grid gap-3 p-5 sm:grid-cols-4 sm:p-6">
        <select
          value={form.instructor_id}
          onChange={(e) => setForm((f) => ({ ...f, instructor_id: e.target.value }))}
          className={field}
        >
          <option value="">Instructor…</option>
          {data.instructors.map((user) => (
            <option key={user.id} value={user.id}>{user.name} · {user.email}</option>
          ))}
        </select>

        <select
          value={form.course_id}
          onChange={(e) => setForm((f) => ({ ...f, course_id: e.target.value }))}
          className={field}
        >
          <option value="">Course…</option>
          {data.courses.map((course) => (
            <option key={course.id} value={course.id}>{course.name}</option>
          ))}
        </select>

        <select
          value={form.crm_group_id}
          onChange={(e) => setForm((f) => ({ ...f, crm_group_id: e.target.value }))}
          className={field}
        >
          <option value="">Group (optional)…</option>
          {data.crm_groups.map((group) => (
            <option key={group.id} value={group.id}>{group.name}</option>
          ))}
        </select>

        <button
          type="submit"
          disabled={saving}
          className="inline-flex items-center justify-center gap-2 rounded-xl bg-teal-700 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-teal-800 disabled:bg-slate-300"
        >
          <ShieldCheck size={14} />{saving ? 'Assigning…' : 'Assign scope'}
        </button>
      </form>
    </Panel>

    <Panel>
      <SectionHeader
        title="Current assignments"
        subtitle={loading ? 'Loading…' : `${data.items.length} assignment${data.items.length === 1 ? '' : 's'}`}
        action={<button onClick={load} className="text-xs font-bold text-teal-700">Refresh</button>}
      />

      {loading ? (
        <p className="flex items-center gap-2 p-6 text-sm font-semibold text-slate-500">
          <Loader2 size={16} className="animate-spin" />Loading assignments…
        </p>
      ) : !data.items.length ? (
        <EmptyState
          icon={UserCog}
          title="No instructor has a scope yet"
          description="Without one, an instructor cannot manage any session, and their Smart Groups match no students."
        />
      ) : (
        <div className="overflow-x-auto p-5 sm:p-6">
          <table className="w-full text-left text-sm">
            <thead className="text-[11px] font-bold uppercase tracking-wide text-slate-500">
              <tr>
                <th className="pb-3 pr-4">Instructor</th>
                <th className="pb-3 pr-4">Course</th>
                <th className="pb-3 pr-4">Group</th>
                <th className="pb-3 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {data.items.map((scope) => (
                <tr key={scope.id}>
                  <td className="py-3 pr-4">
                    <p className="font-semibold text-ink-950">{scope.instructor?.name || '—'}</p>
                    <p className="text-[11px] text-slate-500">{scope.instructor?.email}</p>
                  </td>
                  <td className="py-3 pr-4 text-slate-600">{scope.course?.name || <span className="text-slate-400">—</span>}</td>
                  <td className="py-3 pr-4 text-slate-600">{scope.crm_group?.name || <span className="text-slate-400">—</span>}</td>
                  <td className="py-3 text-right">
                    <button
                      type="button"
                      onClick={() => remove(scope)}
                      title="Remove this scope"
                      className="inline-grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500 transition hover:border-rose-300 hover:text-rose-600"
                    >
                      <Trash2 size={14} />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Panel>
  </div>
}
