<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif;color:#1f2933;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;">
                    <tr>
                        <td style="padding:24px 28px 0;">
                            <img src="{{ $message->embed(public_path('assets/branding/icon-192.png')) }}" width="48" height="48" alt="NoQ" style="vertical-align:middle;border:0;">
                            <span style="vertical-align:middle;margin-left:10px;font-size:22px;font-weight:bold;">NoQ</span>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 28px 28px;font-size:15px;line-height:1.55;">
                            <h1 style="font-size:20px;margin:0 0 16px;">{{ $subject }}</h1>
                            <p style="margin:0 0 12px;">Dobrý den{{ $name !== '' ? ', '.$name : '' }},</p>
                            <p style="margin:0 0 20px;">{{ $intro }}</p>
                            <p style="margin:0 0 20px;">
                                <a href="{{ $url }}" style="display:inline-block;background:#00b7ef;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:8px;">{{ $action }}</a>
                            </p>
                            <p style="margin:0 0 12px;">Odkaz platí {{ $validity }} a lze ho použít jen jednou.</p>
                            <p style="margin:0;font-size:13px;color:#52606d;">Pokud tlačítko nefunguje, zkopírujte do prohlížeče tuto adresu:<br>
                                <a href="{{ $url }}" style="color:#0077a3;word-break:break-all;">{{ $url }}</a>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
