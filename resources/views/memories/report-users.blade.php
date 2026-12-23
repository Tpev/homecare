<section class="directory" id="users" aria-labelledby="directory-title">
    <div class="directory-title">
        <h2 id="directory-title">Game users</h2>
        <span>{{ $count($users->total()) }} {{ $users->total() === 1 ? 'user' : 'users' }}</span>
    </div>
    <p>Only LoLo administrators can see registered users’ email addresses here. Each guest ID represents one browser.</p>
    <form method="get" action="{{ route('admin.play-for-memories') }}" class="directory-filters" role="search">
        <input type="hidden" name="period" value="{{ $period }}">
        <input type="hidden" name="view" value="users">
        <label>Nickname or user ID
            <input type="search" name="q" value="{{ $filters['q'] }}" maxlength="64" placeholder="Search users" autocomplete="off">
        </label>
        <label>Account type
            <select name="type">
                @foreach ($types as $key => $label)
                    <option value="{{ $key }}" @selected($filters['type'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>Activity
            <select name="activity">
                @foreach ($activity as $key => $label)
                    <option value="{{ $key }}" @selected($filters['activity'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="primary">Search</button>
        <a href="{{ route('admin.play-for-memories', ['period' => $period, 'view' => 'users']) }}">Reset</a>
    </form>
    @if ($users->isEmpty())
        <p class="directory-empty">No users on this page. Try another date range or reset the filters.</p>
    @else
        <table class="breakdown-table users-table" aria-labelledby="directory-title">
            <thead>
                <tr>
                    <th scope="col">User</th><th scope="col">Registered</th><th scope="col">Last visit</th>
                    <th scope="col">Started</th><th scope="col">Completed</th><th scope="col">Points</th><th scope="col">Leaderboard</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($users as $user)
                    <tr>
                        <th scope="row">
                            <div class="game-label">
                                <img src="/memories/art/{{ $user->avatar }}.webp" width="40" height="40" alt="" loading="lazy">
                                <div>
                                    {{ $user->registered() ? ($user->name ?? 'Registered user') : 'Guest' }}
                                    <small>#{{ $user->id }}</small>
                                    @if ($user->registered() && $user->email)
                                        <bdi class="user-email">{{ $user->email }}</bdi>
                                    @endif
                                </div>
                            </div>
                        </th>
                        <td data-label="Registered">{{ $user->registered_at?->setTimezone(\App\Services\MemoryCompetition::ZONE)->format('M j, Y') ?? 'Guest' }}</td>
                        <td data-label="Last visit">{{ $user->last_visit ? \Carbon\CarbonImmutable::parse($user->last_visit)->format('M j, Y') : '—' }}</td>
                        <td data-label="Started">{{ $count($user->started) }}</td>
                        <td data-label="Completed">{{ $count($user->completed) }}</td>
                        <td data-label="Points"><strong>{{ $count($user->points) }}</strong></td>
                        <td data-label="Leaderboard">
                            @if ($user->registered())
                                <span @class(['visibility', 'listed' => $user->listed])>{{ $user->listed ? 'Listed' : 'Private' }}</span>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p>Started and completed count distinct daily challenges. Points include streak bonuses. Replays count once.</p>
    @endif
    @if ($users->hasPages())
        <div class="pagination">
            @if ($users->previousPageUrl()) <a href="{{ $users->previousPageUrl() }}">Previous</a> @endif
            <span>Page {{ $count($users->currentPage()) }} of {{ $count($users->lastPage()) }}</span>
            @if ($users->nextPageUrl()) <a href="{{ $users->nextPageUrl() }}">Next</a> @endif
        </div>
    @endif
</section>
