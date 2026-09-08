import { useUser } from '../../context/UserContext'

export function Can({ permission, children }) {
  const { can } = useUser()
  if (!permission || !can(permission)) return null
  return children
}
