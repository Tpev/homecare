import { button, icon } from './week.js';
import { artwork } from './assets.js';

const positions = ['Top left', 'Top middle', 'Top right', 'Bottom left', 'Bottom middle', 'Bottom right'];

function postcard(root, frame, finish, { pieces: initial, title, scenes, image }) {
    // The full image also provides a text reference for players using a screen reader.
    const src = artwork(image);
    const photo = `<img src="${src}" class="postcard-photo" alt="${scenes.map((scene, i) => `${positions[i]}, ${scene}.`).join(' ')}">`;
    const aspect = image === 'postcard' ? '226 / 209' : '2 / 3';
    const pieces = [...initial];
    const proof = [];
    let first = null;
    let placements = 0;
    frame(`
        <h1>${title}</h1>
        <p>Tap two pieces to swap them. Tap the same piece again to cancel.</p>
        <div class="postcard" role="group" aria-label="${title} postcard pieces"
            style="--picture:url('${src}');--piece-aspect:${aspect}">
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
            finish(60 - placements * 10, 'Your postcard is complete.', photo, proof);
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
                proof.push([first, i]);
                swap(first, i);
                if (event.detail === 0 && tile.disabled) root.querySelector('[data-piece]:enabled')?.focus();
            }
        };
    });
    help.onclick = () => {
        const slot = pieces.findIndex((value, i) => i !== value);
        placements++;
        proof.push(null);
        help.closest('details').open = false;
        swap(slot, pieces.indexOf(slot));
        root.querySelector('[data-piece]:enabled')?.focus();
    };
    draw();
}

export { postcard };
