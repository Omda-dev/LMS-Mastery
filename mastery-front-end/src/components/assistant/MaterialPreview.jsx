import { Download, ExternalLink, FileWarning, Loader2 } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Modal } from '../ui'
import { fetchChatMaterial, materialDownloadUrl, materialExtension, materialInlineUrl } from '../../api/chat'

const INLINE_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg']

const TEXT_EXTENSIONS = ['txt', 'md', 'csv', 'json', 'py', 'sql', 'yml', 'yaml', 'log']

// Notebook cells store their source either as an array of lines or as one string.
const joinSource = (source) => (Array.isArray(source) ? source.join('') : String(source || ''))

const outputText = (output) => {
  if (output.text) return joinSource(output.text)
  if (output.data?.['text/plain']) return joinSource(output.data['text/plain'])
  if (output.ename) return `${output.ename}: ${output.evalue}`
  return ''
}

function NotebookCell({ cell }) {
  const source = joinSource(cell.source)
  if (!source.trim() && !cell.outputs?.length) return null

  if (cell.cell_type === 'markdown') {
    return (
      <div dir="auto" className="whitespace-pre-wrap px-4 py-3 text-sm leading-relaxed text-slate-700">
        {source}
      </div>
    )
  }

  const images = (cell.outputs || [])
    .map((output) => output.data?.['image/png'])
    .filter(Boolean)
  const texts = (cell.outputs || []).map(outputText).filter((text) => text.trim())

  return (
    <div className="border-b border-slate-100 last:border-b-0">
      <pre dir="ltr" className="overflow-x-auto bg-slate-50 px-4 py-3 text-left font-mono text-xs leading-relaxed text-slate-800">
        {source}
      </pre>
      {texts.map((text, index) => (
        <pre
          key={`t${index}`}
          dir="ltr"
          className="overflow-x-auto border-t border-slate-100 px-4 py-2 text-left font-mono text-xs leading-relaxed text-slate-500"
        >
          {text}
        </pre>
      ))}
      {images.map((data, index) => (
        <img
          key={`i${index}`}
          src={`data:image/png;base64,${joinSource(data).replace(/\s/g, '')}`}
          alt=""
          className="max-w-full border-t border-slate-100 p-4"
        />
      ))}
    </div>
  )
}

function Unsupported({ extension, href, filename }) {
  return (
    <div className="grid place-items-center gap-3 py-14 text-center">
      <FileWarning size={28} className="text-slate-300" />
      <p className="text-sm text-slate-500">
        {extension ? `${extension.toUpperCase()} files ` : 'This file type '}
        cannot be displayed in the browser.
      </p>
      <a
        href={href}
        download={filename || ''}
        className="flex items-center gap-1.5 rounded-lg bg-ink-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-ink-950"
      >
        <Download size={13} />
        Download file
      </a>
    </div>
  )
}

export function MaterialPreview({ source, onClose }) {
  const [state, setState] = useState({ status: 'loading' })

  useEffect(() => {
    let cancelled = false
    let objectUrl = ''
    const extension = materialExtension(source)

    fetchChatMaterial(source)
      .then(async ({ blob }) => {
        if (cancelled) return

        // PDFs and images used to open straight from the backend URL, and the
        // browser treated the iframe navigation as a download and cancelled it —
        // leaving the frame blank and nothing downloaded. Fetching the bytes with
        // the same request the other types already use, and rendering from a local
        // blob, means there is no navigation to cancel.
        if (INLINE_EXTENSIONS.includes(extension)) {
          objectUrl = URL.createObjectURL(blob)
          setState({
            status: 'ready',
            kind: extension === 'pdf' ? 'pdf' : 'image',
            blob,
            extension,
            url: objectUrl,
          })
          return
        }

        if (extension === 'ipynb') {
          try {
            const notebook = JSON.parse(await blob.text())
            setState({ status: 'ready', kind: 'notebook', blob, extension, cells: notebook.cells || [] })
          } catch {
            setState({ status: 'ready', kind: 'text', blob, extension, text: await blob.text() })
          }
          return
        }

        if (TEXT_EXTENSIONS.includes(extension)) {
          setState({ status: 'ready', kind: 'text', blob, extension, text: await blob.text() })
          return
        }

        setState({ status: 'ready', kind: 'unsupported', blob, extension })
      })
      .catch((error) => {
        if (!cancelled) setState({ status: 'error', message: error.message || 'This file could not be opened.' })
      })

    return () => {
      cancelled = true
      if (objectUrl) URL.revokeObjectURL(objectUrl)
    }
  }, [source])

  const actionClass = 'flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-500 transition hover:border-mint-400 hover:text-mint-500'

  return (
    <Modal title={source.title || 'Material'} onClose={onClose} maxWidth="max-w-5xl">
      {state.status === 'loading' && (
        <div className="grid place-items-center gap-3 py-16 text-slate-400">
          <Loader2 size={22} className="animate-spin" />
          <p className="text-xs">Opening file…</p>
        </div>
      )}

      {state.status === 'error' && (
        <div className="grid place-items-center gap-2 py-16 text-center">
          <FileWarning size={26} className="text-rose-300" />
          <p className="text-sm text-slate-600">{state.message}</p>
        </div>
      )}

      {state.status === 'ready' && (
        <div className="flex flex-col gap-3">
          <div className="flex justify-end gap-2">
            <a href={materialInlineUrl(source)} target="_blank" rel="noopener" className={actionClass}>
              <ExternalLink size={13} />
              New tab
            </a>
            <a href={materialDownloadUrl(source)} download={source.title || ''} className={actionClass}>
              <Download size={13} />
              Download
            </a>
          </div>

          {state.kind === 'pdf' && (
            <iframe
              src={state.url}
              title={source.title || 'PDF'}
              className="h-[72vh] w-full rounded-xl border border-slate-200"
            />
          )}

          {state.kind === 'image' && (
            <img src={state.url} alt={source.title || ''} className="mx-auto max-h-[72vh] rounded-xl border border-slate-200" />
          )}

          {state.kind === 'notebook' && (
            <div className="max-h-[72vh] overflow-y-auto rounded-xl border border-slate-200">
              {state.cells.length
                ? state.cells.map((cell, index) => <NotebookCell key={index} cell={cell} />)
                : <p className="p-6 text-center text-sm text-slate-400">This notebook is empty.</p>}
            </div>
          )}

          {state.kind === 'text' && (
            <pre dir="auto" className="max-h-[72vh] overflow-auto rounded-xl border border-slate-200 bg-slate-50 p-4 text-left font-mono text-xs leading-relaxed text-slate-700">
              {state.text}
            </pre>
          )}

          {state.kind === 'unsupported' && (
            <Unsupported
              extension={state.extension}
              href={materialDownloadUrl(source)}
              filename={source.title}
            />
          )}
        </div>
      )}
    </Modal>
  )
}
