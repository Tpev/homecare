<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Play for Memories · {{ $view === 'users' ? 'Users' : 'Activity report' }} · LoLo Care</title>
    <link rel="icon" href="/memories/flower.svg">
    <link rel="stylesheet" href="/memories/style.css">
    <link rel="stylesheet" href="/memories/report.css?v=2">
</head>
<body>
    @php
        $count = static fn ($value) => number_format((int) $value);
        $rate = static fn ($row) => $row->started ? round(100 * $row->completed / $row->started, 1).'%' : '—';
        $channelNames = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'email' => 'Email', 'copy' => 'Copied link', 'native' => 'Device sharing'];
    @endphp
    <header>
        <div class="wrap report-bar">
            <img src="/images/marketing/lolo/lolo-wordmark-evergreen.svg" width="92" height="32" alt="LoLo">
            <span>Admin report</span>
            <a href="{{ route('play-for-memories') }}">View game</a>
        </div>
    </header>
    <main class="wrap">
        <div class="report-heading">
            <div>
                <h1><img src="/memories/flower.svg" width="42" height="42" alt="">Play for Memories</h1>
                <p>
                    @if (!$from) All activity through
                    @elseif (!$from->isSameDay($today)) {{ $from->format('M j, Y') }} – @endif
                    {{ $today->format('M j, Y') }} · Eastern time
                </p>
            </div>
            <div class="periods" role="group" aria-label="Reporting period">
                @foreach ($periods as $key => $label)
                    <a href="{{ route('admin.play-for-memories', ['period' => $key] + ($view === 'users' ? ['view' => 'users'] + $filters : [])) }}"
                        @if ($period === (string) $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </div>
        </div>
        <nav class="report-tabs" aria-label="Report sections">
            <a href="{{ route('admin.play-for-memories', ['period' => $period]) }}" @if ($view === 'overview') aria-current="page" @endif>Overview</a>
            <a href="{{ route('admin.play-for-memories', ['period' => $period, 'view' => 'users']) }}" @if ($view === 'users') aria-current="page" @endif>All users</a>
        </nav>
        @if ($view === 'users')
            @include('memories.report-users')
        @else
        <dl class="highlights">
            <div><dt>Visitors</dt><dd>{{ $count($totals->visitors) }}</dd></div>
            <div><dt>Players</dt><dd>{{ $count($totals->players) }}</dd></div>
            <div><dt>Completion rate</dt><dd>{{ $rate($totals) }}</dd></div>
            <div><dt>New accounts</dt><dd>{{ $count($registrations) }}</dd></div>
        </dl>
        <p>Each account or guest browser counts once in this period. Visitors become players when they start a game.</p>
        <div class="summary">
            <section aria-labelledby="outcomes">
                <h2 id="outcomes">Challenge results</h2>
                <dl class="activity">
                    <div><dt>Started</dt><dd>{{ $count($totals->started) }}</dd></div>
                    <div><dt>Completed</dt><dd>{{ $count($totals->completed) }}</dd></div>
                    <div><dt>Perfect scores</dt><dd>{{ $count($totals->perfect) }}</dd></div>
                    <div><dt>Average score</dt><dd>{{ is_null($totals->average) ? '—' : number_format($totals->average, 1).' / 100' }}</dd></div>
                </dl>
                <p>The completion rate counts each player’s daily challenge once. Scores use each day’s best result before streak bonuses.</p>
                <p>Including replays, players started <strong>{{ $count($totals->attempts) }}</strong> attempts and finished <strong>{{ $count($totals->finishes) }}</strong>.</p>
            </section>
            <section aria-labelledby="actions">
                <h2 id="actions">Invites and giving</h2>
                <table class="channels" aria-labelledby="actions">
                    <thead><tr><th>Channel</th><th>Actions</th><th>Arrivals</th></tr></thead>
                    <tbody>
                        @foreach ($channels as $channel)
                            <tr>
                                <th scope="row">{{ $channelNames[$channel] }}</th>
                                <td>{{ $count($actions[$channel] ?? 0) }}</td><td>{{ $count($arrivals[$channel] ?? 0) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><th scope="row">All invites</th><td>{{ $count($invites) }}</td><td>{{ $count($arrivals->sum()) }}</td></tr></tfoot>
                </table>
                <p><strong>{{ $count($actions['donate'] ?? 0) }}</strong> {{ ($actions['donate'] ?? 0) == 1 ? 'click' : 'clicks' }} to the donation site.</p>
                <p>Actions count once per player, channel and day. Arrivals use the first tagged link that day. Delivery and donations cannot be verified here.</p>
            </section>
        </div>
        @foreach (['games' => $games, 'daily' => $daily] as $group => $records)
            <section aria-labelledby="{{ $group }}">
                <h2 id="{{ $group }}">{{ $group === 'games' ? 'Results by game' : 'Daily activity' }}</h2>
                @if ($records->isEmpty())
                    <p>No activity recorded for these dates.</p>
                @else
                    <table class="breakdown-table" aria-labelledby="{{ $group }}">
                        <thead>
                            <tr>
                                <th>Challenge</th><th>Visitors</th><th>Players</th><th>Started</th>
                                <th>Completed</th><th>Completion rate</th><th>Perfect</th><th>Avg. score</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($records as $record)
                                <tr>
                                    <th scope="row">
                                        <div class="game-label">
                                            <img src="/memories/art/day-{{ $record->game }}.webp" width="46" height="46" alt="" loading="lazy">
                                            <div>
                                                @if ($group === 'daily')
                                                    <time datetime="{{ $record->day }}">{{ \Carbon\CarbonImmutable::parse($record->day)->format('M j, Y') }}</time>
                                                @endif
                                                {{ config('memories.games.'.($record->game - 1).'.name') }}
                                            </div>
                                        </div>
                                    </th>
                                    <td data-label="Visitors">{{ $count($record->visitors) }}</td>
                                    <td data-label="Players">{{ $count($record->players) }}</td>
                                    <td data-label="Started">{{ $count($record->started) }}</td>
                                    <td data-label="Completed">{{ $count($record->completed) }}</td>
                                    <td data-label="Completion rate">
                                        <span class="rate">
                                            @if ($record->started)
                                                <progress aria-hidden="true" max="{{ $record->started }}" value="{{ $record->completed }}"></progress>
                                            @endif
                                            {{ $rate($record) }}
                                        </span>
                                    </td>
                                    <td data-label="Perfect">{{ $count($record->perfect) }}</td>
                                    <td data-label="Avg. score">{{ is_null($record->average) ? '—' : number_format($record->average, 1) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                @if ($group === 'daily' && $daily->hasPages())
                    <div class="pagination">
                        @if ($daily->previousPageUrl()) <a href="{{ $daily->previousPageUrl() }}#daily">Newer days</a> @endif
                        @if ($daily->nextPageUrl()) <a href="{{ $daily->nextPageUrl() }}#daily">Older days</a> @endif
                    </div>
                @endif
            </section>
        @endforeach
        @endif
    </main>
</body>
</html>
