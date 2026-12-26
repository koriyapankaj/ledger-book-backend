@extends('connect.layout')

@section('title', 'Log in')

@section('content')
    @auth('web')
        <h1>You are logged in</h1>
        <p>Signed in as {{ auth('web')->user()->email }}. Go back to your AI app and choose Connect.</p>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">Log out</button>
        </form>
    @else
        <h1>Log in to connect</h1>
        <p class="muted">An app wants to use your Ledger Book. Log in first, then you decide whether to allow it.</p>

        @error('email')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror

        <form method="POST" action="{{ route('login') }}">
            @csrf
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
            <button type="submit" class="main">Log in</button>
        </form>

        @if ($googleClientId)
            <p class="or muted">or</p>
            <div id="google"></div>
            <form method="POST" action="{{ route('login.google') }}" id="google-form" hidden>
                @csrf
                <input type="hidden" name="id_token">
            </form>
            <script>
                function showGoogleButton() {
                    google.accounts.id.initialize({
                        client_id: @json($googleClientId),
                        callback: function (response) {
                            const form = document.getElementById('google-form');
                            form.elements.id_token.value = response.credential;
                            form.submit();
                        },
                    });
                    google.accounts.id.renderButton(document.getElementById('google'), { theme: 'outline', size: 'large', width: 320 });
                }
            </script>
            <script src="https://accounts.google.com/gsi/client" onload="showGoogleButton()" async></script>
        @endif
    @endauth
@endsection
