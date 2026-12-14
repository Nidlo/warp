@extends('emails.layouts.base', ['brandUrl' => $frontendUrl])

@section('title', $title)

@section('header-aside', 'Where every stitch begins')

@section('content')
    <h1 style="margin: 0 0 16px; font-size: 22px; line-height: 1.25; letter-spacing: -0.04em; color: #1a1612; font-weight: 600;">
        {{ $title }}
    </h1>
    <p style="margin: 0 0 24px; font-size: 16px; line-height: 1.6; color: #3a3128;">
        {{ $body }}
    </p>

    @if (! empty($actionUrl))
        @include('emails.partials.button', ['url' => $actionUrl, 'label' => $actionLabel ?? 'Open Nidlo'])

        <p style="margin: 16px 0 0; font-size: 12px; color: #6b5f4a; word-break: break-all;">
            Or paste this link into your browser:<br>
            <a href="{{ $actionUrl }}" style="color: #6b5f4a;">{{ $actionUrl }}</a>
        </p>
    @endif
@endsection

@section('footer')
    <p style="margin: 0 0 8px;">
        You received this because email notifications are turned on for {{ $type->label() }} on your Nidlo account ({{ $recipient->email }}).
    </p>
    <p style="margin: 0;">
        <a href="{{ $frontendUrl }}/settings/notifications" style="color: #6b5f4a; text-decoration: underline;">Manage notification preferences</a>
        &nbsp;·&nbsp;
        <a href="{{ $unsubscribeUrl }}" style="color: #6b5f4a; text-decoration: underline;">Unsubscribe from all emails</a>
    </p>
@endsection

@section('after-card')
    <p style="margin: 16px 0 0; font-size: 11px; color: #6b5f4a;">
        Nidlo · {{ now()->year }}
    </p>
@endsection
