import { BookOpen, FolderOpen, Layers3, Upload } from 'lucide-react'
import { useState } from 'react'
import { portalPaths } from '../api/portal'
import { Can } from '../components/auth'
import { UploadCsvForm } from '../components/forms/UploadCsvForm'
import { UploadMaterialForm } from '../components/forms/UploadMaterialForm'
import { MaterialLibrary } from '../components/materials'
import { PageIntro, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { useCollection } from '../hooks/useCollection'
import { sessionOptions } from '../utils/academicOptions'

const copyForRole = {
  instructor: {
    eyebrow: 'Instructor',
    title: 'Learning materials',
    description: 'Upload safely and edit material details. Academic Administrators and Content Reviewers approve or delete files.',
  },
  academic_administrator: {
    title: 'Learning materials',
    description: 'Approve or delete learning materials. Only Academic Administrators and Content Reviewers can do this.',
  },
  system_administrator: {
    eyebrow: 'System administrator',
    title: 'Learning materials',
    description: 'View platform materials. Approve and delete actions are limited to Academic Administrators and Content Reviewers.',
  },
}

export default function MaterialManagement() {
  const { activeRole, can } = useUser()
  const path = activeRole === 'instructor' ? portalPaths.instructorMaterials : portalPaths.materials
  const remote = useCollection(path)
  const structureRemote = useCollection(activeRole === 'instructor' ? portalPaths.instructorScope : portalPaths.academicStructure)
  const structures = structureRemote.items
  const [uploadOpen, setUploadOpen] = useState(false)
  const [csvOpen, setCsvOpen] = useState(false)
  const content = copyForRole[activeRole] || copyForRole.instructor
  const indexed = remote.items.filter((item) => String(item.status).toLowerCase() === 'indexed').length
  const awaitingApproval = remote.items.filter((item) => ['processing', 'pending', 'in_review', ''].includes(String(item.status || '').toLowerCase())).length
  const pendingDeletion = remote.items.filter((item) => item.deletion_status === 'requested').length

  // Both single-file and folder uploads come back from the API as an array, so it
  // has to be flattened — otherwise the row is stored as an array and renders with
  // no name.
  const addMaterial = (material) => remote.setItems((items) => [
    ...(Array.isArray(material) ? material : [material]),
    ...items,
  ])
  const updateMaterial = (material) => remote.setItems((items) => items.map((item) => item.id === material.id ? material : item))
  const removeMaterial = (id) => remote.setItems((items) => items.filter((item) => item.id !== id))
  // Bulk delete: removes every deleted id from local state in one pass — no
  // refetch needed since the backend already confirmed success for exactly
  // these ids (LearningMaterialController::bulkDestroy()'s all-or-nothing
  // transaction). Kept separate from removeMaterial() above so single delete
  // is untouched.
  const removeMaterials = (ids) => {
    const idSet = new Set(ids)
    remote.setItems((items) => items.filter((item) => !idSet.has(item.id)))
  }

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow={content.eyebrow}
        title={content.title}
        description={content.description}
        action={(
          <div className="flex flex-wrap gap-2">
            {(activeRole === 'academic_administrator' || activeRole === 'instructor' || can(CAPABILITY.MATERIAL_UPLOAD)) && (
              <button type="button" onClick={() => setUploadOpen(true)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Upload size={14} /> Upload material</button>
            )}
            {activeRole === 'academic_administrator' && (
              <Can permission={CAPABILITY.USER_IMPORT}>
                <button type="button" onClick={() => setCsvOpen(true)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Upload CSV</button>
              </Can>
            )}
          </div>
        )}
      />
      {remote.loading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={FolderOpen} label="Total materials" value={remote.loading ? '…' : String(remote.items.length)} hint="Stored on the server" />
        <StatCard icon={BookOpen} label="Indexed" value={String(indexed)} hint="Ready for retrieval" tone="violet" />
        <StatCard icon={Upload} label="Awaiting approval" value={String(awaitingApproval)} hint="Needs academic review" tone="amber" />
        <StatCard icon={Layers3} label="Deletion requests" value={String(pendingDeletion)} hint="Awaiting admin decision" tone="blue" />
      </div>}
      <MaterialLibrary items={remote.items} loading={remote.loading} diplomas={structures} sessions={sessionOptions(structures)} onUpdated={updateMaterial} onRemoved={removeMaterial} onBulkRemoved={removeMaterials} />
      <UploadMaterialForm open={uploadOpen} onClose={() => setUploadOpen(false)} onCreated={addMaterial} diplomas={structures} sessions={sessionOptions(structures)} />
      <UploadCsvForm open={csvOpen} onClose={() => setCsvOpen(false)} />
    </div>
  )
}
