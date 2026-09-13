import { createContext, useContext, useEffect, useState } from 'react'
import { getAccountProfile, updateProfileRequest } from '../api/auth'
import { hasPermission } from './permissions'
import { resolveRole, roleLabel } from './roles'

const UserContext = createContext(null)
const PENDING_KEY = 'mastery.pending_profile'

const readJson = (key) => {
  try {
    const parsed = JSON.parse(sessionStorage.getItem(key) || 'null')
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch {
    return {}
  }
}

export const savePendingProfile = (payload) => {
  sessionStorage.setItem(PENDING_KEY, JSON.stringify(payload))
}

const emptyProfile = {
  name: '',
  firstName: '',
  email: '',
  avatar: '',
  avatarUrl: '',
  track: '',
  diploma: '',
  level: '',
  cohort: '',
  group: '',
  phone: '',
  countryCode: '+20',
  location: '',
  bio: '',
}

export const profileFromUser = (user, activeRole) => {
  if (!user) {
    return { ...emptyProfile, roleId: activeRole, roleLabel: roleLabel(activeRole) }
  }

  const name = String(user.name || user.full_name || '').trim()
  const email = String(user.email || '').trim()
  const firstName = name.split(/\s+/).filter(Boolean)[0] || email.split('@')[0] || ''
  const initials = name
    ? name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase()
    : (email[0] || '').toUpperCase()
  const phone = String(user.phone || user.phone_number || user.full_number || '').trim()
  const scopes = Array.isArray(user.academic_scopes) ? user.academic_scopes : []
  const scope = user.academic_scope && typeof user.academic_scope === 'object' ? user.academic_scope : (scopes[0] || {})
  const diploma = String(scope.diploma || user.diploma || user.track || '').trim()
  const group = activeRole === 'instructor' && scopes.length > 1
    ? `${scopes.length} groups`
    : String(scope.group || user.group || user.cohort || '').trim()

  return {
    name: name || firstName,
    firstName,
    email,
    avatar: initials,
    avatarUrl: user.avatar_url || user.avatarUrl || '',
    track: diploma,
    diploma,
    diplomaId: scope.diploma_node_id || user.diploma_id || '',
    level: user.level || '',
    cohort: group,
    group,
    groupId: scope.group_id || user.group_id || '',
    academic_scopes: scopes,
    phone,
    countryCode: user.country_code || user.countryCode || '',
    location: user.location || '',
    bio: user.bio || '',
    roleId: activeRole,
    roleLabel: roleLabel(activeRole),
  }
}

export const UserProvider = ({ user, children }) => {
  const [activeRole, setActiveRole] = useState(() => resolveRole(user))
  const [serverProfile, setServerProfile] = useState(null)

  useEffect(() => {
    setActiveRole((current) => {
      const next = resolveRole({
        ...user,
        ...serverProfile,
        role: user?.role || serverProfile?.role,
        roles: (Array.isArray(user?.roles) && user.roles.length ? user.roles : null)
          || serverProfile?.roles
          || [],
      })
      return next === current ? current : next
    })
  }, [user, serverProfile])

  useEffect(() => {
    let cancelled = false
    const refreshProfile = () => getAccountProfile()
      .then((data) => {
        if (cancelled) return
        const source = data?.user || data?.profile || data
        setServerProfile(source && typeof source === 'object' && !Array.isArray(source) ? source : null)
      })
      .catch(() => {
        if (!cancelled) setServerProfile(null)
      })

    refreshProfile()
    window.addEventListener('focus', refreshProfile)
    window.addEventListener('mastery:profile-updated', refreshProfile)

    return () => {
      cancelled = true
      window.removeEventListener('focus', refreshProfile)
      window.removeEventListener('mastery:profile-updated', refreshProfile)
    }
  }, [user])

  useEffect(() => {
    if (!user?.email) return
    const pending = readJson(PENDING_KEY)
    if (!pending.email || String(pending.email).toLowerCase() !== String(user.email).toLowerCase()) return
    setServerProfile((current) => ({
      ...(current || {}),
      ...(pending.phone ? { phone: pending.phone, phone_number: pending.phone } : {}),
      ...(pending.location ? { location: pending.location } : {}),
    }))
    sessionStorage.removeItem(PENDING_KEY)
  }, [user])

  const mergedUser = serverProfile
    ? {
      ...user,
      ...serverProfile,
      email: user?.email || serverProfile.email,
      role: user?.role || serverProfile.role,
      roles: (Array.isArray(user?.roles) && user.roles.length ? user.roles : null)
        || serverProfile.roles
        || [],
      academic_scope: serverProfile.academic_scope || user?.academic_scope || null,
      academic_scopes: serverProfile.academic_scopes || user?.academic_scopes || [],
    }
    : user

  const updateProfile = async (patch) => {
    const saved = await updateProfileRequest({
      full_name: patch.name || mergedUser?.name,
      name: patch.name,
      phone: patch.phone,
      phone_number: patch.phoneNumber || patch.phone,
      country_code: patch.countryCode,
      location: patch.location,
      bio: patch.bio,
      avatar_url: patch.avatarUrl,
    })
    setServerProfile((current) => ({
      ...(current || {}),
      ...saved,
      name: patch.name || saved?.name || saved?.full_name,
      phone: patch.phone || saved?.phone || saved?.phone_number,
      country_code: patch.countryCode || saved?.country_code,
      location: patch.location ?? saved?.location,
      bio: patch.bio ?? saved?.bio,
      avatar_url: patch.avatarUrl || saved?.avatar_url,
      academic_scope: saved?.academic_scope ?? current?.academic_scope ?? mergedUser?.academic_scope,
      academic_scopes: saved?.academic_scopes ?? current?.academic_scopes ?? mergedUser?.academic_scopes ?? [],
    }))
    return saved
  }

  return (
    <UserContext.Provider value={{ user: mergedUser, activeRole, setActiveRole, updateProfile, permissions: user?.permissions || [] }}>
      {children}
    </UserContext.Provider>
  )
}

export const useUser = () => {
  const context = useContext(UserContext) || {}
  const { user = null, activeRole, setActiveRole, updateProfile, permissions = [] } = context
  const grants = permissions.length ? permissions : user?.permissions || []
  return {
    user,
    activeRole,
    setActiveRole,
    updateProfile,
    permissions: grants,
    can: (capability) => hasPermission(grants, capability, activeRole),
    profile: profileFromUser(user, activeRole),
  }
}
