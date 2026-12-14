@extends('emails.layouts.base', ['brandUrl' => $frontendUrl])

@section('title', 'Unsubscribe from Nidlo emails')

@section('content')
    <h1 style="margin: 0 0 8px; font-family: 'Maven Pro', 'Open Sans', Helvetica, Arial, sans-serif; font-size: 28px; font-weight: 700; letter-spacing: -0.05em; color: #1a1612;">Stop Nidlo emails?</h1>
    <p style="margin: 0 0 24px; font-size: 16px; line-height: 1.6; color: #3a3128;">
        You won't get email notifications from Nidlo any more. In-app and push notifications stay on.
    </p>

    <form method="POST" action="{{ $action }}" style="margin: 8px 0 16px;">
        <button type="submit" style="background-color: #1a1612; border: 0; border-radius: 12px; padding: 14px 24px; color: #fbf7f0; font-size: 16px; line-height: 20px; cursor: pointer;">Unsubscribe</button>
    </form>

    <p style="margin: 0; font-size: 14px; color: #6b5f4a; line-height: 1.5;">
        Changed your mind? Close this page and nothing changes. You can also choose per kind of message in your
        <a href="{{ $frontendUrl }}/notifications/preferences" style="color: #1a1612;">notification settings</a>.
    </p>
@endsection
