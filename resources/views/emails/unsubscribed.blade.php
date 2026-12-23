@extends('emails.layouts.base', ['brandUrl' => $frontendUrl])

@section('title', 'Unsubscribed from Nidlo emails')

@section('content')
    <h1 style="margin: 0 0 8px; font-family: 'Maven Pro', 'Open Sans', Helvetica, Arial, sans-serif; font-size: 28px; font-weight: 700; letter-spacing: -0.05em; color: #1a1612;">Unsubscribed</h1>
    <p style="margin: 0 0 24px; font-size: 16px; line-height: 1.6; color: #3a3128;">
        You won't receive email notifications from Nidlo anymore.
    </p>
    <p style="margin: 0 0 32px; font-size: 14px; color: #6b5f4a; line-height: 1.5;">
        In-app and push notifications are still on so you don't miss order updates or messages. Re-enable email any time from your settings.
    </p>

    @include('emails.partials.button', ['url' => $frontendUrl.'/notifications/preferences', 'label' => 'Manage preferences'])
@endsection
