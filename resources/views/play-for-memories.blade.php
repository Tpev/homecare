<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('memories.meta')
    <link rel="icon" href="/memories/flower.svg">
    <link rel="preload" href="/fonts/SourceSerif4-Assessment.woff" as="font" type="font/woff" crossorigin>
    <link rel="preload" href="/fonts/Inter-Assessment.woff" as="font" type="font/woff" crossorigin>
    <link rel="preload" href="/memories/art/hero-{{ $day }}.webp" as="image">
    <link rel="stylesheet" href="/memories/style.css?v=3">
    <link rel="stylesheet" href="/memories/bee-trail.css">
    <link rel="stylesheet" href="/memories/daily.css">
    <link rel="stylesheet" href="/memories/share.css">
    <script id="daily-state" type="application/json">@json($state)</script>
    <script type="module" src="/memories/app.js?v=3"></script>
</head>
<body>
    @php
        $loloUrl = 'https://carelolo.com/?utm_source=play_for_memories&utm_medium=referral&utm_campaign=alz_awareness&utm_content=';
    @endphp
    <svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" class="icons" aria-hidden="true">
        <symbol id="person" viewBox="0 0 24 24"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2Z"/></symbol>
        <symbol id="invite" viewBox="0 0 24 24"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 10.5 6.8-4m-6.8 7 6.8 4"/></symbol>
        <symbol id="play" viewBox="0 0 24 24"><path fill="currentColor" d="M6 4Q6 2 8 3L21 11Q22 12 21 13L8 21Q6 22 6 20Z"/></symbol>
        <symbol id="games" viewBox="0 0 24 24"><path d="M8 5h8q4 0 5 6l1 6q-1 5-6-1H8q-5 6-6 1l1-6Q4 5 8 5Z"/><path d="M6 10.5h4M8 8.5v4M15 12h.2M18 9h.2"/></symbol>
        <symbol id="trophy" viewBox="0 0 24 24"><path d="M7 3h10v6a5 5 0 0 1-10 0ZM7 5H3v2q0 4 5 4M17 5h4v2q0 4-5 4M12 14v4M8 21h8l-1-3H9Z"/></symbol>
        <symbol id="help" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9.5"/><path d="M9 9a3 3 0 1 1 5 2.2q-2 1.3-2 2.5M12 17v.1"/></symbol>
        <symbol id="heart" viewBox="0 0 24 24"><path fill="currentColor" d="M12 21C9 18 2 14 2 8.5 2 3 8 1 12 6 16 1 22 3 22 8.5 22 14 15 18 12 21Z"/></symbol>
        <symbol id="sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4.7"/><path d="M12 1v2m0 18v2M1 12h2m18 0h2M4 4l1.6 1.6m12.8 12.8L20 20M4 20l1.6-1.6M18.4 5.6 20 4"/></symbol>
        <symbol id="clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9.5"/><path d="M12 6v6l4 2"/></symbol>
        <symbol id="star" viewBox="0 0 24 24"><path d="M12 2l3.2 6.4 7 1-5.1 5 1.3 7L12 18l-6.4 3.4 1.3-7-5.1-5 7-1Z"/></symbol>
        <symbol id="brain" viewBox="0 0 24 24"><path d="M12 5a3 3 0 0 0-5.9-.5A4 4 0 0 0 3.4 10a4 4 0 0 0 .7 6.5 4 4 0 0 0 7.9 1A4 4 0 0 0 20 16a4 4 0 0 0 .6-6A4 4 0 0 0 18 4.5a3 3 0 0 0-6 .5Zm0 0v13m-4-7q4 1 4 4m4-8q0 3-4 4M4 16q0-2 2-2m14 2q-2-2-4-2"/></symbol>
        <symbol id="check" viewBox="0 0 24 24"><path stroke-width="2.7" d="m4 12 5 5 11-11"/></symbol>
        <symbol id="arrow" viewBox="0 0 24 24"><path d="M3 12h17m-7-7 7 7-7 7"/></symbol>
        <symbol id="back" viewBox="0 0 24 24"><path d="M21 12H4m7-7-7 7 7 7"/></symbol>
        <symbol id="close" viewBox="0 0 24 24"><path d="m5 5 14 14m0-14L5 19"/></symbol>
        <symbol id="sound" viewBox="0 0 24 24"><path d="M3 9h4l5-4v14l-5-4H3V9m13 0q3 3 0 6m3-9q6 6 0 12"/></symbol>
        <symbol id="external" viewBox="0 0 24 24"><path d="M5 19 19 5M6 5h13v13"/></symbol>
    </svg>
    <header>
        <div class="wrap bar">
            <div class="identity">
                <a class="lolo-logo" href="{{ $loloUrl }}header_logo" target="_blank" rel="noopener noreferrer" aria-label="Visit LoLo Care in a new tab">
                    <img src="/images/marketing/lolo/lolo-wordmark-warm.svg" alt="LoLo Care" width="652" height="252">
                </a>
                <a class="brand" href="#home"><img src="/memories/flower.svg" alt="" width="36" height="36">Play for Memories</a>
            </div>
            <nav aria-label="Main">
                <a href="#home" id="nav-home"><svg aria-hidden="true"><use href="#games"/></svg>Today</a>
                <a href="#leaderboard" id="nav-board"><svg aria-hidden="true"><use href="#trophy"/></svg>Leaderboard</a>
                <a href="#profile" id="nav-profile"><svg aria-hidden="true"><use href="#person"/></svg>{{ $player->registered() ? 'My profile' : 'Join / Sign in' }}</a>
            </nav>
            <button class="donate" data-dialog="support"><svg aria-hidden="true"><use href="#heart"/></svg>Donate</button>
        </div>
    </header>
    <main class="wrap" id="main" tabindex="-1">
        <noscript>Turn on JavaScript in your browser to play today’s challenge.</noscript>
        <div id="home-screen">@include('memories.home')</div>
        <div id="screen" hidden></div>
    </main>
    @include('memories.profile')
    @include('memories.share')
    <footer>
        <div class="wrap">
            <div class="care">
                <a class="care-logo" href="{{ $loloUrl }}footer_logo" target="_blank" rel="noopener noreferrer" aria-label="Visit LoLo Care in a new tab">
                    <img src="/images/marketing/lolo/lolo-wordmark-evergreen.svg" width="652" height="222" alt="LoLo Care">
                </a>
                <div>
                    <h2>Need a hand at home?</h2>
                    <p>LoLo connects families with local caregivers for companionship, errands and everyday support.</p>
                </div>
                <a class="care-link" href="{{ $loloUrl }}footer" target="_blank" rel="noopener noreferrer">Explore LoLo Care <svg aria-hidden="true"><use href="#external"/></svg></a>
            </div>
            <p class="cause"><svg aria-hidden="true"><use href="#heart"/></svg> Play for Memories supports the
                <a href="https://www.alz.org/" target="_blank" rel="noopener noreferrer">Alzheimer’s Association</a></p>
        </div>
    </footer>
    <dialog id="help-info" aria-labelledby="help-title">
        <form method="dialog"><button class="close" aria-label="Close"><svg aria-hidden="true"><use href="#close"/></svg></button></form>
        <h2 id="help-title">How to play</h2>
        <p>Everyone gets the same challenge each day. Read the health tip, then start when you’re ready. Finish before midnight Eastern time. Earlier games are archived.</p>
        <h3>Play at your pace</h3>
        <p>Tap or use Tab and Enter to choose. You can take a second look, use hints or play again. There’s no timer.</p>
        <h3>Earn up to 100 points plus a streak bonus</h3>
        <p>Finishing earns 40 points. Each game explains how to earn another 60. Your best attempt counts once each day. Play two days in a row for 2 extra points, three days for 4, and so on up to 10 extra points a day. Missing a day resets your streak.</p>
        <h3>Keep your scores private or join in</h3>
        <p>Guest scores are saved privately on our server and linked to this browser. Sign up to play across devices. You choose whether to appear on the leaderboards. We count visits, games, scores and invitation activity to see how the challenge is going.</p>
        <p>These games are for fun and don’t measure your health.</p>
        <form method="dialog"><button class="primary">Got it</button></form>
    </dialog>
    <dialog id="support" aria-labelledby="support-title">
        <form method="dialog"><button class="close" aria-label="Close"><svg aria-hidden="true"><use href="#close"/></svg></button></form>
        <img class="spot" src="/memories/art/flowers.webp" alt="">
        <h2 id="support-title">Support the cause</h2>
        <p>Help the Alzheimer’s Association fund research and provide care and support for people living with Alzheimer’s and their families.</p>
        <p>Giving is optional and never affects your score. Donations are handled on the Association’s website.</p>
        <a class="primary" data-donate href="https://www.alz.org/get-involved-now/donate" target="_blank" rel="noopener noreferrer">Donate at alz.org <svg aria-hidden="true"><use href="#external"/></svg></a>
    </dialog>
</body>
</html>
