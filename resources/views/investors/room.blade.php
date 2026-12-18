@php
    $management = $roundId === null;
    $assets = $management ? url('/admin/fundraising/assets') : route('investors.room', $roundId).'/assets';
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $management ? 'Fundraising' : 'Investor room' }} · LoLo</title>
    <link rel="icon" href="/images/marketing/lolo/lolo-app-icon.svg">
    <link rel="preload" href="/fonts/SourceSerif4-Variable.woff" as="font" type="font/woff" crossorigin>
    <link rel="stylesheet" href="{{ $assets }}/styles">
    <link rel="stylesheet" href="{{ $assets }}/overview-style">
    <script type="module" src="{{ $assets }}/app"></script>
</head>
<body>
    <div id="app" data-mode="{{ $management ? 'management' : 'investor' }}"
        data-state="{{ json_encode($state, JSON_THROW_ON_ERROR) }}"
        data-csrf="{{ csrf_token() }}"
        @unless($management) data-contact="{{ config('fundraising.contact_email') }}" @endunless
        data-endpoint="{{ $management ? route('fundraising.action') : route('investors.action', $roundId) }}"
        @if($management) data-access-path="{{ url('/investor') }}/" @endif></div>
    @unless($management)
        <form hidden id="leave-room" method="post" action="{{ route('investors.logout', $roundId) }}">@csrf</form>
    @endunless
    <dialog aria-labelledby="modal-heading"></dialog>
    <div id="notice" role="status"></div>
    <noscript>Enable JavaScript to explore the LoLo investor room.</noscript>
</body>
</html>
