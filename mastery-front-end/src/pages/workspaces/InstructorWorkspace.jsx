import { BookOpen, Bot, FolderOpen, GraduationCap, Upload, Users } from 'lucide-react'
import { useMemo, useState } from 'react'
import { getGroupStudents } from '../../api/instructor'
import { portalPaths } from '../../api/portal'
import { UploadMaterialForm } from '../../components/forms/UploadMaterialForm'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton, UserAvatar } from '../../components/ui'
import { Can } from '../../components/auth'
import { CAPABILITY } from '../../context/permissions'
import { useUser } from '../../context/UserContext'
import { useCollection } from '../../hooks/useCollection'
import { instructorCanUploadMaterials, sessionOptions } from '../../utils/academicOptions'

const materialStatusLabel = (item) => {
  const status = String(item.status || '').toLowerCase()
  if (status === 'failed') return 'Rejected'
  if (status === 'indexed' || status === 'published') return 'Approved'
  if (status === 'processing' || status === 'pending') return 'Pending'
  return item.status || 'Pending'
}

const materialStatusTone = (item) => {
  const status = String(item.status || '').toLowerCase()
  if (status === 'failed') return 'rose'
  if (status === 'indexed' || status === 'published') return 'mint'
  return 'amber'
}

export const InstructorHome = ({ onNavigate }) => {
  const remote = useCollection(portalPaths.instructorMaterials)
  const items = remote.items
  const add = (material) => remote.setItems((current) => [
    ...(Array.isArray(material) ? material : [material]),
    ...current,
  ])
  const structureRemote = useCollection(portalPaths.instructorScope)
  const structures = structureRemote.items
  const [uploadOpen, setUploadOpen] = useState(false)
  const indexed = items.filter((item) => String(item.status || '').toLowerCase() === 'indexed').length
  const processing = items.filter((item) => String(item.status || '').toLowerCase() === 'processing').length
  const canUploadMaterials = instructorCanUploadMaterials('instructor', structures) && !structureRemote.loading

  const allLoading = remote.loading || structureRemote.loading
  
  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Instructor"
        title="Instructor workspace"
        description="Manage assigned learning materials and verify what students can retrieve through Mastery AI."
        action={canUploadMaterials ? <Can permission={CAPABILITY.MATERIAL_UPLOAD}><button type="button" onClick={() => setUploadOpen(true)} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Upload material</button></Can> : null}
      />
      {allLoading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={BookOpen} label="Assigned courses" value={String(items.length ? new Set(items.map((item) => item.course || item.diploma)).size : 0)} hint="From your scope" />
        <StatCard icon={FolderOpen} label="Learning materials" value={String(items.length)} hint={`${indexed} indexed · ${processing} processing`} tone="violet" />
        <StatCard icon={GraduationCap} label="Student scope" value="—" hint="From server" tone="blue" />
        <StatCard icon={Bot} label="AI ready" value={items.length ? `${Math.round((indexed / items.length) * 100)}%` : '—'} hint="Indexed coverage" tone="amber" />
      </div>}
      <div className="grid gap-4 lg:grid-cols-2">
        <Panel>
          <SectionHeader title="Material processing" subtitle="Uploaded files stay hidden from AI until they are approved." action={<button type="button" onClick={() => onNavigate('instructor-materials')} className="text-xs font-bold text-teal-700">View all</button>} />
          {remote.loading && <ListSkeleton rows={4} />}
          {!remote.loading && !items.length && <EmptyState icon={FolderOpen} title="No materials yet" description="Materials assigned to your courses will appear here from the server." />}
          {!!items.length && (
            <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
              {items.slice(0, 4).map((item) => (
                <div key={item.id || item.name} className="flex items-center justify-between gap-3 py-3">
                  <div>
                    <p className="text-sm font-bold text-ink-950">{item.name || item.title}</p>
                    <p className="mt-1 text-xs text-slate-500">{item.session || item.type}</p>
                  </div>
                  <Pill tone={materialStatusTone(item)}>{materialStatusLabel(item)}</Pill>
                </div>
              ))}
            </div>
          )}
        </Panel>
        <Panel className="p-6">
          <h3 className="font-bold text-ink-950">AI retrieval readiness</h3>
          <p className="mt-2 text-sm text-slate-500">Only approved, indexed materials become retrievable by the student Diploma Assistant. Pending and rejected uploads stay hidden from student AI scope.</p>
        </Panel>
      </div>
      {canUploadMaterials && (
        <UploadMaterialForm open={uploadOpen} onClose={() => setUploadOpen(false)} onCreated={add} diplomas={structures} sessions={sessionOptions(structures)} existingMaterials={items} />
      )}
    </div>
  )
}

const sameId = (left, right) => left != null && right != null && String(left) === String(right)

export const InstructorScope = () => {
  const { user, profile } = useUser()
  const remote = useCollection(portalPaths.instructorScope)
  const [roster, setRoster] = useState(null)
  const scopes = Array.isArray(user?.academic_scopes) && user.academic_scopes.length
    ? user.academic_scopes
    : (user?.academic_scope ? [user.academic_scope] : [])

  const assigned = useMemo(() => {
    const diplomaMap = new Map()
    scopes.forEach((scope) => {
      const diplomaId = scope.diploma_node_id
      if (!diplomaId) return
      const key = String(diplomaId)
      if (!diplomaMap.has(key)) {
        diplomaMap.set(key, {
          id: key,
          name: scope.diploma || 'Diploma',
          groups: [],
        })
      }
      const entry = diplomaMap.get(key)
      if (scope.diploma) entry.name = scope.diploma
      if (scope.group_id && !entry.groups.some((group) => sameId(group.id, scope.group_id))) {
        entry.groups.push({ id: String(scope.group_id), name: scope.group || 'Group' })
      }
    })

    const structureById = new Map((remote.items || []).map((item) => [String(item.id), item]))

    if (!diplomaMap.size) {
      return (remote.items || []).map((item) => ({
        id: String(item.id),
        name: item.name || item.title || 'Diploma',
        groups: (item.groups || []).map((group) => ({ id: String(group.id), name: group.name || 'Group' })),
        courses: (item.course_nodes || []).map((course) => ({
          id: String(course.id),
          name: course.name || course.title || 'Course',
          sessions: course.session_nodes?.length || 0,
        })),
      }))
    }

    return [...diplomaMap.values()].map((diploma) => {
      const structure = structureById.get(diploma.id)
      const courses = (structure?.course_nodes || []).map((course) => ({
        id: String(course.id),
        name: course.name || course.title || 'Course',
        sessions: course.session_nodes?.length || 0,
      }))
      const groups = diploma.groups.length
        ? diploma.groups
        : (structure?.groups || []).map((group) => ({ id: String(group.id), name: group.name || 'Group' }))
      return {
        ...diploma,
        name: structure?.name || structure?.title || diploma.name,
        groups,
        courses,
      }
    })
  }, [remote.items, scopes])

  const diplomaCount = assigned.length
  const groupCount = assigned.reduce((sum, diploma) => sum + diploma.groups.length, 0)
  const courseCount = assigned.reduce((sum, diploma) => sum + diploma.courses.length, 0)

  const openRoster = async (group) => {
    setRoster({ group, loading: true, error: '', count: 0, students: [] })
    try {
      const data = await getGroupStudents(group.id)
      setRoster({
        group: { ...group, ...(data.group || {}) },
        loading: false,
        error: '',
        count: data.count,
        students: data.items,
      })
    } catch (failure) {
      setRoster({
        group,
        loading: false,
        error: failure?.message || 'Unable to load students for this group.',
        count: 0,
        students: [],
      })
    }
  }

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Active scope"
        title="Your Scope"
        description="Every diploma, group, and course assigned to you. Teaching actions stay inside this scope."
      />
      {remote.loading ? <StatGridSkeleton className="mb-6" /> : (
        <div className="mb-6 grid gap-4 sm:grid-cols-3">
          <StatCard icon={GraduationCap} label="Diplomas" value={String(diplomaCount)} hint={profile.diploma || 'Assigned diplomas'} />
          <StatCard icon={Users} label="Groups" value={String(groupCount)} hint={profile.group || 'Assigned groups'} tone="violet" />
          <StatCard icon={BookOpen} label="Courses" value={String(courseCount)} hint="Inside your diplomas" tone="blue" />
        </div>
      )}
      <Panel className="overflow-hidden">
        <SectionHeader title="Assigned teaching scope" subtitle="Each card is one assigned diploma, with its groups and courses." />
        {remote.loading && <ListSkeleton rows={4} />}
        {!remote.loading && !assigned.length && (
          <EmptyState icon={GraduationCap} title="No scope assigned" description="An Academic Administrator must assign you to a diploma and at least one group before teaching tools open." />
        )}
        {!!assigned.length && (
          <div className="grid gap-4 px-5 py-5 sm:px-6 xl:grid-cols-2">
            {assigned.map((diploma) => (
              <article key={diploma.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-[0_8px_24px_rgba(15,23,42,0.04)]">
                <div className="bg-ink-900 px-5 py-4 text-white">
                  <div className="flex items-center gap-3">
                    <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-white/10 text-amber-300"><GraduationCap size={18} /></span>
                    <div className="min-w-0">
                      <p className="text-[10px] font-bold uppercase tracking-[0.18em] text-amber-300">Diploma</p>
                      <h3 className="mt-1 truncate text-lg font-bold leading-tight">{diploma.name}</h3>
                    </div>
                  </div>
                  <div className="mt-4 grid grid-cols-2 gap-3 border-t border-white/10 pt-3">
                    <p className="text-[11px] font-semibold text-white/70"><span className="block text-[10px] font-bold uppercase tracking-wider text-white/45">Groups</span>{diploma.groups.length}</p>
                    <p className="text-[11px] font-semibold text-white/70"><span className="block text-[10px] font-bold uppercase tracking-wider text-white/45">Courses</span>{diploma.courses.length}</p>
                  </div>
                </div>
                <div className="grid gap-0 sm:grid-cols-2">
                  <section className="border-b border-slate-100 p-4 sm:border-b-0 sm:border-r">
                    <div className="mb-3 flex items-center gap-2">
                      <Users size={14} className="text-mint-500" />
                      <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Groups</p>
                    </div>
                    {diploma.groups.length ? (
                      <ul className="space-y-2">
                        {diploma.groups.map((group) => (
                          <li key={group.id} className="rounded-xl bg-slate-50 px-3 py-2.5">
                            <div className="flex items-start justify-between gap-2">
                              <div className="min-w-0">
                                <p className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Group</p>
                                <p className="mt-0.5 text-sm font-bold text-ink-950">{group.name}</p>
                              </div>
                              <button type="button" onClick={() => openRoster(group)} className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-white px-2.5 py-1.5 text-[10px] font-bold text-mint-500 shadow-sm ring-1 ring-slate-200 transition hover:bg-rose-50">
                                <Users size={12} /> Students
                              </button>
                            </div>
                          </li>
                        ))}
                      </ul>
                    ) : (
                      <p className="rounded-xl bg-slate-50 px-3 py-6 text-center text-xs text-slate-500">No group assigned</p>
                    )}
                  </section>
                  <section className="p-4">
                    <div className="mb-3 flex items-center gap-2">
                      <BookOpen size={14} className="text-mint-500" />
                      <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Courses</p>
                    </div>
                    {diploma.courses.length ? (
                      <ul className="space-y-2">
                        {diploma.courses.map((course) => (
                          <li key={course.id} className="flex items-center justify-between gap-3 rounded-xl bg-slate-50 px-3 py-2.5">
                            <div className="min-w-0">
                              <p className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Course</p>
                              <p className="mt-0.5 truncate text-sm font-bold text-ink-950">{course.name}</p>
                            </div>
                            <Pill tone="slate">{course.sessions} session{course.sessions === 1 ? '' : 's'}</Pill>
                          </li>
                        ))}
                      </ul>
                    ) : (
                      <p className="rounded-xl bg-slate-50 px-3 py-6 text-center text-xs text-slate-500">No courses yet</p>
                    )}
                  </section>
                </div>
              </article>
            ))}
          </div>
        )}
      </Panel>
      {roster && (
        <Modal title={roster.group?.name ? `${roster.group.name} · Students` : 'Group students'} onClose={() => setRoster(null)}>
          {roster.loading && <p className="text-sm text-slate-500">Loading students…</p>}
          {!roster.loading && roster.error && <p className="rounded-xl border border-rose-100 bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-700">{roster.error}</p>}
          {!roster.loading && !roster.error && (
            <div className="space-y-4">
              <p className="text-sm font-semibold text-slate-600">{roster.count} student{roster.count === 1 ? '' : 's'} in this group.</p>
              {!roster.students.length && <p className="rounded-xl bg-slate-50 px-3 py-6 text-center text-xs text-slate-500">No students assigned to this group yet.</p>}
              {!!roster.students.length && (
                <ul className="max-h-80 space-y-2 overflow-y-auto pr-1">
                  {roster.students.map((student) => (
                    <li key={student.id} className="flex items-center gap-3 rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5">
                      <UserAvatar profile={{ name: student.name, email: student.email, avatar: (student.name || student.email || 'S').split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase() }} className="h-9 w-9" rounded="rounded-xl" textClass="text-xs" />
                      <div className="min-w-0">
                        <p className="truncate text-sm font-bold text-ink-950">{student.name || 'Student'}</p>
                        {student.email && <p className="truncate text-[11px] font-semibold text-slate-400">{student.email}</p>}
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          )}
        </Modal>
      )}
    </div>
  )
}
