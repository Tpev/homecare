import { button, icon } from './week.js';

// The full image also provides a text reference for players using a screen reader.
const scenes = [
    'Seagull in the sky', 'Lighthouse lantern', 'Cottage roof',
    'Sailboat at sea', 'Lighthouse base and fence', 'Cottage and flowers',
];
const positions = ['Top left', 'Top middle', 'Top right', 'Bottom left', 'Bottom middle', 'Bottom right'];
const photo = `<img src="/memories/art/postcard.webp" class="postcard-photo" alt="${scenes.map((scene, i) => `${positions[i]}, ${scene}.`).join(' ')}">`;

function postcard(root, frame, finish) {
    const pieces = [4, 2, 0, 5, 3, 1];
    let first = null;
    let placements = 0;
    frame(`
        <h1>Restore the postcard</h1>
        <p>Tap two pieces to swap them. Tap the same piece again to cancel.</p>
        <div class="postcard" role="group" aria-label="Seaside postcard pieces">
            ${pieces.map((_, i) => `<button data-piece="${i}">${icon('check')}</button>`).join('')}
        </div>
        <div class="count" role="status"></div>
        <details>
            <summary>Peek at the whole picture</summary>
            ${photo}
        </details>
        <details>
            <summary>Need help?</summary>
            <p>We can place a piece for you. This uses 10 bonus points.</p>
            ${button('place', 'Place a piece', 'secondary')}
        </details>
    `, true);
    const tiles = root.querySelectorAll('[data-piece]');
    const status = root.querySelector('.count');
    const help = root.querySelector('[data-action="place"]');

    function draw() {
        let correct = 0;
        tiles.forEach((tile, i) => {
            const piece = pieces[i];
            const matched = i === piece;
            if (matched) correct++;
            tile.style.backgroundPosition = `${(piece % 3) * 50}% ${Math.floor(piece / 3) * 100}%`;
            tile.setAttribute('aria-label', `${positions[i]}, ${scenes[piece]}${matched ? ', in place' : ''}`);
            tile.setAttribute('aria-pressed', first === i);
            tile.disabled = matched;
        });
        if (correct === pieces.length) {
            finish(60 - placements * 10, 'Your seaside postcard is complete.', photo);
            return;
        }
        status.textContent = first === null ? `${correct} of 6 pieces in place` : `${positions[first]} selected. Pick another piece.`;
    }

    function swap(a, b) {
        [pieces[a], pieces[b]] = [pieces[b], pieces[a]];
        first = null;
        draw();
    }

    tiles.forEach((tile, i) => {
        tile.onclick = event => {
            if (first === null || first === i) {
                first = first === i ? null : i;
                draw();
            } else {
                swap(first, i);
                if (event.detail === 0 && tile.disabled) root.querySelector('[data-piece]:enabled')?.focus();
            }
        };
    });
    help.onclick = () => {
        const slot = pieces.findIndex((value, i) => i !== value);
        placements++;
        help.closest('details').open = false;
        swap(slot, pieces.indexOf(slot));
        root.querySelector('[data-piece]:enabled')?.focus();
    };
    draw();
}

export { postcard };
