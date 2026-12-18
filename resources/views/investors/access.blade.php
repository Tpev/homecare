@php
    $room = ['roundId' => $roundId];
    $challenge = session()->has("fundraising.challenges.{$roundId}");
    $open = $status === 'open';
    $returning = ! $open || request()->boolean('returning');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Investor access · LoLo Care</title>
    <link rel="icon" href="/images/marketing/lolo/lolo-app-icon.svg">
    <link rel="stylesheet" href="{{ route('investors.asset', $room + ['file' => 'styles']) }}">
</head>
<body>
    <header>
        <div class="container header-content">
            <a class="brand" href="{{ route('investors.room', $room) }}">
                <img src="/images/marketing/lolo/lolo-wordmark-evergreen.svg" alt="LoLo">
                <span>Investor room</span>
            </a>
        </div>
    </header>
    <main class="container">
        <section class="access panel">
            <div class="cover">
                <div class="cover-copy"><h2>A better way to<br>care at home.</h2></div>
            </div>
            <div class="access-body">
                <div class="kicker">LoLo Care · Professional investors</div>
                @if ($errors->any())
                    <p class="error" role="alert">{{ $errors->first() }}</p>
                @endif
                @if ($investorStatus === 'pending')
                    <h1>Request received.</h1>
                    <p>We’ve verified your email. The LoLo team will review your request and email you a link if you’re approved.</p>
                    <a class="btn primary full" href="{{ route('investors.room', $room) }}">Check access</a>
                @elseif ($investorStatus === 'declined')
                    <h1>Access declined.</h1>
                    <p>The team has declined your request for this round.</p>
                @elseif ($challenge)
                    <h1>Check your email.</h1>
                    <p>Enter the six-digit code we sent you. It expires in {{ \App\Mail\Fundraising\InvestorAccessCode::MINUTES }} minutes.</p>
                    <form method="post" action="{{ route('investors.access.verify', $room) }}">
                        @csrf
                        <label>Verification code
                            <input name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" autofocus required>
                        </label>
                        <button class="btn primary full" type="submit">Verify email</button>
                    </form>
                @else
                    @if (! $open)
                        <h1>Round closed</h1>
                        <p>Approved investors can still view this round. Enter your email to receive a verification code.</p>
                    @elseif ($returning)
                        <h1>Welcome back.</h1>
                        <p>Enter the email you used to request access. We’ll send a one-time code to that inbox. Only approved investors can enter this round.</p>
                    @else
                        <h1>Request access</h1>
                        <p>Explore LoLo’s progress and our current round. We’ll verify your email before our team reviews your request.</p>
                    @endif
                    <form method="post" action="{{ route('investors.access.send', $room) }}">
                        @csrf
                        @unless ($returning)
                            <label>Full name
                                <input name="name" autocomplete="name" maxlength="120" required>
                            </label>
                        @endunless
                        <label>Email address
                            <input name="email" type="email" autocomplete="email" maxlength="254" required>
                        </label>
                        <button class="btn primary full" type="submit">{{ $returning ? 'Send verification code' : 'Request access' }}</button>
                    </form>
                    @if ($open)
                        <a class="text-link" href="{{ route('investors.room', $returning ? $room : $room + ['returning' => 1]) }}">
                            {{ $returning ? 'Request new access' : 'Already requested? Check access' }}
                        </a>
                    @endif
                @endif
                @if ($challenge || $investorStatus)
                    <form method="post" action="{{ route('investors.logout', $room) }}">
                        @csrf
                        <button class="text-link" type="submit">{{ $challenge ? 'Start over' : 'Use a different email' }}</button>
                    </form>
                @endif
            </div>
        </section>
    </main>
</body>
</html>
