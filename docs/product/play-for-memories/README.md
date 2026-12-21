# Play for Memories by LoLo Care • Ten-day demo

The [LoLo demo](https://carelolo.com/play-for-memories) is public by direct link. It stays out of site navigation and the sitemap and asks search engines to skip indexing. Anyone can forward the link. The first visit starts a ten-day rotation shared by all players in the application time zone. All ten games are available throughout the demo. Personal bests from the earlier seven-day version carry over.

[Open the local game](http://127.0.0.1:8037/play-for-memories) or use the local day links below for testing.

## The ten games

Each day opens with an animated flower and a short health tip. Players can start immediately, read at their own pace or use Listen on supported browsers. The tips draw on the Alzheimer’s Association’s [10 Healthy Habits for Your Brain](https://www.alz.org/help-support/brain_health/10-healthy-habits-for-your-brain). They are draft campaign copy for review.

Finishing a game earns **40 points** and one flower. The table shows how to earn the remaining 60 points. There’s no timer, and peeking at a list or rereading a story is free.

| Day | What the player does | Daily health tip | Bonus |
| --- | --- | --- | --- |
| [1 · The Shopping List](http://127.0.0.1:8037/play-for-memories#day-1) | Study five groceries, then pick them from nine illustrated choices. | Pick a vegetable in a color you rarely put on your plate. Try it in a favorite soup or salad. | 12 per correct item |
| [2 · Word Links](http://127.0.0.1:8037/play-for-memories#day-2) | Find the word that completes three clues such as **___shine**, **___flower** and **___burn**. Play three rounds. | Learn a greeting in another language and use it with a friend. | 20 per correct round |
| [3 · Back in Time](http://127.0.0.1:8037/play-for-memories#day-3) | Name a 1938 radio drama, the Apollo 11 lunar lander and a pocket music player from 2001. | Move to a favorite song in a way that feels comfortable, even from a chair. | 20 per correct answer |
| [4 · Perfect Pairs](http://127.0.0.1:8037/play-for-memories#day-4) | Turn over 12 cards to find six pairs. Mismatches stay face up until the next tap. | Try a little screen-free time before bed with a book or quiet music. | Start with 60. After three free misses, use 10 per miss, down to zero. |
| [5 · The Corner Store](http://127.0.0.1:8037/play-for-memories#day-5) | Choose two groceries to spend exactly $3, then $10, then $12. | Buckle up on every ride, including short trips. | 20 per exact total |
| [6 · Story Time](http://127.0.0.1:8037/play-for-memories#day-6) | Read or listen to *Through the Garden Fence*. Recall the surprise Alma found, the note and what she sent back. | Check your library’s classes for something you’d like to learn. | 20 per correct answer |
| [7 · Common Ground](http://127.0.0.1:8037/play-for-memories#day-7) | Sort nine words into three trios. Request a hint or reveal a group to continue. | Ask your care provider what your blood pressure reading means for you. | 20 per group solved without revealing it |
| [8 · Bee Trail](http://127.0.0.1:8037/play-for-memories#day-8) | Guide a bee through three gardens. Visit every flower before the hive without crossing your own trail. | Water a few pots or tend a windowsill garden at your own pace. | 20 per garden solved without a reveal. Undo and restart are free. |
| [9 · Time Machine](http://127.0.0.1:8037/play-for-memories#day-9) | Put three milestones in order in each of three rounds about flight, music and famous landmarks. | Clear trip hazards from your path to the bathroom. | 20 per correct timeline |
| [10 · Postcard Puzzle](http://127.0.0.1:8037/play-for-memories#day-10) | Swap six pieces to restore a seaside postcard. Correct pieces stay put. | Try sketching something you can see from a window. | Start with 60. Each assisted placement uses 10. Peeks and swaps are free. |

## Answer key for reviewers

1. **The Shopping List** — Apple, bread, milk, carrots and cheese.
2. **Word Links** — Sun, book and light.
3. **Back in Time** — [The War of the Worlds](https://blogs.loc.gov/loc/2016/10/lcm-page-from-the-past-war-of-the-worlds/), [Eagle](https://www.nasa.gov/history/55-years-ago-apollo-11s-one-small-step-one-giant-leap/) and [iPod](https://www.apple.com/newsroom/2001/10/23Apple-Presents-iPod/).
4. **Perfect Pairs** — Numbering the cards from the top left across each row, match 1 with 8, 2 with 10, 3 with 5, 4 with 11, 6 with 9 and 7 with 12.
5. **The Corner Store** — Apple and bread, milk and cheese, eggs and grapes.
6. **Story Time** — A blue teacup, “Your turn.” and cherry tomatoes.
7. **Common Ground** — Teeth connect comb, saw and zipper. Necks connect shirt, guitar and bottle. Faces connect clock, coin and dice.
8. **Bee Trail** — Sample routes, one per garden. Start with right, right, down, left, down, right. For the second garden, move up three, right three, down, left, down, right, down. For the last, move up twice, left, down three, right three, up three, left, down.
9. **Time Machine** — Hot air balloon, Wright Flyer, space shuttle. Cassette Walkman, portable CD player, mobile Spotify. Eiffel Tower, Golden Gate Bridge, Sydney Opera House. [Dates and references](../../../public/memories/timeline.js).
10. **Postcard Puzzle** — Number the pieces 1 to 6 in reading order. Swap 1 with 3, 2 with 6, 3 with 6, 4 with 5, then 5 with 6.

## Progress and donations

The browser keeps the highest score per game. Four correct groceries earn 88 points. Replaying and finding only three earns 76 for the attempt and keeps 88 as the day’s best. The five highest daily scores count toward a maximum of 500. Ties share a rank.

The [leaderboard](https://carelolo.com/play-for-memories#leaderboard) is optional. Join after playing by picking a nickname. Anyone with the link can see the nickname, total points and number of days completed. The server stores daily bests for opted-in players, identifies the browser with a cookie and expires entries after 30 days without updates. Leaving removes the entry and preserves personal bests on this device. A separate browser profile can join as a second player.

The donation button opens a confirmation screen linking to the [Association’s official donation page](https://www.alz.org/get-involved-now/donate). No sponsored contribution is assumed, and the game collects no payments. Game scores are for entertainment.

## LoLo referrals

The official LoLo wordmarks and the Explore LoLo Care button open [carelolo.com](https://carelolo.com/) in a new tab. They use `utm_source=play_for_memories`, `utm_medium=referral` and `utm_campaign=alz_awareness`. The `utm_content` value identifies the placement as `header_logo`, `footer_logo`, `footer` or `game_results`. No nickname, score or health data is included. The donation link goes directly to the Alzheimer’s Association without these tags.

## Running locally

From the repository root in PowerShell with Laravel configured for the local environment, run the following if the preview server has stopped.

```powershell
$env:SESSION_DRIVER='file'
$env:CACHE_STORE='file'
$env:SESSION_COOKIE='memories_preview_session'
php artisan serve --host=127.0.0.1 --port=8037 --tries=1 --no-reload
```

The game serves static [browser modules](../../../public/memories/) directly. No Vite build or database migration is needed. Each environment keeps its own leaderboard in private Laravel storage. The board accepts browser-reported scores and is unsuitable for prizes or financial commitments.

```powershell
php artisan test tests/Feature/PlayForMemoriesTest.php
npx.cmd playwright test --config playwright.play-for-memories.config.ts
php artisan test tests/Feature/Deployment/AtomicDeploymentScriptTest.php
```

[Artwork and generation prompts](illustrations.md)
