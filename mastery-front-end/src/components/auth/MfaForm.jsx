export function MfaForm({ mfa, code, formError, submitting, onCodeChange, onSubmit, onBack }) {
  return (
    <form className="login-form" onSubmit={onSubmit}>
      {formError && <div className="login-banner" role="alert">{formError}</div>}
      {mfa.demoMode && <div className="login-notice" role="status"><strong>Demo MFA code</strong><br />Use this code to continue:<br /><code style={{ display: 'inline-block', marginTop: 8, fontSize: 22, fontWeight: 800, letterSpacing: 6 }}>{mfa.demoCode}</code></div>}
      {mfa.setupRequired && <div className="login-notice" role="status"><strong>First-time MFA setup</strong><br />Add this secret to Google Authenticator or Microsoft Authenticator:<br /><code style={{ wordBreak: 'break-all' }}>{mfa.secret}</code></div>}
      <label className="login-field">
        <span>6-digit authentication code</span>
        <div className="login-input-wrap"><input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={(event) => onCodeChange(event.target.value.replace(/\D/g, '').slice(0, 6))} /></div>
      </label>
      <button className="login-submit" type="submit" disabled={submitting}>{submitting ? 'Verifying…' : 'Verify and sign in'}</button>
      <button type="button" className="login-toggle" style={{ position: 'static', width: '100%', marginTop: 12 }} onClick={onBack}>Back to password</button>
    </form>
  )
}
