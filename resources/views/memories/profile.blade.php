<template id="profile-content">
    <div class="game profile">
        <div class="utilities"><a href="#home"><svg aria-hidden="true"><use href="#back"/></svg> Today’s game</a></div>
        <section class="panel">
            @if(!$player->registered())
                <img src="/memories/art/flowers.webp" alt="" class="spot">
                <h1>Sign up or sign in</h1>
                <p>Keep your scores, play on another device and join the leaderboard. All you need is an email address.</p>
                <form id="request-code" class="account-form">
                    <label>Email address<input name="email" type="email" required autocomplete="email" maxlength="254" inputmode="email" placeholder="you@example.com"></label>
                    <button class="primary" type="submit">Send me a code</button>
                </form>
                <form id="verify-code" class="account-form" hidden>
                    <p class="sent" role="status"></p>
                    <label>Six-digit code<input name="code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required></label>
                    <button class="primary" type="submit">Continue</button>
                    <button class="link" type="button" id="change-email">Change email or request a new code</button>
                </form>
                <p role="alert" class="notice"></p>
                <a class="link" href="#challenge">Continue as a guest</a>
                <p class="note">Guest progress is linked to this browser. LoLo administrators can see your sign-in email. It never appears on the leaderboard.</p>
            @else
                <h1>{{ $player->name ? 'My profile' : 'Choose your player name' }}</h1>
                <p class="note">{{ $player->email }}</p>
                <div class="profile-stats">
                    <span><b data-stat="played"></b>Days played</span>
                    <span><b data-stat="longest"></b>Best streak</span>
                    <span><b data-stat="points"></b>Total points</span>
                </div>
                <form id="update-profile" class="account-form">
                    <label>Nickname<input name="name" value="{{ $player->name }}" maxlength="24" placeholder="e.g. Bluebell" required autocomplete="nickname"></label>
                    <fieldset><legend>Choose a picture</legend>
                        <div class="avatars">
                            @foreach ($avatars as $avatar)
                                <label><input type="radio" name="avatar" value="{{ $avatar }}" @checked($player->avatar === $avatar)>
                                    <img src="/memories/art/{{ $avatar }}.webp" alt="{{ ucfirst($avatar) }}"></label>
                            @endforeach
                        </div>
                    </fieldset>
                    <label class="opt-in">
                        <input type="checkbox" name="listed" @checked($player->listed)>
                        <span>Show me on the leaderboard<small>Anyone can see your nickname, picture, days played and points. Uncheck this box anytime to go private.</small></span>
                    </label>
                    <button class="primary" type="submit">Save profile</button>
                </form>
                <p role="alert" class="notice"></p>
                <div class="row-links"><a class="link" href="#archive">My archive</a><button type="button" class="link" id="sign-out">Sign out</button></div>
                <details class="danger">
                    <summary>Delete game account</summary>
                    <p>This permanently removes your game profile, scores, streak and leaderboard entry. It won’t affect any other LoLo account.</p>
                    <button type="button" class="secondary" id="delete-account">Permanently delete my game account</button>
                </details>
            @endif
        </section>
    </div>
</template>
