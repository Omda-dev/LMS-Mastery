// Tiny inline-SVG trend line. No chart library — matches ProgressBar's approach.
export function Sparkline({ values = [], color = 'stroke-emerald-500', width = 100, height = 28 }) {
  const nums = values.map(Number).filter((n) => Number.isFinite(n))
  if (nums.length < 2) return null

  const max = Math.max(...nums)
  const min = Math.min(...nums)
  const range = max - min || 1
  const step = width / (nums.length - 1)
  const y = (n) => height - ((n - min) / range) * (height - 4) - 2
  const points = nums.map((n, i) => `${(i * step).toFixed(1)},${y(n).toFixed(1)}`).join(' ')

  return (
    <svg viewBox={`0 0 ${width} ${height}`} className="h-7 w-full" preserveAspectRatio="none" aria-hidden="true">
      <polyline points={points} fill="none" className={color} strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
    </svg>
  )
}
