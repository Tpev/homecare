<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $notice['subject'] }}</title>
</head>
<body style="margin:0;background:#faf9f5;color:#1a332d;font-family:Arial,sans-serif">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf9f5">
        <tr>
            <td align="center" style="padding:32px 16px">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:540px;background:#ffffff;border:1px solid #e3e5de;border-radius:20px">
                    <tr>
                        <td align="left" style="padding:32px 26px">
                            <p style="margin:0 0 28px;color:#214b3f;font:700 22px Georgia,serif">LoLo Care</p>
                            <h1 style="margin:0 0 16px;color:#1a332d;font:normal 32px/1.15 Georgia,serif">{{ $notice['heading'] }}</h1>
                            <p style="margin:0 0 24px;font-size:16px;line-height:1.55">{{ $notice['body'] }}</p>
                            <a href="{{ $url }}" style="display:inline-block;background:#214b3f;color:#ffffff;border:12px solid #214b3f;border-width:13px 20px;border-radius:26px;font-size:16px;font-weight:bold;line-height:22px;text-decoration:none">{{ $notice['action'] }}</a>
                            <p style="margin:26px 0 0;padding-top:20px;border-top:1px solid #e3e5de;color:#53655d;font-size:14px;line-height:1.6">{{ $notice['note'] }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
