@extends('connect.layout')

@section('title', 'Allow access')

@section('content')
    @php($returnsTo = parse_url((string) $request->query('redirect_uri', $client->redirect_uris[0] ?? ''), PHP_URL_HOST))

    <h1>Allow {{ $client->name }} to use your Ledger Book?</h1>
    <p class="muted">You are logged in as {{ $user->email }}. After you decide, you go back to <strong>{{ $returnsTo }}</strong>.</p>

    <p>It will be able to:</p>
    <ul>
        <li>See your accounts, balances and entries</li>
        <li>Add and change entries, accounts and categories</li>
        <li>Move entries to the trash and archive accounts or categories, all of which can be restored</li>
    </ul>
    <p class="muted">Only allow this if you started connecting it yourself just now.</p>

    <div class="row">
        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state" value="{{ $request->query('state') }}">
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit">Cancel</button>
        </form>
        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="state" value="{{ $request->query('state') }}">
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="main">Allow</button>
        </form>
    </div>

    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="link">Use another account</button>
    </form>
@endsection
