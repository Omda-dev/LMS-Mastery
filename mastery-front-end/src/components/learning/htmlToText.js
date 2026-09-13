// The assistant answers in HTML. Rendering that markup would mean trusting a
// model's output with the page, so the tags are removed and only the text is
// shown.
//
// Stripping with regexes is safe here precisely because the result is only ever
// rendered as text — React escapes it, and it is never fed back into the DOM as
// markup. Nothing depends on a browser, so this behaves the same everywhere and
// can be tested directly.

const LOOKS_LIKE_HTML = /<[a-z!/][\s\S]*>/i

// Content that is markup rather than prose, dropped with its text.
const NON_PROSE = /<(script|style|template)\b[^>]*>[\s\S]*?<\/\1\s*>/gi

// Tags that end a line of reading. Without these, "<p>a</p><p>b</p>" would read
// as "ab".
// `</li>` is deliberately absent: the opening `<li>` below already starts the
// line, and breaking on both would leave a blank line between every item.
const BLOCK_BREAKS = /<\s*(?:br|\/p|\/div|\/h[1-6]|\/tr|\/blockquote|\/pre)\s*\/?\s*>/gi

// A list item keeps a marker so a stripped list still reads as one.
const LIST_ITEM = /<\s*li\b[^>]*>/gi

const ANY_TAG = /<[^>]*>/g

const NAMED_ENTITIES = {
  amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', hellip: '…',
  mdash: '—', ndash: '–', rsquo: '’', lsquo: '‘', ldquo: '“', rdquo: '”',
}

// Entities are decoded after the tags are gone, so a "&lt;b&gt;" in the model's
// prose becomes visible text rather than turning into a tag.
const decodeEntities = (value) => value
  .replace(/&#x([0-9a-f]+);/gi, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
  .replace(/&#(\d+);/g, (_, dec) => String.fromCodePoint(Number(dec)))
  .replace(/&([a-z]+);/gi, (match, name) => NAMED_ENTITIES[name.toLowerCase()] ?? match)

export function htmlToText(value) {
  const raw = String(value ?? '')
  if (!raw || !LOOKS_LIKE_HTML.test(raw)) return raw

  const text = decodeEntities(
    raw
      .replace(NON_PROSE, '')
      .replace(BLOCK_BREAKS, '\n')
      .replace(LIST_ITEM, '\n• ')
      .replace(ANY_TAG, ''),
  )

  return text
    .split('\n')
    .map((line) => line.replace(/[ \t ]+/g, ' ').trim())
    .join('\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim()
}
