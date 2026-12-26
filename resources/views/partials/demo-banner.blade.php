@if(\App\Support\DemoMode::enabled())
    <div role="note" style="background: #ffda6a; color: #1f1f1f; text-align: center; padding: 8px 16px; font-size: 0.95rem;">
        <strong>Demo store</strong> – sandbox payments only, no real orders. Data resets automatically.
        <a href="{{ config('demo.repository_url') }}" target="_blank" rel="noopener" style="color: #0a3622; font-weight: 600;">Source code on GitHub</a>
    </div>
@endif
