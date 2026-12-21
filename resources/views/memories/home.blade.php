<section class="hero day-{{ $day }}" aria-labelledby="featured">
    <img class="hero-art" alt="" src="/memories/art/hero-{{ $day }}.webp" fetchpriority="high">
    <div class="hero-copy">
        <div class="eyebrow"><svg aria-hidden="true"><use href="#sun"/></svg> Today’s challenge <span>·</span> {{ $date->format('M j') }}</div>
        <h1 id="featured">{{ $game['name'] }}</h1>
        <p>{{ $game['intro'] }}</p>
        <div class="meta">
            <span><svg aria-hidden="true"><use href="#brain"/></svg>{{ $game['skill'] }}</span>
            <span><svg aria-hidden="true"><use href="#clock"/></svg>{{ $game['minutes'] }} min</span>
            <span><svg aria-hidden="true"><use href="#star"/></svg>{{ $stats['score'] ?? 100 }} {{ $stats['score'] ? 'pts earned' : 'pts' }}</span>
        </div>
        <div class="hero-actions">
            <a class="primary large" href="#challenge"><svg aria-hidden="true"><use href="#play"/></svg>{{ $stats['score'] ? 'Play again' : ($player->registered() ? 'Play challenge' : 'Play as guest') }}</a>
            <button type="button" class="hero-share" data-share><svg aria-hidden="true"><use href="#invite"/></svg> Invite friends</button>
        </div>
    </div>
</section>
<section class="progress-section" aria-labelledby="progress-title">
    <div class="section-title">
        <h2 id="progress-title">Your progress</h2>
        <button type="button" data-dialog="help-info" class="link"><svg aria-hidden="true"><use href="#help"/></svg>How to play</button>
    </div>
    <div class="score-grid">
        <section class="streak-box">
            <div class="streak-num"><img src="/memories/art/flowers.webp" alt=""><div><h3>{{ $stats['streak'] }}-day streak</h3>
                <span>{{ $stats['streak'] ? 'Best streak · '.$stats['longest'].' days' : 'Finish a game to start' }}</span></div></div>
            <div class="week" aria-label="Last seven days">
                @foreach(range(6,0) as $ago)
                    @php
                        $dateCell = $date->subDays($ago);
                        $done = in_array($dateCell->toDateString(), $stats['recent'], true);
                    @endphp
                    <span @class(['current' => !$ago, 'done' => $done]) aria-label="{{ $dateCell->format('l, F j') }}, {{ $done ? 'played' : 'unplayed' }}">
                        <i>@if($done)<img src="/memories/flower.svg" alt="">@else{{ $dateCell->format('j') }}@endif</i>
                        {{ $ago ? $dateCell->format('D') : 'Today' }}
                    </span>
                @endforeach
            </div>
        </section>
        <a class="monthly" href="#leaderboard">
            <img src="/memories/art/trophy.webp" alt="">
            <div><h3>{{ number_format($stats['monthly']) }} points</h3><span>This month</span></div>
            <svg aria-hidden="true"><use href="#arrow"/></svg>
        </a>
        <a class="archive-link" href="#archive">
            <img src="/memories/art/day-9.webp" alt="">
            <div><h3>Archive</h3><span>Past challenges</span></div>
            <svg aria-hidden="true"><use href="#arrow"/></svg>
        </a>
    </div>
    @if(!$player->registered())
        <div class="guest-note"><span>Playing as a guest? <a href="#profile">Sign up or sign in</a> to keep your progress and join the leaderboard.</span></div>
    @endif
</section>
<section class="about" aria-labelledby="about-title">
    <img src="/memories/flower.svg" width="56" height="56" alt="">
    <div>
        <h2 id="about-title">Play for Memories</h2>
        <p>LoLo Care’s free daily game raises awareness of Alzheimer’s disease. Try a short memory, language or logic challenge, read a brain health tip and invite a friend. Play at your own pace.</p>
        <details><summary>When does the next game open?</summary><p>A new challenge opens each day at midnight Eastern time. Only today’s game earns points. Your archive shows past games and your scores.</p></details>
        <details><summary>How can I support the Alzheimer’s Association?</summary><p>Share the game or give directly through the <a href="https://www.alz.org/get-involved-now/donate" target="_blank" rel="noopener noreferrer" data-donate>Alzheimer’s Association donation page</a>. Playing is free and giving is optional.</p></details>
    </div>
</section>
