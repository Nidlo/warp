{{--
    Shared Nidlo email shell: bone page, white 16px-radius card, brand header,
    tagline footer. Styles stay inline for email clients; fonts fall back to
    system faces where Open Sans / Maven Pro are not installed.
    Sections: title, header-aside (optional), content, footer (optional), after-card (optional).
    Variables: $brandUrl (logo origin), $brandLabel (defaults to "Nidlo").
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>@yield('title')</title>
</head>
<body style="margin: 0; padding: 0; font-family: 'Open Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; letter-spacing: -0.01em; background-color: #fbf7f0; color: #1a1612;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color: #fbf7f0; padding: 32px 16px;">
        <tr>
            <td align="center">
                <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width: 560px; background-color: #ffffff; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 8px rgba(26,22,18,0.08);">
                    <tr>
                        <td style="padding: 24px 32px; border-bottom: 1px solid #f0e9dc;">
                            <table width="100%" cellpadding="0" cellspacing="0" role="presentation">
                                <tr>
                                    <td>
                                        <img src="{{ $brandUrl }}/brand/nidlo-icon-dark-128.png" width="36" height="36" alt="Nidlo" style="display: inline-block; vertical-align: middle; border-radius: 12px;">
                                        <span style="font-family: 'Maven Pro', 'Open Sans', Helvetica, Arial, sans-serif; font-size: 22px; font-weight: 700; letter-spacing: -0.03em; color: #1a1612; vertical-align: middle; margin-left: 10px;">{{ $brandLabel ?? 'Nidlo' }}</span>
                                    </td>
                                    @hasSection('header-aside')
                                        <td align="right" style="font-size: 12px; color: #6b5f4a;">@yield('header-aside')</td>
                                    @endif
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding: 32px;">
                            @yield('content')
                        </td>
                    </tr>

                    <tr>
                        <td style="padding: 20px 32px; border-top: 1px solid #f0e9dc; background-color: #faf6ec; font-size: 12px; line-height: 1.5; color: #6b5f4a;">
                            @hasSection('footer')
                                @yield('footer')
                            @else
                                Nidlo. Where every stitch begins.
                            @endif
                        </td>
                    </tr>
                </table>
                @yield('after-card')
            </td>
        </tr>
    </table>
</body>
</html>
