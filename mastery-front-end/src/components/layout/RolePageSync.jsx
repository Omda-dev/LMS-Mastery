import { useEffect, useRef } from 'react'
import { useUser } from '../../context/UserContext'
import { homePageForRole, isPageAllowed } from '../../context/roleNavigation'

export function RolePageSync({ activePage, onNavigate }) {
  const { activeRole, profile } = useUser()
  const onNavigateRef = useRef(onNavigate)
  onNavigateRef.current = onNavigate

  useEffect(() => {
    if (isPageAllowed(activeRole, activePage, profile)) return
    onNavigateRef.current(homePageForRole(activeRole))
  }, [activeRole, activePage, profile.diplomaId, profile.groupId])

  return null
}
