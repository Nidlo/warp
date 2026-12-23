@extends('emails.layouts.base', ['brandUrl' => config('app.frontend_url'), 'brandLabel' => 'Nidlo Admin'])

@section('title', 'Your Nidlo admin login code')

@section('content')
    <p style="margin: 0 0 16px 0; font-size: 16px; line-height: 1.6;">
        Hi {{ $recipientName }},
    </p>
    <p style="margin: 0 0 24px 0; font-size: 16px; line-height: 1.6;">
        Enter this code to finish signing in to the Nidlo admin panel. It expires in {{ $ttlMinutes }} minutes and can only be used once.
    </p>

    @include('emails.partials.code', ['code' => $code])

    <p style="margin: 24px 0 0 0; font-size: 14px; line-height: 1.6; color: #6b5f4a;">
        If you didn't try to sign in, you can ignore this email. Someone may have typed your address by mistake. No harm done.
    </p>
@endsection
