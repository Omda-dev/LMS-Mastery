import { Bell, BookOpen, Camera, Check, GraduationCap, Mail, MapPin, Phone, Save, ShieldCheck, UserRound, Users } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { getNotificationPreferences, updateNotificationPreferences } from '../api/portal'
import { COUNTRY_CODES } from '../auth/register/countryCodes.js'
import { digitsOnly } from '../auth/register/registrationValidation.js'
import { PageIntro, Panel, Pill, SectionHeader, UserAvatar } from '../components/ui'
import { useUser } from '../context/UserContext'
import { normalizeRoleId, ROLE_IDS } from '../context/roles'

const PROFILE_NAME_PATTERN = /^[A-Z][A-Za-z]*(?: [A-Z][A-Za-z]*)*$/
const LOCATIONS = ['Maadi', 'Nasr City']

const PROFILE_EDITORS = [ROLE_IDS.ACADEMIC_ADMINISTRATOR, ROLE_IDS.SYSTEM_ADMINISTRATOR]
const SCOPE_ROLES = [ROLE_IDS.STUDENT, ROLE_IDS.INSTRUCTOR]

export default function Profile({ onNavigate }) {
  const { profile, updateProfile, activeRole } = useUser()
  const roleId = normalizeRoleId(activeRole)
  const canEditProfile = PROFILE_EDITORS.includes(roleId)
  const showsAcademicScope = SCOPE_ROLES.includes(roleId)
  const isSystemAdmin = roleId === ROLE_IDS.SYSTEM_ADMINISTRATOR
  const showsContactFields = !isSystemAdmin
  const showsLocation = roleId !== ROLE_IDS.CONTENT_REVIEWER && !isSystemAdmin
  const photoRef = useRef(null)
  const [form, setForm] = useState({
    name: profile.name,
    email: profile.email,
    phone: digitsOnly(profile.phone),
    countryCode: profile.countryCode || '+20',
    location: profile.location || '',
    avatarUrl: profile.avatarUrl,
  })
  const [saved, setSaved] = useState(false)
  const [saving, setSaving] = useState(false)
  const [photoError, setPhotoError] = useState('')
  const [saveError, setSaveError] = useState('')
  const [prefs, setPrefs] = useState({ email: true, deadlines: true, live: true, weekly: true })
  const [prefsSaving, setPrefsSaving] = useState(false)
  const [prefsError, setPrefsError] = useState('')
  const update = (key, value) => setForm((current) => ({ ...current, [key]: value }))

  useEffect(() => {
    getNotificationPreferences()
      .then((payload) => setPrefs((current) => ({ ...current, ...(payload?.data || payload || {}) })))
      .catch((failure) => setPrefsError(failure.message || 'Unable to load notification preferences.'))
  }, [])

  const togglePreference = async (key) => {
    const next = { ...prefs, [key]: !prefs[key] }
    setPrefs(next)
    setPrefsSaving(true)
    setPrefsError('')
    try {
      await updateNotificationPreferences(next)
    } catch (failure) {
      setPrefs((current) => ({ ...current, [key]: !next[key] }))
      setPrefsError(failure.message || 'Unable to save notification preferences.')
    } finally {
      setPrefsSaving(false)
    }
  }

  const persist = async (patch = {}) => {
    const avatarOnly = Object.keys(patch).length === 1 && 'avatarUrl' in patch
    if (!canEditProfile && !avatarOnly) return
    const nextName = patch?.name ?? form.name
    if (canEditProfile && nextName && !PROFILE_NAME_PATTERN.test(nextName.trim())) {
      setSaveError('Name must use English letters only, with each word starting with a capital letter.')
      return
    }
    setSaving(true)
    setSaveError('')
    try {
      await updateProfile?.({
        name: form.name,
        avatarUrl: form.avatarUrl,
        ...(isSystemAdmin ? {} : {
          phone: form.phone,
          countryCode: form.countryCode,
          location: form.location,
        }),
        ...patch,
      })
      setSaved(true)
      window.setTimeout(() => setSaved(false), 2200)
    } catch (failure) {
      setSaveError(failure.message || 'Unable to save profile.')
    } finally {
      setSaving(false)
    }
  }

  const save = () => persist()

  const onPhoto = (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file) return
    if (!file.type.startsWith('image/')) {
      setPhotoError('Choose an image file.')
      return
    }
    if (file.size > 2 * 1024 * 1024) {
      setPhotoError('Image must be 2 MB or smaller.')
      return
    }
    const reader = new FileReader()
    reader.onload = () => {
      const avatarUrl = String(reader.result || '')
      setForm((current) => ({ ...current, avatarUrl }))
      persist({ avatarUrl })
      setPhotoError('')
    }
    reader.readAsDataURL(file)
  }

  return (
    <div className="animate-in">
      <PageIntro eyebrow={roleId === ROLE_IDS.ACADEMIC_ADMINISTRATOR ? undefined : 'Account and preferences'} title="My Profile" description="Manage your personal information, learning preferences, and notification settings." />
      {!canEditProfile && <p className="mb-4 flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs font-semibold text-slate-600"><ShieldCheck size={15} className="text-mint-500" />Profile details are managed by the academic and system administrators. You can still change your photo and notification preferences.</p>}
      {saved && <div className="fixed right-5 top-20 z-50 flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-3 text-xs font-bold text-white shadow-xl"><Check size={15} className="text-mint-400" />Changes saved</div>}
      {saveError && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{saveError}</p>}
      <div className="grid gap-6 xl:grid-cols-[300px_1fr]">
        <div className="space-y-6">
          <Panel className="overflow-hidden">
            <div className="h-24 bg-white" />
            <div className="px-5 pb-6 text-center">
              <div className="relative mx-auto -mt-10 w-20">
                <UserAvatar profile={profile} className="h-20 w-20" rounded="rounded-2xl border-4 border-white shadow-lg" textClass="text-xl" />
                <button type="button" onClick={() => photoRef.current?.click()} className="absolute -bottom-1 -right-1 grid h-7 w-7 place-items-center rounded-lg border-2 border-white bg-ink-900 text-white" aria-label="Add profile photo">
                  <Camera size={12} />
                </button>
                <input ref={photoRef} type="file" accept="image/*" className="hidden" onChange={onPhoto} />
              </div>
              <h2 className="mt-3 font-bold text-ink-950">{profile.name || 'Account'}</h2>
              <p className="mt-1 text-xs text-slate-500">{profile.email}</p>
              {showsContactFields && profile.phone && <p className="mt-1 text-xs text-slate-500">{profile.phone}</p>}
              <div className="mt-3"><Pill tone="mint">{profile.roleLabel}{profile.level ? ` · ${profile.level}` : ''}</Pill></div>
              {photoError && <p className="mt-2 text-[11px] font-semibold text-rose-600">{photoError}</p>}
            </div>
          </Panel>
          <Panel className="p-4">
            <div className="space-y-1">
              {[[UserRound, 'Personal information', null], ...(activeRole === 'student' ? [[BookOpen, 'Learning profile', 'learning-profile']] : []), [Bell, 'Notifications', 'notifications']].map(([Icon, label, page], index) => (
                <button key={label} type="button" onClick={() => page && onNavigate?.(page)} className={`flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-xs font-bold ${index === 0 ? 'bg-slate-100 text-slate-800' : 'text-slate-500 hover:bg-slate-50'}`}>
                  <Icon size={16} />{label}
                </button>
              ))}
            </div>
          </Panel>
        </div>
        <div className="space-y-6">
          <Panel>
            <SectionHeader title="Personal information" subtitle="Update your personal details and public profile" />
            <div className="grid gap-5 p-5 sm:grid-cols-2 sm:p-6">
              <Field icon={UserRound} label="Full name" value={form.name} onChange={(value) => update('name', value)} readOnly={!canEditProfile} />
              <Field icon={Mail} label="Email address" value={form.email} onChange={() => {}} type="email" readOnly />
              {showsContactFields && (
                <>
                  <label>
                    <span className="mb-2 block text-xs font-bold text-slate-600">Country code</span>
                    <select value={form.countryCode} disabled={!canEditProfile} onChange={(event) => update('countryCode', event.target.value)} className="h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-mint-400 disabled:bg-slate-50 disabled:text-slate-500">
                      {COUNTRY_CODES.map((country) => <option key={country.code} value={country.code}>{country.flag} {country.name} {country.code}</option>)}
                    </select>
                  </label>
                  <Field icon={Phone} label="Phone number" value={form.phone} onChange={(value) => update('phone', digitsOnly(value).slice(0, 12))} type="tel" readOnly={!canEditProfile} />
                </>
              )}
              {showsLocation && (
                <label>
                  <span className="mb-2 block text-xs font-bold text-slate-600">Location</span>
                  <div className="relative">
                    <MapPin size={16} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400" />
                    <select value={form.location} disabled={!canEditProfile} onChange={(event) => update('location', event.target.value)} className="h-11 w-full appearance-none rounded-xl border border-slate-200 bg-white pl-10 pr-3 text-sm outline-none focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5 disabled:bg-slate-50 disabled:text-slate-500">
                      <option value="">Select location</option>
                      {LOCATIONS.map((location) => <option key={location} value={location}>{location}</option>)}
                    </select>
                  </div>
                </label>
              )}
              {showsAcademicScope && (
                <>
                  <Field icon={GraduationCap} label="Diploma" value={profile.diploma || 'Not assigned yet'} onChange={() => {}} readOnly />
                  <Field icon={Users} label="Group" value={profile.group || 'Not assigned yet'} onChange={() => {}} readOnly />
                </>
              )}
              {canEditProfile && (
                <div className="flex justify-end sm:col-span-2">
                  <button type="button" disabled={saving} onClick={save} className="flex items-center gap-2 rounded-xl bg-ink-900 px-5 py-3 text-xs font-bold text-white hover:bg-ink-800 disabled:opacity-50"><Save size={15} />{saving ? 'Saving…' : 'Save changes'}</button>
                </div>
              )}
            </div>
          </Panel>
          <Panel>
            <SectionHeader title="Notification preferences" subtitle="Choose what you want to be notified about" />
            {prefsError && <p className="mx-5 mt-3 rounded-xl bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-700">{prefsError}</p>}
            <div className="divide-y divide-slate-100 px-5 pb-2 pt-3 sm:px-6">
              {[['email', 'Email notifications', 'Course announcements and account updates'], ['deadlines', 'Assignment reminders', 'Receive reminders before task deadlines'], ['live', 'Live session reminders', 'Get notified before live classes begin'], ['weekly', 'Weekly progress report', 'A weekly summary of your learning activity']].map(([key, title, desc]) => (
                <div key={key} className="flex items-center justify-between gap-4 py-4">
                  <div>
                    <p className="text-xs font-bold text-ink-950">{title}</p>
                    <p className="mt-1 text-[10px] text-slate-500">{desc}</p>
                  </div>
                  <button type="button" disabled={prefsSaving} onClick={() => togglePreference(key)} className={`relative h-6 w-11 shrink-0 rounded-full transition disabled:opacity-50 ${prefs[key] ? 'bg-mint-500' : 'bg-slate-200'}`}>
                    <span className={`absolute top-1 h-4 w-4 rounded-full bg-white shadow transition ${prefs[key] ? 'left-6' : 'left-1'}`} />
                  </button>
                </div>
              ))}
            </div>
          </Panel>
        </div>
      </div>
    </div>
  )
}

function Field({ icon: Icon, label, value, onChange, type = 'text', readOnly = false }) {
  return (
    <label>
      <span className="mb-2 block text-xs font-bold text-slate-600">{label}</span>
      <div className="relative">
        <Icon size={16} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400" />
        <input type={type} readOnly={readOnly} value={value} onChange={(event) => onChange(event.target.value)} className="h-11 w-full rounded-xl border border-slate-200 bg-white pl-10 pr-3 text-sm outline-none focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5 read-only:bg-slate-50" />
      </div>
    </label>
  )
}
