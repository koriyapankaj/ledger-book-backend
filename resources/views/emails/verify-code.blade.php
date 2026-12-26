@extends('emails.layout')

@section('title', 'Verify your email')

@section('content')
<h1 style="margin:0 0 12px; font-size:20px; color:#111827;">Verify your email address</h1>
<p style="margin:0 0 24px; font-size:14px; line-height:22px; color:#4b5563;">
    @if(!empty($name))Hi {{ $name }},<br>@endif
    @if($isNewAddress)Use the code below to confirm this new email address for your account.@else Use the code below to finish setting up your account.@endif This code expires in
    <strong>{{ $ttlMinutes }} minutes</strong>.
</p>

<!-- Code -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
    <tr>
        <td align="center" style="padding:8px 0 24px;">
            <div style="display:inline-block; background-color:#f3f4f6; border:1px solid #e5e7eb; border-radius:10px; padding:16px 28px;">
                <span style="font-size:34px; font-weight:700; letter-spacing:10px; color:#111827; font-family:'Courier New',Courier,monospace;">{{ $code }}</span>
            </div>
        </td>
    </tr>
</table>

<p style="margin:0; font-size:13px; line-height:20px; color:#6b7280;">
    @if($isNewAddress)If you didn't ask for this,@else If you didn't create an account,@endif you can safely ignore this email.
</p>
@endsection
