import { describe, expect, it } from 'vitest'
import {
  SUPPORTED_MATERIAL_ACCEPT,
  SUPPORTED_MATERIAL_EXTENSIONS,
  describeFolderSelection,
  extensionOf,
  folderSessionCountMismatchMessage,
  isSupportedMaterialFile,
  partitionFolderFiles,
  sortFolderFilesForSessions,
} from './materialFormats'

const asFile = (name) => ({ name })

describe('SUPPORTED_MATERIAL_EXTENSIONS — exact six-item whitelist', () => {
  it('contains exactly pdf, docx, pptx, xlsx, txt, md — no extras', () => {
    expect(SUPPORTED_MATERIAL_EXTENSIONS).toEqual(['pdf', 'docx', 'pptx', 'xlsx', 'txt', 'md'])
  })

  it('builds a matching accept string', () => {
    expect(SUPPORTED_MATERIAL_ACCEPT).toBe('.pdf,.docx,.pptx,.xlsx,.txt,.md')
  })
})

describe('isSupportedMaterialFile — accepted formats', () => {
  it.each([
    ['lesson.pdf'],
    ['lesson.docx'],
    ['lesson.pptx'],
    ['lesson.xlsx'],
    ['lesson.txt'],
    ['lesson.md'],
  ])('accepts %s', (name) => {
    expect(isSupportedMaterialFile(name)).toBe(true)
    expect(isSupportedMaterialFile(asFile(name))).toBe(true)
  })
})

describe('isSupportedMaterialFile — rejected formats', () => {
  it.each([
    ['lesson.ipynb'],
    ['lesson.csv'],
    ['lesson.doc'],
    ['lesson.ppt'],
    ['lesson.xls'],
    ['lesson.json'],
    ['lesson.zip'],
    ['lesson'],
    [''],
  ])('rejects %s', (name) => {
    expect(isSupportedMaterialFile(name)).toBe(false)
  })
})

describe('extensionOf / isSupportedMaterialFile — case insensitivity', () => {
  it('treats uppercase and mixed-case extensions the same as lowercase', () => {
    expect(extensionOf('Lesson.PDF')).toBe('pdf')
    expect(isSupportedMaterialFile('Lesson.PDF')).toBe(true)
    expect(isSupportedMaterialFile('Lesson.DoCx')).toBe(true)
    expect(isSupportedMaterialFile('Lesson.IPYNB')).toBe(false)
  })
})

describe('partitionFolderFiles / describeFolderSelection', () => {
  it('splits a mixed folder list into supported and skipped, preserving order', () => {
    const files = [asFile('a.pdf'), asFile('b.ipynb'), asFile('c.docx'), asFile('d.csv'), asFile('e.xlsx')]
    const { supported, skipped } = partitionFolderFiles(files)
    expect(supported.map((f) => f.name)).toEqual(['a.pdf', 'c.docx', 'e.xlsx'])
    expect(skipped.map((f) => f.name)).toEqual(['b.ipynb', 'd.csv'])
  })

  it('excludes hidden files even when their extension would otherwise match', () => {
    const { supported, skipped } = partitionFolderFiles([asFile('.hidden.pdf'), asFile('visible.pdf')])
    expect(supported.map((f) => f.name)).toEqual(['visible.pdf'])
    expect(skipped.map((f) => f.name)).toEqual(['.hidden.pdf'])
  })

  it('produces the exact "N supported • M skipped" summary copy', () => {
    const files = [asFile('a.pdf'), asFile('b.docx'), asFile('c.ipynb')]
    const result = describeFolderSelection(files)
    expect(result.supportedCount).toBe(2)
    expect(result.skippedCount).toBe(1)
    expect(result.summary).toBe('2 supported files selected • 1 unsupported file skipped')
  })

  it('omits the skipped clause entirely when nothing was skipped', () => {
    const result = describeFolderSelection([asFile('a.pdf'), asFile('b.docx')])
    expect(result.summary).toBe('2 supported files selected')
  })

  it('handles an empty/missing list as zero supported, zero skipped', () => {
    expect(describeFolderSelection([]).summary).toBe('0 supported files selected')
    expect(describeFolderSelection(null).summary).toBe('0 supported files selected')
  })
})

describe('sortFolderFilesForSessions', () => {
  it('orders files numerically so they line up with session 1, 2, 3', () => {
    const files = [
      { name: 'session10.pdf', webkitRelativePath: 'Module/Session 10/session10.pdf' },
      { name: 'session2.pdf', webkitRelativePath: 'Module/Session 2/session2.pdf' },
      { name: 'session1.pdf', webkitRelativePath: 'Module/Session 1/session1.pdf' },
    ]
    expect(sortFolderFilesForSessions(files).map((file) => file.name)).toEqual([
      'session1.pdf',
      'session2.pdf',
      'session10.pdf',
    ])
  })
})

describe('folderSessionCountMismatchMessage', () => {
  it('states both counts so the uploader can fix the folder', () => {
    expect(folderSessionCountMismatchMessage(5, 3)).toBe(
      'The number of files must equal the number of sessions in this course. This course has 3 sessions, but the folder has 5 supported files.',
    )
  })
})
