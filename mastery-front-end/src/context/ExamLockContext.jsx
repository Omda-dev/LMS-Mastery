import { createContext, useContext } from 'react'

/**
 * Anti-cheat lock mode V1's navigation bridge (audit sections 18/19).
 * App.jsx owns the single navigation chokepoint (handleNavigate/onPopState/
 * handleLogout) but only ExamPlayer.jsx knows whether an attempt is
 * actually locked and how to record a navigation_attempt violation for it.
 * `setExamLock(active, onNavigationAttempt)` is how ExamPlayer reports that
 * state up; App.jsx reads it through a ref (not React state) so a blocked
 * navigation can be decided synchronously, with no re-render dependency and
 * no stale closure. Deliberately NOT a global `window` variable or a DOM
 * CustomEvent — this keeps the wiring inside React's own data flow.
 *
 * Modal-stacking bug fix: `isExamLocked()` and `reportExamNavigationAttempt()`
 * expose that SAME ref-backed state for a read-only query, so any other
 * layout-level trigger (PortalLayout's logout button, today) can intercept
 * itself BEFORE opening its own UI — rather than opening it and only being
 * stopped afterward, which is what let ExamPlayer's own gate/warning modal
 * and the generic logout confirmation modal render stacked on top of each
 * other. This is still the one source of truth (App.jsx's examLockRef) —
 * nothing here duplicates it or re-implements the violation POST.
 */
export const ExamLockContext = createContext(null)

const noop = () => {}
const alwaysUnlocked = () => false

export function useExamLock() {
  return useContext(ExamLockContext) || {
    setExamLock: noop,
    // No provider mounted (shouldn't happen outside a unit test) fails
    // open toward normal behavior — never silently and permanently blocks
    // logout/navigation.
    isExamLocked: alwaysUnlocked,
    reportExamNavigationAttempt: noop,
  }
}
