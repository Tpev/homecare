import { artwork } from './assets.js';

function icon(id) {
    return `<svg aria-hidden="true"><use href="#${id}"/></svg>`;
}

function art(name, className = '') {
    return `<img class="${className}" alt="" src="${artwork(name)}">`;
}

function button(action, label, style = 'primary', disabled = false) {
    return `<button class="${style}" data-action="${action}" ${disabled ? 'disabled' : ''}>${label}</button>`;
}

export { icon, art, button };
