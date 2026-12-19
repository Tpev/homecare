<!doctype html>
<html lang="en-US">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('marketing.aging-well.head')
    <link rel="icon" href="/images/marketing/lolo/lolo-app-icon.svg">
    @foreach (['SourceSerif4', 'Inter'] as $family)
        <link rel="preload" href="/fonts/{{ $family }}-Assessment.woff" as="font" type="font/woff" crossorigin>
    @endforeach
    <link rel="stylesheet" href="{{ route('admin.aging-well.styles', absolute: false) }}">
    <script type="module" src="{{ route('admin.aging-well.module', 'main', absolute: false) }}"></script>
</head>
<body>
<script id="aw-resources" type="application/json">{!! json_encode($resources, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
<svg aria-hidden="true" class="icons" xmlns="http://www.w3.org/2000/svg">
    <symbol id="arrow" viewBox="0 0 24 24"><path d="M3 12h17m-7-7 7 7-7 7"/></symbol>
    <symbol id="lock" viewBox="0 0 24 24"><rect x="4.5" y="10" width="15" height="11" rx="2.5"/><path d="M7.5 10V7a4.5 4.5 0 0 1 9 0v3M12 14.5v2"/></symbol>
    <symbol id="clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
    <symbol id="open" viewBox="0 0 24 24"><path d="M3 19V5h6l2 3h9v3M3 19l3-7h16l-3 7z"/></symbol>
    <symbol id="check" viewBox="0 0 24 24"><path d="m4 12 5 5L20 6"/></symbol>
    <symbol id="close" viewBox="0 0 24 24"><path d="m5 5 14 14m0-14L5 19"/></symbol>
    <symbol id="book" viewBox="0 0 24 24"><path d="M2 5Q7 3 12 6q5-3 10-1v14q-5-2-10 1-5-3-10-1zM12 6v14"/></symbol>
    <symbol id="print" viewBox="0 0 24 24"><path d="M6 8V3h12v5M6 17H3V8h18v9h-3M6 14h12v7H6zM17.5 11h.5"/></symbol>
    <symbol id="leaf" viewBox="0 0 24 24"><path d="M21 3C8 3 3 7 5 17c10 6 16-2 16-14ZM3 21l12-12M10 14l-.6-4m1 4L15 14"/></symbol>
    <symbol id="home" viewBox="0 0 24 24"><path d="M2 11 12 3l10 8M5 10v11h5v-6h4v6h5V10"/></symbol>
    <symbol id="self" viewBox="0 0 24 24"><circle cx="12" cy="7" r="4"/><path d="M4 21q0-7 8-7t8 7"/></symbol>
    <symbol id="pair" viewBox="0 0 24 24"><circle cx="8" cy="7" r="4"/><path d="M1 21q0-7 7-7t7 7M15 3a4 4 0 0 1 0 8M17 14q5 1 5 7"/></symbol>
    <symbol id="heart" viewBox="0 0 24 24"><path d="M12 21C9 18 2 14 2 8a5.5 5.5 0 0 1 10-3 5.5 5.5 0 0 1 10 3c0 6-7 10-10 13z"/></symbol>
</svg>
<a class="skip" href="#main">Skip to content</a>
<header class="mast">
    <nav class="wrap" aria-label="Review tools">
        <a href="{{ route('landing') }}" class="logo"><img width="652" height="222" src="/images/marketing/lolo/lolo-wordmark-evergreen.svg" alt="LoLo Care home"></a>
        <div id="intro-links"><a href="#how">How it works</a><a href="#resources">Resources</a></div>
        <button id="leave-example" hidden>Close example</button>
        <button id="save-file" hidden>Save my work</button>
        <button id="clear" hidden>Clear</button>
        <button id="privacy" class="interactive"><svg aria-hidden="true"><use href="#lock"/></svg>Privacy</button>
        <button id="large" class="interactive" title="Larger text" aria-pressed="false" aria-label="Larger text">Aa</button>
    </nav>
</header>
<main id="main">
<div id="welcome">
    <section class="hero wrap" aria-labelledby="title">
        <div class="hero-copy">
            <p class="eyebrow"><svg aria-hidden="true"><use href="#leaf"/></svg> Free family care planning</p>
            <h1 id="title" tabindex="-1">The Aging<br><em>Well</em> Review</h1>
            <p class="lead">What would it take to keep living the way you want?</p>
            <p class="intro">Make a plan for care, housing and everyday support. Keep medical contacts, medicines, insurance and important documents together.</p>
            <div class="hero-actions interactive">
                <button class="btn" id="start">Start my review <svg aria-hidden="true"><use href="#arrow"/></svg></button>
                <button class="text-btn" id="example"><svg aria-hidden="true"><use href="#book"/></svg>See a sample report</button>
            </div>
            <p class="perks"><span><svg aria-hidden="true"><use href="#clock"/></svg>20–30 min, at your pace</span><span><svg aria-hidden="true"><use href="#lock"/></svg>Admin-only preview</span></p>
            <button id="open-file" class="text-btn" hidden><svg aria-hidden="true"><use href="#open"/></svg>Open a saved review</button>
            <noscript>Turn on JavaScript for the private review, or use the <a href="#resources">resource guide</a> below.</noscript>
        </div>
        <aside class="preview" aria-label="Example from June’s report">
            <div class="preview-page">
                <div class="preview-mark"><b>LoLo</b> <span>Sample plan</span></div>
                <h2>June’s week</h2>
                <p>Two morning visits need a helper.</p>
                <div class="mini-week">
                    @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $day)
                        <div><small>{{ $day }}</small><span @class(['needs' => in_array($day, ['Tue','Fri']), 'ask' => $day === 'Thu'])>{{ in_array($day, ['Tue','Fri']) ? 'Open' : ($day === 'Thu' ? 'Ask' : '–') }}</span></div>
                    @endforeach
                </div>
                <h3>This week’s priorities</h3>
                <p class="todo">Book help with bathing for Tuesday.</p>
                <p class="todo">Check the ride home from choir.</p>
                <p class="todo">See if Saturday could replace Friday.</p>
                <div class="preview-end"><span>The Aging Well Review</span><span>01</span></div>
            </div>
        </aside>
    </section>
    <section id="how">
        <div class="wrap">
            <p class="eyebrow">Inside your review</p>
            <h2>Start with a week in your life.</h2>
            <div class="walk">
                <article><span>01</span><h3>Tell us what matters</h3><p>Who helps on a busy morning? What makes Thursday special? Explore 42 areas of daily life. Skip anything you would rather leave out.</p></article>
                <article><span>02</span><h3>Try different options</h3><p>See who could cover a missed visit, compare staying home with a move and use your own quotes to check the monthly cost.</p></article>
                <article><span>03</span><h3>Make a plan together</h3><p>Get a checklist, a weekly calendar and questions to take to appointments. Assign tasks and come back to see what’s changed.</p></article>
            </div>
        </div>
    </section>
    <section class="wrap example-strip">
        <div><p class="eyebrow">Meet June · A fictional example</p><h2>“I want to stay here with Pepper and keep singing on Thursdays.”</h2></div>
        <div><p>Her daughter starts a new job on Monday. See how moving one visit to Saturday changes the cost of help at home.</p>
            <button class="btn interactive" id="sample-bottom">Explore June’s plan <svg aria-hidden="true"><use href="#arrow"/></svg></button></div>
    </section>
    @include('marketing.aging-well.resources')
    <footer class="wrap foot"><span>LoLo Care · Free family tools</span>
        <a href="{{ route('home-care-assessment.index') }}">Home Care Assessment</a>
    </footer>
</div>
<section id="workspace" class="wrap" hidden aria-label="The Aging Well Review">
    <aside id="section-nav"></aside>
    <div id="stage"></div>
</section>
<section id="report" hidden aria-label="Family report"></section>
</main>
<dialog id="modal" aria-labelledby="modal-heading"><div id="modal-content"></div></dialog>
</body>
</html>
