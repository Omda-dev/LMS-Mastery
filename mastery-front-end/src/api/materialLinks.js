import { API_BASE_URL } from './axiosInstance'

// One download route serves staff and students; the endpoint decides who may
// have the file. Both the instructor's Session release screen and the student's
// session player link to it, so the URL is built in one place.
//
// A plain link rather than a fetch: the browser sends the session cookie itself,
// can ask for byte ranges, and a large PDF opens without being pulled into
// memory first. `inline` displays the file; without it the server sends
// Content-Disposition: attachment and the browser saves it.
export const materialFileUrl = (materialId, { inline = false } = {}) =>
  `${API_BASE_URL}/materials/${materialId}/download${inline ? '?inline=1' : ''}`

// Sanctum decides a request is a session request by looking at its Referer or
// Origin, so a material link must keep sending one. `noreferrer` strips it, the
// request falls through to token auth with no token, and the tab shows
// {"message":"Unauthenticated."} instead of the file. `noopener` alone gives
// the same protection against the opened tab reaching back through
// window.opener.
export const MATERIAL_LINK_REL = 'noopener'

// Same plain-link, session-cookie-auth approach as materialFileUrl() above —
// a student's submitted report file, downloaded by the student themselves or
// by the grading instructor/Academic Administrator (SubmissionReportController
// enforces which of those two applies).
export const submissionReportUrl = (submissionId) =>
  `${API_BASE_URL}/submissions/${submissionId}/report/download`

export const formatMaterialSize = (bytes) => {
  const size = Number(bytes)
  if (!Number.isFinite(size) || size <= 0) return ''
  const units = ['B', 'KB', 'MB', 'GB']
  const index = Math.min(Math.floor(Math.log(size) / Math.log(1024)), units.length - 1)
  return `${(size / 1024 ** index).toFixed(index === 0 ? 0 : 1)} ${units[index]}`
}
