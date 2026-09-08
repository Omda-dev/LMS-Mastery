import { BookOpen, Bot, FolderOpen, GraduationCap, Layers3, Upload } from 'lucide-react'
import { useState } from 'react'
import { portalPaths } from '../../api/portal'
import { UploadMaterialForm } from '../../components/forms/UploadMaterialForm'
import { DiplomaSessions } from '../../components/academic/DiplomaSessions'
import { EmptyState, ListSkeleton, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../../components/ui'
import { Can } from '../../components/auth'
import { CAPABILITY } from '../../context/permissions'
import { useCollection } from '../../hooks/useCollection'
import { sessionOptions } from '../../utils/academicOptions'

export const InstructorHome = ({ onNavigate }) => {
  const remote = useCollection(portalPaths.instructorMaterials)
  const items = remote.items
  // الرفع بيرجّع مصفوفة من الـ API، فلازم نفردها وإلا الصف يظهر من غير اسم.
  const add = (material) => remote.setItems((current) => [
    ...(Array.isArray(material) ? material : [material]),
    ...current,
  ])
  const structureRemote = useCollection(portalPaths.instructorScope)
  const structures = structureRemote.items
  const [uploadOpen, setUploadOpen] = useState(false)
  const indexed = items.filter((item) => String(item.status || '').toLowerCase() === 'indexed').length
  const processing = items.filter((item) => String(item.status || '').toLowerCase() === 'processing').length

  const allLoading = remote.loading || structureRemote.loading
  
  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Instructor"
        title="Instructor workspace"
        description="Manage assigned learning materials and verify what students can retrieve through Mastery AI."
        action={<Can permission={CAPABILITY.MATERIAL_UPLOAD}><button type="button" onClick={() => setUploadOpen(true)} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Upload material</button></Can>}
      />
      {allLoading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={BookOpen} label="Assigned courses" value={String(items.length ? new Set(items.map((item) => item.course || item.diploma)).size : 0)} hint="From your scope" />
        <StatCard icon={FolderOpen} label="Learning materials" value={String(items.length)} hint={`${indexed} indexed · ${processing} processing`} tone="violet" />
        <StatCard icon={GraduationCap} label="Student scope" value="—" hint="From server" tone="blue" />
        <StatCard icon={Bot} label="AI ready" value={items.length ? `${Math.round((indexed / items.length) * 100)}%` : '—'} hint="Indexed coverage" tone="amber" />
      </div>}
      <div className="grid gap-4 lg:grid-cols-2">
        <Panel>
          <SectionHeader title="Material processing" subtitle="Uploading a file does not expose it until indexing completes." action={<button type="button" onClick={() => onNavigate('instructor-materials')} className="text-xs font-bold text-teal-700">View all</button>} />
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
                  <Pill tone={String(item.status).toLowerCase() === 'indexed' ? 'mint' : 'amber'}>{item.status || 'Pending'}</Pill>
                </div>
              ))}
            </div>
          )}
        </Panel>
        <Panel className="p-6">
          <h3 className="font-bold text-ink-950">AI retrieval readiness</h3>
          <p className="mt-2 text-sm text-slate-500">Only Indexed materials become retrievable by the student Diploma Assistant. Processing stays hidden from student AI scope.</p>
        </Panel>
      </div>
      <UploadMaterialForm open={uploadOpen} onClose={() => setUploadOpen(false)} onCreated={add} diplomas={structures} sessions={sessionOptions(structures)} />
    </div>
  )
}

export const InstructorScope = () => {
  const remote = useCollection(portalPaths.instructorScope)
  const materialsRemote = useCollection(portalPaths.instructorMaterials)
  const items = remote.items
  const indexedMaterials = materialsRemote.items.filter((item) => String(item.status || '').toLowerCase() === 'indexed').length
  const update = (item) => remote.setItems((current) => current.map((entry) => entry.id === item.id ? item : entry))
  const remove = (id) => remote.setItems((current) => current.filter((entry) => entry.id !== id))

  const allLoading = remote.loading || materialsRemote.loading

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Instructor"
        title="My teaching scope"
        description="Your actions are enforced against your assigned academic scope. Diplomas and groups are created by the Academic Administrator."
      />
      {allLoading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={GraduationCap} label="Assigned diplomas" value={String(items.filter((item) => item.type === 'diploma' || item.kind === 'diploma' || item.session_list).length || items.length)} hint="Server-enforced" />
        <StatCard icon={BookOpen} label="Assigned courses" value={String(items.filter((item) => item.type === 'course' || item.kind === 'course').length || items.length)} hint="Your courses" tone="violet" />
        <StatCard icon={Layers3} label="Sessions" value={String(items.reduce((sum, item) => sum + (item.session_list?.length || Number(item.sessions) || 0), 0))} hint="From assigned structure" tone="blue" />
        <StatCard icon={FolderOpen} label="Indexed materials" value={String(indexedMaterials)} hint="Available to students" tone="amber" />
      </div>}
      <Panel>
        <SectionHeader title="Assigned structure" subtitle="Diploma and the sessions that will be taught." />
        {remote.loading && <ListSkeleton rows={4} />}
        {!remote.loading && !items.length && <EmptyState icon={Layers3} title="No scope assigned" description="An Academic Administrator must create the diploma and group, then assign them to you." />}
        {!!items.length && (
          <div className="space-y-3 px-5 py-5 sm:px-6">
            {items.map((item) => <DiplomaSessions key={item.id || item.name} item={item} onChanged={update} onDeleted={remove} />)}
          </div>
        )}
      </Panel>
    </div>
  )
}
