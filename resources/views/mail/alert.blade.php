<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $label }} · {{ $severity }} alert</title>
    <style>
        @media only screen and (max-width: 520px) {
            .frame { padding: 16px 8px !important }
            .body { padding: 24px 18px !important }
            .heading { font-size: 25px !important; line-height: 31px !important }
            .fact { display: block !important; width: auto !important; padding: 0 0 4px !important }
            .value { display: block !important; padding-bottom: 16px !important }
        }
    </style>
</head>
<body style="margin:0;padding:0;background:#f0f5f5;color:#182f36;font-family:Arial,Helvetica,sans-serif">
@php
    [$accent, $tint] = match ($severity) {
        'Critical' => ['#a41e36', '#ffe8ed'],
        'High' => ['#a13e11', '#ffecdf'],
        default => ['#834d02', '#fff2cd'],
    };
@endphp
<div style="display:none;max-height:0;overflow:hidden;mso-hide:all">{{ $occurrences }} in {{ $environment }} · Opened {{ $opened }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f0f5f5">
    <tr>
        <td align="center" class="frame" style="padding:36px 14px">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;table-layout:fixed;border-spacing:0">
                <tr>
                    <td style="padding:0 6px 18px;color:#153a40;font-size:19px;font-weight:bold;letter-spacing:-0.5px">Correlate<span style="color:#007667">Ops</span></td>
                </tr>
                <tr>
                    <td class="body" bgcolor="#ffffff" style="background:#ffffff;border:1px solid #d6e2e3;border-top:4px solid #00796b;border-radius:12px;padding:32px">
                        <p style="margin:0 0 18px;color:#51666e;font-size:13px;font-weight:bold;line-height:24px">
                            <span style="display:inline-block;background:{{ $tint }};color:{{ $accent }};padding:1px 10px;border-radius:5px">{{ $severity }} severity</span>
                            &nbsp; Alert opened
                        </p>
                        <h1 class="heading" style="font-size:30px;line-height:37px;letter-spacing:-0.7px;margin:0 0 6px;color:#132f35">{{ $label }}</h1>
                        <p style="margin:0 0 24px;color:#445e64;font-size:18px;line-height:26px">{{ $occurrences }}</p>
                        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid #dce5e6;border-spacing:0;text-align:left">
                            <tr><td colspan="2" height="20"></td></tr>
                            @foreach(['Service' => $service, 'Environment' => $environment, 'Opened' => $opened] as $field => $value)
                                <tr>
                                    <th class="fact" scope="row" width="30%" valign="top" style="text-align:left;color:#536972;font-weight:normal;font-size:14px;line-height:22px;padding:0 12px 12px 0">{{ $field }}</th>
                                    <td class="value" style="color:#182f36;font-size:15px;line-height:22px;font-weight:bold;padding:0 0 12px;word-break:break-word;overflow-wrap:anywhere">{{ $value }}</td>
                                </tr>
                            @endforeach
                        </table>
                        @if($link)
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:14px">
                                <tr>
                                    <td bgcolor="#006e61" style="border-radius:7px;mso-padding-alt:14px 22px">
                                        <a href="{{ $link }}" style="display:inline-block;padding:14px 22px;font-size:16px;font-weight:bold;color:#ffffff;text-decoration:none">View alert &nbsp; →</a>
                                    </td>
                                </tr>
                            </table>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="padding:18px 6px;color:#536972;font-size:12px;line-height:20px;overflow-wrap:anywhere">
                        Alert ID &nbsp;<span style="font-family:Consolas,monospace">{{ $id }}</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
