<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your Nidlo admin login code</title>
</head>
<body style="margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #fbf7f0; color: #1a1612;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #fbf7f0; padding: 32px 16px;">
        <tr>
            <td align="center">
                <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 560px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
                    {{-- Brand header --}}
                    <tr>
                        <td style="padding: 24px 32px; border-bottom: 1px solid #f0e9dc;">
                            <img src="{{ config('app.frontend_url') }}/brand/nidlo-icon-dark-128.png" width="36" height="36" alt="Nidlo" style="display: inline-block; vertical-align: middle; border-radius: 8px;">
                            <span style="font-family: 'Fraunces', Georgia, serif; font-size: 22px; font-weight: 600; color: #1a1612; vertical-align: middle; margin-left: 10px;">Nidlo Admin</span>
                        </td>
                    </tr>

                    {{-- Body --}}
                    <tr>
                        <td style="padding: 32px;">
                            <p style="margin: 0 0 16px 0; font-size: 15px; line-height: 1.6;">
                                Hi {{ $recipientName }},
                            </p>
                            <p style="margin: 0 0 24px 0; font-size: 15px; line-height: 1.6;">
                                Enter this code to finish signing in to the Nidlo admin panel. It expires in {{ $ttlMinutes }} minutes and can only be used once.
                            </p>

                            <div style="text-align: center; padding: 24px 0;">
                                <div style="display: inline-block; font-family: 'Menlo', 'Courier New', monospace; font-size: 32px; font-weight: 600; letter-spacing: 0.4em; padding: 16px 28px; background-color: #fbf7f0; border-radius: 8px; border: 1px solid #f0e9dc; color: #1a1612;">
                                    {{ $code }}
                                </div>
                            </div>

                            <p style="margin: 24px 0 0 0; font-size: 13px; line-height: 1.6; color: #8a7f6b;">
                                If you didn't try to sign in, you can ignore this email. Someone may have typed your address by mistake. No harm done.
                            </p>
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td style="padding: 16px 32px; background-color: #fbf7f0; font-size: 12px; color: #8a7f6b;">
                            Nidlo. Where every stitch begins.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
