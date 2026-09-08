export function UserAvatar({ profile, className = 'h-8 w-8', rounded = 'rounded-lg', textClass = 'text-[10px]' }) {
  if (profile?.avatarUrl) {
    return <img src={profile.avatarUrl} alt="" className={`${className} ${rounded} object-cover`} />
  }

  return (
    <div className={`grid ${className} place-items-center ${rounded} bg-gradient-to-br from-teal-400 to-cyan-600 ${textClass} font-bold text-white`}>
      {profile?.avatar || 'S'}
    </div>
  )
}
