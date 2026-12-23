@extends('emails.layouts.base', ['brandUrl' => config('app.frontend_url')])

@section('title', 'Your Nidlo sign-in code')

@section('content')
    <p style="margin: 0 0 24px 0; font-size: 16px; line-height: 1.6;">
        Enter this code to finish signing in to Nidlo. It expires in {{ $minutes }} minutes and can only be used once.
    </p>

    @include('emails.partials.code', ['code' => $code])

    <p style="margin: 24px 0 0 0; font-size: 14px; line-height: 1.6; color: #6b5f4a;">
        If you didn't try to sign in, you can ignore this email. Someone may have typed your address by mistake. No harm done.
    </p>
@endsection
