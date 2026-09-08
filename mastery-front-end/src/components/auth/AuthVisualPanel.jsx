const DEFAULT_STEPS = [
  'Sign in securely',
  'Access your scope',
  'Learn from materials',
  'Ask Mastery AI',
]

export function AuthVisualPanel({ title, description, badge, steps = DEFAULT_STEPS }) {
  return (
    <section className="auth-visual" aria-label="About AMIT Mastery">
      <div className="auth-orbit auth-orbit-large" />
      <div className="auth-orbit auth-orbit-small" />
      <header className="auth-visual-brand">
        <span className="auth-visual-mark" aria-hidden="true">A</span>
        <span><strong>AMIT Mastery</strong><small>Learning intelligence platform</small></span>
      </header>
      <div className="auth-visual-copy">
        {badge && <p className="auth-visual-badge"><span />{badge}</p>}
        <h1>{title}</h1>
        <p>{description}</p>
        <ol className="auth-visual-steps">
          {steps.map((step, index) => <li key={step}><span>{String(index + 1).padStart(2, '0')}</span><strong>{step}</strong></li>)}
        </ol>
      </div>
    </section>
  )
}
