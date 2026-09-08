import { Check, ChevronDown, Shield } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useUser } from '../../context/UserContext'
import { assignedRoleIds, ROLES } from '../../context/roles'

export function RoleSwitcher() {
  const { user, activeRole, setActiveRole } = useUser()
  const [open, setOpen] = useState(false)
  const rootRef = useRef(null)
  const current = ROLES.find((role) => role.id === activeRole) || ROLES[0]
  const assignedRoleIdsForUser = assignedRoleIds(user)
  const availableRoles = ROLES.filter((role) => assignedRoleIdsForUser.includes(role.id))

  useEffect(() => {
    const handlePointerDown = (event) => {
      if (!rootRef.current?.contains(event.target)) setOpen(false)
    }

    document.addEventListener('pointerdown', handlePointerDown)
    return () => document.removeEventListener('pointerdown', handlePointerDown)
  }, [])

  return (
    <div ref={rootRef} className="relative">
      <button type="button" onClick={() => setOpen((value) => !value)} aria-haspopup="listbox" aria-expanded={open} className="flex max-w-52 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-xs font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-500">
        <Shield size={15} />
        <span className="hidden truncate sm:inline">{current.label}</span>
        <ChevronDown size={14} className={`shrink-0 transition ${open ? 'rotate-180' : ''}`} />
      </button>
      {open && (
        <ul role="listbox" className="absolute right-0 z-40 mt-2 w-64 overflow-hidden rounded-xl border border-slate-200 bg-white py-1">
          {(availableRoles.length ? availableRoles : [current]).map((role) => {
            const selected = role.id === current.id
            return (
              <li key={role.id}>
                <button type="button" role="option" aria-selected={selected} onClick={() => { setActiveRole(role.id); setOpen(false) }} className={`flex w-full items-center justify-between px-3.5 py-2.5 text-left text-xs font-bold transition ${selected ? 'bg-teal-50 text-teal-800' : 'text-slate-600 hover:bg-slate-50'}`}>
                  <span>{role.label}</span>
                  {selected && <Check size={14} />}
                </button>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}
