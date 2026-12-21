<dialog id="share-invite" aria-labelledby="invite-title">
    <form method="dialog">
        <button class="close" aria-label="Close invitation"><svg aria-hidden="true"><use href="#close"/></svg></button>
    </form>
    <div id="invite-picker">
        <h2 id="invite-title" tabindex="-1">Invite a friend</h2>
        <p>Send today’s free challenge to someone you’d like to play with. They can play as a guest.</p>
        <div class="invite-preview">
            <img src="/memories/art/day-8.webp" alt="" width="68" height="68" loading="lazy">
            <p id="invite-message"></p>
        </div>
        <label id="invite-options" hidden>
            <input id="invite-score" type="checkbox">
            <span>Include my result in the message and story image</span>
        </label>
        <button type="button" class="primary" id="invite-device" hidden>
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 15V3m-5 5 5-5 5 5M6 11H4v10h16V11h-2"/></svg>
            Share from this device
        </button>
        <div class="invite-actions">
            <button type="button" id="invite-copy">
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg>
                Copy link
            </button>
            <a id="invite-email">
                <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="2" y="4" width="20" height="16" rx="3"/><path d="m3 6 9 7 9-7"/></svg>
                Email
            </a>
            <a id="invite-facebook" target="_blank" rel="noopener noreferrer">
                <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="11.5" stroke="none" fill="#1764d5"/><path d="M13.9 23.5v-9h3l.5-3.5h-3.5V9c0-1.6.7-2 2-2h1.7V3.9a20 20 0 0 0-2.9-.2c-3.1 0-4.9 1.8-4.9 5.2V11H7v3.5h2.8v9Z" fill="white" stroke="none"/></svg>
                Facebook
            </a>
            <button type="button" id="invite-instagram">
                <svg aria-hidden="true" viewBox="0 0 24 24" stroke="#b12a74"><rect x="2" y="2" width="20" height="20" rx="6"/><circle cx="12" cy="12" r="4.6"/><circle cx="18" cy="6" r="1.3" stroke="none" fill="#b12a74"/></svg>
                Instagram
            </button>
        </div>
        <p class="invite-caption">Facebook and Copy link share just the game link.</p>
    </div>
    <section id="invite-story" hidden>
        <button type="button" id="invite-back" class="link">
            <svg aria-hidden="true"><use href="#back"/></svg> All options
        </button>
        <h2 id="story-title">Instagram story</h2>
        <p id="story-loading" role="status">Preparing your image…</p>
        <div id="story-ready" hidden>
            <div class="invite-image">
                <img id="story-image" width="108" height="192" alt="">
                <div>
                    <p>Save the image and add it to your Instagram story.</p>
                    <a class="secondary" id="story-save" download="Play-for-Memories.jpg">Save image</a>
                </div>
            </div>
            <button type="button" class="primary" id="story-share" hidden>Share image</button>
        </div>
        <p>Copy the game link and paste it into a link sticker so friends can play.</p>
        <button type="button" class="secondary" id="story-copy">Copy game link</button>
    </section>
    <p id="invite-status" role="status"></p>
    <input id="invite-address" type="text" readonly hidden aria-label="Game link to copy">
</dialog>
