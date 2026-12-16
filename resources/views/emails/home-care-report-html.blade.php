<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Your LoLo Care report</title>
</head>
<body style="margin:0;background:#f7f3ec;font-family:Arial,Helvetica,sans-serif;color:#173f35">
    <div style="display:none;max-height:0;overflow:hidden">Your full report is attached as a PDF. Save a copy for your next conversation about care.</div>
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
        <tr><td align="center" style="padding:28px 14px">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:white;border-radius:18px;border:1px solid #e6dfd4">
                <tr><td style="padding:26px 28px 22px">
                    <p style="margin:0;color:#173f35;font:bold 32px Georgia,serif;letter-spacing:-1px">LoLo <span style="font:18px Arial,sans-serif;letter-spacing:0">Care</span></p>
                    <p style="margin:30px 0 10px;color:#a34837;font-size:12px;letter-spacing:1.6px;font-weight:bold">HOME CARE ASSESSMENT</p>
                    <h1 style="margin:0;font:30px/1.2 Georgia,serif">{{ $report['headline'] }}</h1>
                    <p style="margin:16px 0;font-size:16px;line-height:1.6;color:#415950">{{ $report['summary'] }}</p>
                    @if ($report['safety'])
                        <p style="margin:16px 0;color:#883c2c;line-height:1.6;font-weight:bold">{{ $report['safety'] }}</p>
                    @endif
                    <div style="background:#edf5f0;padding:16px 18px;border-radius:10px">
                        <p style="margin:0 0 6px;font-size:16px;line-height:1.5">LoLo support score &nbsp;<strong>{{ $report['score']['display'] }}{{ $report['score']['known'] ? '/'.$report['score']['max'] : '' }}</strong></p>
                        <p style="margin:0;font-size:15px;line-height:1.5;color:#415950">{{ $report['score']['explanation'] }}</p>
                        <p style="margin:14px 0 6px;padding-top:14px;border-top:1px solid #cdded5;font-size:16px;line-height:1.5">Extra help per week &nbsp;<strong>{{ $report['hours']['display'] }}</strong></p>
                        <p style="margin:0;font-size:15px;line-height:1.5;color:#415950">{{ $report['hours']['basis'] }} {{ $report['hours']['note'] }}</p>
                    </div>
                    <div style="margin:20px 0;padding:16px 18px;border-left:3px solid #b95745;background:#fff9ee">
                        <p style="margin:0 0 6px;font-size:16px;font-weight:bold">{{ $report['steps'][0]['title'] }}</p>
                        <p style="margin:0;font-size:16px;line-height:1.6;color:#415950">{{ $report['steps'][0]['description'] }}</p>
                    </div>
                    <p style="margin:0;font-size:16px;line-height:1.6;color:#415950"><strong>Your full report is attached as a PDF.</strong> It includes your weekly plan, suggestions for each activity and how LoLo calculated the estimates. Keep it somewhere private.</p>
                </td></tr>
                <tr><td style="padding:18px 28px 24px;border-top:1px solid #e6dfd4;color:#536760;font-size:13px;line-height:1.6">
                    This report provides general guidance for planning care at home. It does not replace medical advice.<br><br>
                    This one-time email was requested through LoLo Care’s home care assessment. If you didn’t request it, please delete it.
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
