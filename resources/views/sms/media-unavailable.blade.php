<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Attachment unavailable · LoLo</title></head>
<body style="font-family:system-ui,sans-serif;background:#f8faf9;color:#23483f;margin:0;padding:48px 24px">
    <main style="max-width:480px;margin:auto"><h1>{{ $title ?? 'We couldn’t open this attachment' }}</h1><p>{{ $description ?? 'It may be temporarily unavailable or no longer stored by the sender’s messaging provider.' }}</p>@unless(isset($description))<p>Refresh this page to try again. If it still doesn’t open, ask the sender to resend the file.</p>@endunless</main>
</body></html>
