@extends('emails.layout')

@section('title', $heading)

@section('content')
<h1 style="margin:0 0 12px; font-size:20px; color:#111827;">{{ $heading }}</h1>
<p style="margin:0 0 24px; font-size:14px; line-height:22px; color:#4b5563;">
    @if(!empty($name))Hi {{ $name }},<br>@endif
    {{ $text }}
</p>
@if($url)
<p style="margin:0 0 24px; text-align:center;">
    <a href="{{ $url }}" style="display:inline-block; background-color:#4f46e5; color:#ffffff; font-size:14px; font-weight:600; text-decoration:none; border-radius:8px; padding:12px 24px;">{{ $button }}</a>
</p>
<p style="margin:0; font-size:12px; line-height:18px; color:#6b7280; word-break:break-all;">
    If the button does not work, open this address: {{ $url }}
</p>
@endif
@endsection
