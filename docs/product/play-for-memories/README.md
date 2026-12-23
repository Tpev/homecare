# Play for Memories by LoLo Care

[Play locally](http://127.0.0.1:8040/play-for-memories) · [Player profile](http://127.0.0.1:8040/play-for-memories#profile) · [Leaderboard](http://127.0.0.1:8040/play-for-memories#leaderboard) · [Archive](http://127.0.0.1:8040/play-for-memories#archive)

Play for Memories is a free daily game supporting Alzheimer’s awareness. Each game starts with a short [health tip](../../../resources/memories/health.php) and a link to its source. The tips draw on 51 public resources including the [Alzheimer’s Association](https://www.alz.org/help-support/brain_health/10-healthy-habits-for-your-brain) and the [CDC](https://www.cdc.gov/sleep/about/index.html). They’re general educational prompts. The Association has not reviewed the collection. Listen reads the tip on supported devices. There is no countdown. Players can give through the [Association’s donation page](https://www.alz.org/get-involved-now/donate).

## Daily play

All players have the same challenge from midnight to midnight in America/New_York. The first rotation begins December 21, 2026. The schedule uses calendar dates, including through daylight saving changes. The server checks the game and date on both start and finish. The archive is a read-only record of previous dates and the player’s own results. An unfinished game closes at midnight. The test router that simulates dates only runs under the Playwright CLI server.

The [ten game types](../../../config/memories.php) rotate through December 20, 2027. On day 366 the 365-day collection starts again. The first five games appear 37 times each and the others 36 times each. The server selects a [daily puzzle and tip](../../../app/Services/MemoryPuzzles.php) from the [content files](../../../resources/memories/). Game instructions and individual objects recur, while each day's problem and tip are unique.

The year includes 111 word puzzles, 111 history questions and 108 questions about 36 original stories. The other games include 37 shopping lists, 37 matching boards, 111 store totals, 108 word groups, 108 gardens, 108 historical timelines and 36 [illustrated postcards](year-artwork.md). The annual tests check question text independently of answer order, word combinations, group membership, market solutions, garden symmetry and postcard artwork.

| Game | Activity | How to earn the 60 game points in addition to the 40 completion points |
| --- | --- | --- |
| The Shopping List | Recall five groceries | 12 per correct item |
| Word Links | Choose a word that fits three clues | 20 per round |
| Back in Time | Answer three history questions | 20 per answer |
| Perfect Pairs | Find six pairs | Start at 60 and lose 10 per miss after three free misses |
| The Corner Store | Find two items that total the target price | 20 per exact basket |
| Story Time | Read or listen to a story and recall details | 20 per answer |
| Common Ground | Group nine words into trios | 20 per group solved without revealing |
| Bee Trail | Visit each flower and reach the hive | 20 per garden solved without revealing |
| Time Machine | Place three milestones in order | 20 per correct timeline |
| Postcard Puzzle | Reassemble a six-piece illustration | Start at 60 and lose 10 per assisted placement |

The server scores submitted answers and moves. A player can retry today’s game. Only the highest game score counts. The browser has the current puzzle data for immediate feedback and hints. Treat the results as friendly competition and keep prizes or financial commitments separate.

Each consecutive completed day adds two points to the daily streak bonus up to ten. Six perfect days earn 100, 102, 104, 106, 108 and 110 points. Further consecutive days earn up to 110 per day. A missed day restarts the bonus at zero. Streaks continue across month boundaries.

**This month** adds the best scores and earned streak bonuses for the current Eastern calendar month. **Global** covers all dates. Both boards include only listed accounts. Identical totals share a rank.

## Players and privacy

Guest progress is stored on the server. An encrypted, HTTP-only cookie scoped to the game identifies the browser. Deleting cookies loses access to guest results. An email and a six-digit code create or open a player account independently of LoLo care accounts. Codes expire in ten minutes or after five failed attempts. New sign-ups retain their guest history. Existing accounts keep their better result for today and their own streak history when a guest signs in.

Registration is private by default. A player can choose a nickname and avatar, opt into both public boards, hide their ranking, sign out, or permanently delete their game profile and results. Public rankings expose the nickname, avatar, days, rank and points. The Laravel scheduler runs `memories:prune` daily to clear expired codes, sessions and abandoned guest accounts. Guest sessions have a rolling 180-day lifetime. The former demo board and browser-reported scores do not enter the competition.

## Admin reporting

Open [All users](https://carelolo.com/admin/play-for-memories?period=all&view=users) for a searchable directory of Play for Memories accounts and guest browsers. Select a period to see users who visited or registered within those dates. Search by nickname or user ID and filter by account type and game activity. Each row shows the last visit, distinct challenges started and completed, points with streak bonuses and leaderboard visibility. Administrators can see the sign-in email under each registered user, including private profiles and accounts without a nickname. Guests have no email address. The overview and public leaderboards omit email addresses.

[Activity report](http://127.0.0.1:8040/admin/play-for-memories) requires a LoLo administrator. Choose today, seven days, thirty days or all time. Results are grouped by game and date. A visitor is a guest browser or account opening the game. A player starts at least one puzzle. The completion rate divides completed player-days by started player-days. Replays are separate attempts. Scores and perfect games use the best result per day before the streak bonus. Account deletion and expired guest cleanup remove related records from the totals. Counts can include automated visits.

Invitations include Facebook, email, copy link, system sharing and Instagram. Instagram uses an on-device Story image with a link sticker added by the player. Results are optional and off by default. Channel counts cover at most one action per player per channel per day. Arrivals record the first supported tagged source that day. These measure interactions and visits. Donation clicks do not confirm payment, and share actions do not confirm delivery.

## Search and launch

The canonical URL and all invitation links point to [carelolo.com/play-for-memories](https://carelolo.com/play-for-memories). Check that the release is available there before inviting others. The server renders the daily game description, campaign explanation, questions and answers, structured data and social metadata. The page uses a [1200 × 630 social card](../../../public/memories/art/share.jpg). [Illustration sources](illustrations.md) are documented separately. LoLo referral links carry campaign tags without player details.

The game is discoverable by default. Family and caregiver footers, the XML sitemap and LoLo’s machine-readable guide link to the public game. The leaderboard and game APIs stay excluded from search. To return to an unlisted preview set `MEMORIES_DISCOVERABLE=false` and refresh the Laravel configuration cache.

Production uses the existing Laravel database, migrations, mail transport, cache, sessions and scheduler. The leaderboard uses SQL window functions. Verify the configured mail transport with an approved test inbox before launch. The game uses static browser modules and needs no additional build.

## Local preview

Run from the repository root in PowerShell. Use a separate SQLite database and in-memory mail. The shared mail listener needs the normal application migrations.

```powershell
$env:APP_ENV='local'
$env:APP_URL='http://127.0.0.1:8040'
$env:DB_CONNECTION='sqlite'
$env:DB_URL=''
$env:DB_DATABASE=(Join-Path $PWD 'database/play-for-memories-local.sqlite')
if (!(Test-Path -LiteralPath $env:DB_DATABASE)) { New-Item -ItemType File -Path $env:DB_DATABASE }
$env:SESSION_DRIVER='file'
$env:SESSION_COOKIE='memories_local_session'
$env:CACHE_STORE='file'
$env:MAIL_MAILER='array'
$env:QUEUE_CONNECTION='sync'
$env:MEMORIES_PREVIEW_CODES='true'
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8040 --tries=1 --no-reload
```

The preview shows the sign-in code on screen only in the local or Playwright environment with the in-memory mailer and explicit preview flag. Use a test address. Run tests from a fresh shell with the repository’s normal test settings.

## Review the year offline

Run `php scripts/qa/memory-year.php` and open [Year-in-Review.html](../../../outputs/play-for-memories/Year-in-Review.html) in a browser. Search for a date or phrase, filter by game, play a challenge and expand its answer key. This local file includes every future puzzle and solution. Keep it outside the public directory. It uses the same game modules and images as the app and makes no requests to save scores. Regenerate it after content changes.

## Daily social posts

After rebuilding the review copy, run `node scripts/qa/memory-social.mjs` with Playwright Chromium installed. Use `--sample` for a short preview. The full run writes `outputs/play-for-memories/Charles/index.html`, a CSV posting calendar and three dated image folders. Each date has an in-game screenshot, a 1080 × 1350 feed image and a 1080 × 1920 Story. The script opens two different cards on matching days and leaves answer feedback hidden. Send the entire Charles folder together so the calendar can find its images. Only use the matching Eastern date once the public game is live.

## Verification

```powershell
php artisan test tests/Feature/PlayForMemoriesTest.php tests/Feature/MemoryAccountTest.php tests/Feature/MemoryReportTest.php tests/Unit/MemoryScoringTest.php tests/Unit/MemoryYearTest.php
php scripts/qa/memory-year.php
node scripts/qa/check-memory-year.mjs
npx.cmd playwright test --config playwright.play-for-memories.config.ts
php artisan test tests/Feature/Deployment/AtomicDeploymentScriptTest.php
```
