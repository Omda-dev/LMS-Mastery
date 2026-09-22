// Single source of truth for the Learning Material upload / replace-file
// whitelist (see the completed audit — this whitelist was previously
// duplicated independently in UploadMaterialForm.jsx and EditMaterialForm.jsx).
// Backend authority lives in StoreLearningMaterialRequest/UpdateLearningMaterialRequest
// — this module only governs the frontend's own pre-submit UX.

export const SUPPORTED_MATERIAL_FORMATS = [
  { label: 'PDF', extension: 'pdf' },
  { label: 'Word', extension: 'docx' },
  { label: 'PowerPoint', extension: 'pptx' },
  { label: 'Excel', extension: 'xlsx' },
  { label: 'Plain Text', extension: 'txt' },
  { label: 'Markdown', extension: 'md' },
]

export const SUPPORTED_MATERIAL_EXTENSIONS = SUPPORTED_MATERIAL_FORMATS.map((format) => format.extension)

const SUPPORTED_MATERIAL_EXTENSION_SET = new Set(SUPPORTED_MATERIAL_EXTENSIONS)

export const SUPPORTED_MATERIAL_ACCEPT = SUPPORTED_MATERIAL_EXTENSIONS.map((ext) => `.${ext}`).join(',')

export const UNSUPPORTED_MATERIAL_FORMAT_MESSAGE =
  'Unsupported file type. Allowed formats: PDF, DOCX, PPTX, XLSX, TXT, MD.'

/** Lower-cased extension of a filename, or '' when there isn't one — case-insensitive by construction. */
export function extensionOf(filename) {
  if (!filename || typeof filename !== 'string' || !filename.includes('.')) return ''
  return filename.split('.').pop().toLowerCase()
}

/** Accepts either a File object or a plain filename string. */
export function isSupportedMaterialFile(fileOrName) {
  const name = typeof fileOrName === 'string' ? fileOrName : fileOrName?.name
  return SUPPORTED_MATERIAL_EXTENSION_SET.has(extensionOf(name))
}

/**
 * Splits a raw folder file list into supported/skipped, mirroring the
 * existing folder-upload filter: hidden files (leading '.') are never
 * supported, everything else is judged purely by extension.
 */
export function partitionFolderFiles(files) {
  const list = Array.isArray(files) ? Array.from(files) : []
  const supported = []
  const skipped = []

  for (const file of list) {
    const name = file?.name || ''
    if (name.startsWith('.') || !isSupportedMaterialFile(name)) {
      skipped.push(file)
    } else {
      supported.push(file)
    }
  }

  return { supported, skipped }
}

/** Human-readable "N supported files selected • M unsupported files skipped" summary. */
export function describeFolderSelection(files) {
  const { supported, skipped } = partitionFolderFiles(files)
  const supportedCount = supported.length
  const skippedCount = skipped.length

  const parts = [`${supportedCount} supported file${supportedCount === 1 ? '' : 's'} selected`]
  if (skippedCount > 0) {
    parts.push(`${skippedCount} unsupported file${skippedCount === 1 ? '' : 's'} skipped`)
  }

  return {
    supported,
    skipped,
    supportedCount,
    skippedCount,
    summary: parts.join(' • '),
  }
}

/** Stable order so file 1 maps to session 1, file 2 to session 2, and so on. */
export function sortFolderFilesForSessions(files) {
  return [...(Array.isArray(files) ? files : [])].sort((left, right) => {
    const a = String(left?.webkitRelativePath || left?.name || '')
    const b = String(right?.webkitRelativePath || right?.name || '')
    return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' })
  })
}

export const folderSessionCountMismatchMessage = (fileCount, sessionCount) => (
  `The number of files must equal the number of sessions in this course. This course has ${sessionCount} session${sessionCount === 1 ? '' : 's'}, but the folder has ${fileCount} supported file${fileCount === 1 ? '' : 's'}.`
)
