<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Redirecting to eSewa...</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; background-color: #f8f9fa; }
        .container { text-align: center; background: white; padding: 2rem; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        .spinner { border: 4px solid rgba(0,0,0,0.1); width: 40px; height: 40px; border-radius: 50%; border-left-color: #61b15a; animation: spin 1s linear infinite; margin: 0 auto 20px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        button { background-color: #61b15a; color: white; border: none; padding: 10px 20px; border-radius: 4px; cursor: pointer; margin-top: 15px; font-weight: bold; }
        button:hover { background-color: #4a9144; }
    </style>
</head>
<body>
    @php $demo = \App\Support\DemoMode::enabled(); @endphp
    <div class="container">
        @if($demo)
            @include('partials.demo-banner')
            <h2>Pay with the eSewa sandbox</h2>
            <p>No real money is involved. Log in on the next page with a test account:</p>
            @if(config('demo.esewa.id'))
                <p>
                    eSewa ID: <strong>{{ config('demo.esewa.id') }}</strong><br>
                    Password: <strong>{{ config('demo.esewa.password') }}</strong><br>
                    MPIN: <strong>{{ config('demo.esewa.mpin') }}</strong><br>
                    Token: <strong>{{ config('demo.esewa.token') }}</strong>
                </p>
            @endif
            <p><a href="{{ config('demo.esewa.docs_url') }}" target="_blank" rel="noopener">eSewa's official test credentials</a></p>
        @else
            <div class="spinner"></div>
            <h2>Redirecting to eSewa...</h2>
            <p>Please wait while we transfer you to the secure payment portal.</p>
        @endif
        
        <form id="esewa-form" action="{{ $formData['url'] }}" method="POST" @unless($demo) data-auto-submit @endunless>
            @foreach($formData as $key => $value)
                @if($key !== 'url')
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endif
            @endforeach
            <button type="submit" id="manual-btn" @unless($demo) style="display: none;" @endunless>{{ $demo ? 'Continue to eSewa sandbox' : 'Click here if not redirected' }}</button>
        </form>
    </div>

    <script src="{{ \App\Support\Asset::url('js/esewa-redirect.js') }}"></script>
</body>
</html>
