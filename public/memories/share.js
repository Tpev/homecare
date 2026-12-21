function loadImage(src) {
    return new Promise((resolve, reject) => {
        const image = new Image();
        image.onload = () => resolve(image);
        image.onerror = reject;
        image.src = src;
    });
}

// Keep the story on the device. Only the player decides whether to include a result.
async function storyImage({ title, score, streak, address }) {
    const [meadow, logo, flower] = await Promise.all([
        loadImage('/memories/art/hero-8.webp'),
        loadImage('/images/marketing/lolo/lolo-wordmark-evergreen.svg'),
        loadImage('/memories/flower.svg'),
        document.fonts.load('700 110px "Source Serif"'),
        document.fonts.load('600 64px Inter'),
    ]);
    const canvas = document.createElement('canvas');
    canvas.width = 1080;
    canvas.height = 1920;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ffebb6';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(meadow, 540, 0, 622.5, 415, 0, 1200, 1080, 720);
    const sky = ctx.createLinearGradient(0, 1200, 0, 1280);
    sky.addColorStop(0, '#ffebb6');
    sky.addColorStop(1, 'rgba(255,235,182,0)');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 1200, 1080, 80);
    const ink = '#23483f';
    const violet = '#51248e';
    ctx.textAlign = 'center';
    const line = (text, font, y, color = ink, x = 540) => {
        ctx.fillStyle = color;
        ctx.font = font;
        ctx.fillText(text, x, y, 960);
    };
    ctx.drawImage(logo, 420, 210, 240, 82);
    ctx.drawImage(flower, 743, 385, 110, 110);
    line('Play for', '700 146px "Source Serif", serif', 489, ink, 465);
    line('Memories', '700 146px "Source Serif", serif', 632);
    line('A free daily game for Alzheimer’s awareness', '600 44px Inter, sans-serif', 711);
    line(title, '600 58px Inter, sans-serif', 835, violet);
    const result = score !== null;
    line(result ? `I scored ${score} points!` : 'Play with me today!', '700 86px "Source Serif", serif', 934);
    if (result && streak > 1) line(`I’ve played ${streak} days in a row. Join me!`, '600 46px Inter, sans-serif', 1002);
    ctx.fillStyle = violet;
    ctx.beginPath();
    if (ctx.roundRect) ctx.roundRect(45, 1045, 990, 117, 60);
    else ctx.rect(45, 1045, 990, 117);
    ctx.fill();
    line(address, '600 45px Inter, sans-serif', 1118, '#fff');
    return new Promise((resolve, reject) => canvas.toBlob(
        blob => blob ? resolve(blob) : reject(), 'image/jpeg', 0.92,
    ));
}

export function shareInvite({ score = null, streak = 0, title, track }) {
    const dialog = document.getElementById('share-invite');
    const get = id => dialog.querySelector('#' + id);
    const picker = get('invite-picker');
    const story = get('invite-story');
    const personal = get('invite-score');
    const message = get('invite-message');
    const address = get('invite-address');
    const status = get('invite-status');
    const canonical = new URL(document.querySelector('link[rel="canonical"]').href);
    const link = channel => {
        const url = new URL(canonical.pathname, canonical.origin);
        url.search = new URLSearchParams({ utm_source: channel, utm_medium: 'share', utm_campaign: 'play_for_memories' });
        return url.href;
    };
    const subject = 'Play for Memories with me today';
    function updateMessage() {
        const result = personal.checked
            ? `I scored ${score} points in ${title}!${streak > 1 ? ` I’ve played ${streak} days in a row.` : ''} `
            : `Today’s challenge is ${title}. `;
        message.textContent = result + 'Will you play with me to raise awareness of Alzheimer’s?';
        const body = message.textContent + '\r\n\r\n' + link('email');
        get('invite-email').href = `mailto:?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;
    }

    function notice(text) {
        status.textContent = text;
        address.hidden = true;
        if (text) status.scrollIntoView({ block: 'nearest' });
    }
    async function copy(channel) {
        address.value = link(channel);
        try {
            await navigator.clipboard.writeText(address.value);
            notice('Link copied. Paste it into your message.');
        } catch {
            notice('Select and copy the link below.');
            address.hidden = false;
            address.focus();
            address.select();
        }
        track(channel);
    }
    async function share(data, channel) {
        try {
            await navigator.share(data);
            track(channel);
        } catch (error) {
            if (error.name !== 'AbortError') notice('Sharing is unavailable. Try copying the link.');
        }
    }

    let preview;
    let generation = 0;
    function reset() {
        generation++;
        if (preview) URL.revokeObjectURL(preview);
        preview = null;
        get('story-image').removeAttribute('src');
        get('story-save').removeAttribute('href');
        get('story-share').onclick = null;
        notice('');
        picker.hidden = false;
        story.hidden = true;
        dialog.setAttribute('aria-labelledby', 'invite-title');
    }
    get('invite-instagram').onclick = async () => {
        const request = ++generation;
        notice('');
        picker.hidden = true;
        story.hidden = false;
        dialog.setAttribute('aria-labelledby', 'story-title');
        get('story-ready').hidden = true;
        const loading = get('story-loading');
        loading.textContent = 'Preparing your image…';
        loading.hidden = false;
        get('invite-back').focus();
        try {
            const blob = await storyImage({ score: personal.checked ? score : null, title, streak, address: canonical.host + canonical.pathname });
            if (!dialog.open || story.hidden || request !== generation) return;
            preview = URL.createObjectURL(blob);
            const image = get('story-image');
            image.src = preview;
            image.alt = 'Play for Memories. ' + message.textContent;
            get('story-save').href = preview;
            get('story-save').onclick = () => track('instagram');
            loading.hidden = true;
            get('story-ready').hidden = false;
            const button = get('story-share');
            button.hidden = true;
            if (navigator.share && navigator.canShare) {
                const files = [new File([blob], 'Play-for-Memories.jpg', { type: blob.type })];
                button.hidden = !navigator.canShare({ files });
                button.onclick = () => share({ files }, 'instagram');
            }
        } catch {
            if (request === generation) loading.textContent = 'The image couldn’t load. You can still invite friends with the link.';
        }
    };
    get('invite-back').onclick = () => { reset(); get('invite-instagram').focus(); };
    get('invite-device').hidden = !navigator.share;
    get('invite-device').onclick = () => share({ title: subject, text: message.textContent, url: link('native') }, 'native');
    get('invite-copy').onclick = () => copy('copy');
    get('story-copy').onclick = () => copy('instagram');
    get('invite-facebook').href = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(link('facebook'));
    get('invite-facebook').onclick = () => track('facebook');
    get('invite-email').onclick = () => track('email');
    personal.checked = false;
    personal.onchange = updateMessage;
    get('invite-options').hidden = score === null;
    updateMessage();
    dialog.onclose = reset;
    dialog.showModal();
    get('invite-title').focus();
}
