<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }}</title>
</head>
<body style="margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #fbf7f0; color: #1a1612;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #fbf7f0; padding: 32px 16px;">
        <tr>
            <td align="center">
                <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 560px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
                    {{-- Brand header --}}
                    <tr>
                        <td style="padding: 24px 32px; border-bottom: 1px solid #f0e9dc;">
                            <table width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td>
                                        <img src="{{ $frontendUrl }}/brand/nidlo-icon-dark-128.png" width="36" height="36" alt="Nidlo" style="display: inline-block; vertical-align: middle; border-radius: 8px;">
                                        <span style="font-family: 'Fraunces', Georgia, serif; font-size: 22px; font-weight: 600; color: #1a1612; letter-spacing: -0.01em; vertical-align: middle; margin-left: 10px;">Nidlo</span>
                                    </td>
                                    <td align="right" style="font-size: 12px; color: #8a7f6b;">
                                        Where every stitch begins
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Body --}}
                    <tr>
                        <td style="padding: 32px;">
                            <h1 style="margin: 0 0 16px; font-size: 20px; line-height: 1.3; color: #1a1612; font-weight: 600;">
                                {{ $title }}
                            </h1>
                            <p style="margin: 0 0 24px; font-size: 15px; line-height: 1.6; color: #3a3128;">
                                {{ $body }}
                            </p>

                            @if (! empty($actionUrl))
                                <table cellpadding="0" cellspacing="0" style="margin: 8px 0 16px;">
                                    <tr>
                                        <td style="background-color: #1a1612; border-radius: 8px;">
                                            <a href="{{ $actionUrl }}"
                                               style="display: inline-block; padding: 12px 20px; color: #fbf7f0; text-decoration: none; font-size: 14px; font-weight: 500;">
                                                {{ $actionLabel ?? 'Open Nidlo' }}
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            @endif

                            @if (! empty($actionUrl))
                                <p style="margin: 16px 0 0; font-size: 12px; color: #8a7f6b; word-break: break-all;">
                                    Or paste this link into your browser:<br>
                                    <a href="{{ $actionUrl }}" style="color: #6b5f4a;">{{ $actionUrl }}</a>
                                </p>
                            @endif
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td style="padding: 20px 32px; border-top: 1px solid #f0e9dc; background-color: #faf6ec;">
                            <p style="margin: 0 0 8px; font-size: 12px; color: #8a7f6b; line-height: 1.5;">
                                You received this because email notifications are turned on for {{ $type->label() }} on your Nidlo account ({{ $recipient->email }}).
                            </p>
                            <p style="margin: 0; font-size: 12px; color: #8a7f6b;">
                                <a href="{{ $frontendUrl }}/settings/notifications" style="color: #6b5f4a; text-decoration: underline;">Manage notification preferences</a>
                                &nbsp;·&nbsp;
                                <a href="{{ $unsubscribeUrl }}" style="color: #6b5f4a; text-decoration: underline;">Unsubscribe from all emails</a>
                            </p>
                        </td>
                    </tr>
                </table>
                <p style="margin: 16px 0 0; font-size: 11px; color: #8a7f6b;">
                    Nidlo · {{ now()->year }}
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
