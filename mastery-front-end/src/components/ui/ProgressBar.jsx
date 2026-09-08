export function ProgressBar({ value, color = 'bg-mint-500', height = 'h-2' }) {
  return (
    <div className={`${height} overflow-hidden rounded-full bg-slate-100`}>
      <div className={`${height} rounded-full ${color} transition-all duration-700`} style={{ width: `${value}%` }} />
    </div>
  )
}
