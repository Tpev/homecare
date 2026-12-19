// The week and the quotes are estimates supplied by the family. No rates, prescribed
// hours, or insurance payments are inferred from a diagnosis or a postal code.
const days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const periods = { morning: 'Morning', afternoon: 'Afternoon', evening: 'Evening', night: 'Overnight' };
const kinds = {
    hands: 'Hands-on help',
    reminder: 'Reminder or check-in',
    ride: 'Transportation',
    standby: 'Scheduled supervision',
    skilled: 'Skilled care',
    response: 'Unpredictable help',
};
const coverage = {
    open: 'No one yet',
    check: 'Offered, still to confirm',
    family: 'Unpaid help confirmed',
    paid: 'Paid service confirmed',
};
const labels = { open: 'Open', check: 'Ask', fragile: 'Solo', covered: 'Set' };
const suggestions = {
    bathing: ['Bathing or dressing', 'hands'],
    mobility: ['Getting up or moving', 'hands'],
    meals: ['Meal preparation', 'hands'],
    food: ['Help at meals', 'hands'],
    night: ['Overnight response', 'response', 'night'],
    medicines: ['Medicine reminder', 'reminder'],
    driving: ['Ride and return trip', 'ride'],
    skilled: ['Skilled visit', 'skilled'],
    upkeep: ['Household chores', 'hands'],
    network: ['Check-in', 'reminder'],
    routines: ['Help with a routine', 'standby'],
    purpose: ['Ride to an activity', 'ride'],
    dependents: ['Help with dependents', 'standby'],
};
const maxTasks = 30;
const fields = {
    base: ['Current monthly total ($)', 1000000],
    limit: ['Monthly spending limit ($)', 1000000],
    rate: ['Hourly rate ($)', 10000],
    highRate: ['Higher rate, if any ($)', 10000],
    minimum: ['Minimum hours per visit', 24],
    highMinimum: ['Longer minimum, if any', 24],
    residence: ['Base monthly fee ($)', 1000000],
    extras: ['Other monthly costs ($)', 1000000],
    repairs: ['Home changes ($)', 1000000],
    move: ['Move and deposits ($)', 1000000],
};

function amount(value, max, min = 0, whole = false) {
    if (typeof value === 'string' && /^\d{1,7}(?:\.\d{1,2})?$/.test(value)) value = Number(value);
    if (!Number.isFinite(value) || value < min || value > max || (whole && !Number.isInteger(value))) return null;
    return Math.round(value * 100) / 100;
}

const text = (value, max) => typeof value === 'string'
    ? value.replace(/[\u0000-\u001f\u007f-\u009f\u202a-\u202e\u2066-\u2069]/g, '').slice(0, max) : '';
const option = (choices, key, fallback) => typeof key === 'string' && Object.hasOwn(choices, key) ? key : fallback;

function normalizeTask(t) {
    return {
        name: text(t.name, 60),
        days: days.map((_, i) => i).filter(i => Array.isArray(t.days) && t.days.includes(i)),
        period: option(periods, t.period, ''),
        kind: option(kinds, t.kind, 'hands'),
        minutes: amount(t.minutes, 1440, 1, true),
        coverage: option(coverage, t.coverage, 'open'),
        helper: text(t.helper, 35),
        backup: text(t.backup, 35),
        hasBackup: t.hasBackup === true,
    };
}

export function normalizePlan(data) {
    const plan = {
        tasks: Array.isArray(data?.tasks) ? data.tasks.slice(0, maxTasks)
            .filter(v => v && typeof v === 'object' && !Array.isArray(v)).map(normalizeTask) : [],
    };
    for (const [key, [, max]] of Object.entries(fields)) plan[key] = amount(data?.[key], max);
    return plan;
}

const count = (n, phrase, ending = 's') => n + ' ' + phrase + (n === 1 ? '' : ending);
const money = n => n.toLocaleString('en-US', {style: 'currency', currency: 'USD', maximumFractionDigits: 2, minimumFractionDigits: 0});
const range = (pair, fmt) => fmt(pair[0]) + (pair[0] === pair[1] ? '' : ' to ' + fmt(pair[1]));
const duration = minutes => {
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return (h > 0 ? h + ' hr' : '') + (h && m ? ' ' : '') + (m || !h ? m + ' min' : '');
};
const confirmed = t => t.coverage === 'family' || t.coverage === 'paid';
const group = t => t.helper.trim().toLowerCase() || t.coverage;
const backed = t => t.hasBackup && t.backup.trim() && group(t) !== t.backup.trim().toLowerCase();
const status = t => confirmed(t) ? (backed(t) ? 'covered' : 'fragile') : t.coverage;
const scheduled = t => t.days.length && t.period;
const timed = t => t.kind !== 'response';
const priced = t => timed(t) && t.kind !== 'skilled' && t.kind !== 'ride';
const windows = tasks => tasks.reduce((sum, t) => sum + t.days.length, 0);

// Test each named helper (or unnamed service group) for every consecutive pair of days.
// Count only newly lost coverage, not already open visits. Sunday rolls into Monday.
function contingency(tasks) {
    const regular = tasks.filter(confirmed);
    const groups = new Set(regular.map(group));
    let worst = null;
    for (const id of groups) {
        const uncovered = regular.filter(t => group(t) === id && !backed(t));
        for (let day = 0; day < 7; day++) {
            const next = (day + 1) % 7;
            const affected = uncovered.filter(t => t.days.includes(day) || t.days.includes(next));
            const total = affected.reduce((n, t) => n + Number(t.days.includes(day)) + Number(t.days.includes(next)), 0);
            if (total > (worst?.total || 0)) worst = { day, next, total, affected };
        }
    }
    return worst;
}

// Each row on each selected day is one distinct visit. A missing duration or
// incomplete quote must never be treated as free care. Unknown costs stay null.
function quote(tasks, plan) {
    const included = tasks.filter(priced);
    const incomplete = included.some(t => !scheduled(t) || !t.minutes);
    const visits = incomplete ? null : windows(included);
    const high = plan.highRate ?? plan.rate;
    const longest = plan.highMinimum ?? plan.minimum;
    const issue = high < plan.rate || longest < plan.minimum;
    let billedHours = null;
    let monthly = null;
    if (visits === 0) {
        billedHours = monthly = [0, 0];
    } else if (visits !== null && plan.minimum !== null && !issue) {
        billedHours = [plan.minimum, longest].map(floor => included.reduce(
            (sum, task) => sum + Math.max(floor, task.minutes / 60) * task.days.length, 0));
        if (plan.rate !== null) {
            monthly = billedHours.map((h, i) => Math.round(h * [plan.rate, high][i] * 52 / 12 * 100) / 100);
        }
    }
    const total = plan.base !== null && monthly ? monthly.map(n => plan.base + n) : null;
    return {visits, issue, billedHours, monthly, total, excluded: tasks.length - included.length};
}

// Illustrate one alternative when the two estimates would otherwise be identical.
// The open visit stays on the calendar until a helper actually agrees.
function sharedVisit(plan) {
    const gaps = plan.tasks.filter(t => !confirmed(t));
    const task = gaps.find(t => priced(t) && scheduled(t) && t.minutes);
    if (!task) return null;
    const day = task.days.at(-1);
    const other = gaps.filter(t => t !== task);
    if (task.days.length > 1) other.push({ ...task, days: task.days.slice(0, -1) });
    const when = days[day] + ' ' + periods[task.period].toLowerCase();
    return {
        ...quote(other, plan),
        assumption: `What if a willing helper took one visit each week (${when})? Confirm first. The calendar has not changed.`,
    };
}

function candidateTasks(items) {
    const tasks = [];
    for (const { id, code, details = [], private: sensitive, status } of items) {
        if (sensitive || !['gap', 'help', 'urgent'].includes(status) || !Object.hasOwn(suggestions, id)) continue;
        const [name, kind, period] = suggestions[id];
        const task = { name, kind, period };
        const has = value => details.some(d => d.value === value);
        // Use explicit answers only. A suggested task never implies that help has been arranged.
        if (id === 'medicines' && code !== 'organized') continue;
        if (id === 'network' && has('Discuss privately first')) continue;
        if (id === 'food' && code !== 'assist') continue;
        if (id === 'night' && code === 'sleep') continue;
        if (id === 'upkeep' && code === 'repair') continue;
        if (id === 'mobility' && code === 'aid' && status === 'help') continue;
        if (id === 'purpose' && !has('Getting there')) continue;
        if (id === 'bathing' && code === 'prompt') task.kind = 'reminder';
        if (id === 'bathing' && code === 'nearby') task.kind = 'standby';
        if ((id === 'network' || id === 'bathing') && has('Daily')) task.days = days.map((_, i) => i);
        if (id === 'driving' && has('Return ride uncertain')) task.name = 'Ride home';
        if (id === 'meals') {
            if (has('Breakfast')) task.period = 'morning';
            if (has('Lunch')) task.period = 'afternoon';
            if (has('Dinner')) task.period = 'evening';
        }
        tasks.push(task);
    }
    return tasks;
}

export function planStats(state, items = []) {
    const plan = normalizePlan(state.plan);
    const rows = plan.tasks.filter(scheduled);
    const visits = windows(rows);
    const open = windows(rows.filter(t => status(t) === 'open'));
    const check = windows(rows.filter(t => status(t) === 'check'));
    const fragile = windows(rows.filter(t => status(t) === 'fragile'));
    const unplaced = plan.tasks.length - rows.length;
    const variable = windows(rows.filter(t => !timed(t)));
    const missing = windows(rows.filter(t => timed(t) && !t.minutes));
    const weeklyMinutes = rows.filter(timed).reduce((n, t) => n + t.days.length * (t.minutes || 0), 0);
    const reserve = contingency(rows);
    const fill = quote(plan.tasks.filter(t => !confirmed(t)), plan);
    const replace = quote(plan.tasks.filter(t => t.coverage !== 'paid'), plan);
    const summary = visits
        ? `${count(visits, 'support window')} this week. ` + [
            open && `${open} open`, check && `${check} to confirm`, fragile && `${fragile} without backup`,
            visits - open - check - fragile && `${visits - open - check - fragile} with backup`,
        ].filter(Boolean).join(' · ') + '.'
        : 'No support windows mapped yet.';
    const actions = [];
    if (open || check) {
        actions.push({
            id: 'plan-open', title: 'Confirm the open times',
            action: `Arrange help for ${count(open + check, 'unconfirmed window')} before the next one starts.`,
            why: 'An offer or a referral still needs an agreed start time and a helper who can do the task.',
            ask: 'Which days and times can you cover? What should we do if you are delayed?',
        });
    }
    if (reserve) {
        actions.push({
            id: 'plan-backup', title: 'Rehearse two days without help',
            action: `Line up a substitute for ${days[reserve.day]} and ${days[reserve.next]}.`,
            why: `${count(reserve.total, 'window')} could lose coverage if one helper is unavailable.`,
            ask: 'Who is willing, has access and knows the routine? Can we practice together?',
        });
    }
    if (unplaced || missing || (!visits && candidateTasks(items).length)) {
        actions.push({
            id: 'plan-verify', title: 'Complete the support calendar',
            action: 'Ask about the exact days, time of day and length of each visit.',
            why: 'Missing times can hide gaps between visits or on weekends.',
            ask: 'Looking back over the last week, when would extra help have made a difference?',
        });
    }
    if (plan.tasks.some(t => !confirmed(t) && priced(t)) || plan.rate !== null || plan.residence !== null) {
        actions.push({
            id: 'plan-quote', title: 'Ask for a written estimate',
            action: 'Compare the same week of help in each quote. Ask what is included and what costs extra.',
            why: 'Short visits may have a minimum charge. Nights and weekends may cost more.',
            ask: 'What would the first month and a typical month each cost, including fees?',
        });
    }
    return {
        visits, open, check, fragile, unplaced, variable, missing, weeklyMinutes, reserve, actions,
        fill, replace, billedHours: fill.billedHours, monthly: fill.monthly,
        summary: summary + (unplaced ? ` ${count(unplaced, 'task')} still to schedule.` : ''),
    };
}

function el(tag, cls, value) {
    const element = document.createElement(tag);
    if (cls) element.className = cls;
    if (value !== undefined) element.textContent = value;
    return element;
}
const block = cls => el('div', cls);
const line = message => el('p', 'awp-hint', message);
const section = title => el('h3', 'awp-heading', title);

function button(label, fn, cls = 'awp-button') {
    const control = el('button', cls, label);
    control.type = 'button';
    control.addEventListener('click', fn);
    return control;
}

function calendar(plan) {
    const table = el('table', 'awp-week');
    table.createCaption().textContent = 'Support by day and time';
    const header = table.createTHead().insertRow();
    for (const title of ['Time', ...days]) {
        const col = el('th', '', title.slice(0, 3));
        if (title === 'Time') col.textContent = title;
        col.scope = 'col';
        col.setAttribute('aria-label', title);
        header.append(col);
    }
    const body = table.createTBody();
    for (const [period, title] of Object.entries(periods)) {
        const row = body.insertRow();
        const label = el('th');
        const short = { morning: 'Morn.', afternoon: 'Aft.', evening: 'Eve.', night: 'Night' };
        label.append(el('span', 'awp-full', title), el('span', 'awp-short', short[period]));
        label.setAttribute('aria-label', title);
        label.scope = 'row';
        row.append(label);
        for (let day = 0; day < 7; day++) {
            const matches = plan.tasks.filter(t => t.period === period && t.days.includes(day));
            const key = Object.keys(labels).find(k => matches.some(t => status(t) === k));
            const cell = row.insertCell();
            const tile = el('span', key ? 'awp-' + key : 'awp-empty', key ? labels[key] : '–');
            if (key) tile.setAttribute('title', matches.map(t => kinds[t.kind] + ' · ' + labels[status(t)]).join('\n'));
            cell.append(tile);
        }
    }
    const wrap = block('awp-map');
    const legend = block('awp-legend');
    for (const [id, label] of Object.entries(labels)) {
        const pair = el('span');
        pair.append(el('b', 'awp-' + id, label), {
            open: 'No helper', check: 'To confirm', fragile: 'No backup', covered: 'With backup',
        }[id]);
        legend.append(pair);
    }
    wrap.append(table, legend, line('A dash means no entry. If visits overlap, the least covered one is shown.'));
    return wrap;
}

function taskTime(task) {
    if (!scheduled(task)) return 'Choose days and time';
    const when = task.days.length === 7 ? 'Every day' : task.days.map(d => days[d].slice(0, 3)).join(', ');
    const length = !timed(task) ? 'As needed' : task.minutes ? duration(task.minutes) : 'Length unknown';
    return [when, periods[task.period], length].join(' · ');
}

function detailsList(plan) {
    const list = el('ol', 'awp-entries');
    for (const [i, task] of plan.tasks.entries()) {
        const row = el('li');
        row.append(el('span', 'awp-index', String(i + 1).padStart(2, '0')));
        const info = block('awp-entry');
        info.append(el('strong', '', kinds[task.kind]));
        if (task.name) info.append(el('span', 'aw-private', ' · ' + task.name));
        info.append(el('p', '', taskTime(task)));
        const people = [task.helper && (confirmed(task) ? 'Helper is ' : 'Ask ') + task.helper,
            task.backup && (backed(task) && confirmed(task) ? 'Backup is ' : 'Check with ') + task.backup].filter(Boolean);
        if (people.length) info.append(el('p', 'aw-private', people.join(' · ')));
        const stamp = block('awp-stamp');
        stamp.append(el('b', 'awp-' + status(task), labels[status(task)]), el('small', '', coverage[task.coverage]));
        row.append(info, stamp);
        list.append(row);
    }
    return list;
}

function contingencyNote(stats) {
    const box = block('awp-contingency');
    box.append(el('h4', '', 'If a helper is away for 48 hours'));
    if (stats.reserve) {
        const { day, next, total, affected } = stats.reserve;
        box.append(el('p', '', `Between ${days[day]} and ${days[next]}, losing one helper could leave ${count(total, 'more window')} uncovered.`));
        const names = affected.map(t => t.name.trim() || kinds[t.kind]);
        box.append(el('p', 'aw-private', (affected[0].helper.trim() || coverage[affected[0].coverage]) + ' · ' + names.join(', ')));
        box.append(line('Check access, skills and availability with a second person. Agree on a fallback if neither can come.'));
    } else if (stats.visits > stats.open + stats.check) {
        box.append(el('p', '', 'Every confirmed visit on the calendar has a named backup. Test whether that person can step in for two days, including overnight.'));
    } else {
        box.append(el('p', '', 'No confirmed visits to test yet. Who can step in if the usual person or service cannot come?'));
    }
    if (stats.visits > stats.open + stats.check) {
        box.append(line('This check looks at consecutive calendar days. It groups identical helper labels and treats unnamed helpers of the same type as one person.'));
    }
    return box;
}

function weeklyView(plan, stats) {
    const wrap = block('awp-overview');
    wrap.append(el('p', 'awp-stat', stats.summary));
    if (stats.visits) {
        wrap.append(calendar(plan));
        const notes = [];
        if (stats.weeklyMinutes) notes.push(duration(stats.weeklyMinutes) + ' of timed help entered this week.');
        if (stats.missing) notes.push('Length missing for ' + count(stats.missing, 'visit') + '.');
        if (stats.variable) notes.push(count(stats.variable, 'unpredictable window') + ' excluded from timed hours. Who can respond and how quickly?');
        wrap.append(line(notes.join(' ')));
    }
    return wrap;
}

function compareBudget(pair, limit) {
    if (limit === null || !pair) return '';
    const delta = Math.round((pair[1] - limit) * 100) / 100;
    if (delta <= 0) return 'At or below your limit for the costs shown.';
    if (pair[0] <= limit) return 'Upper estimate is ' + money(delta) + ' over your limit.';
    const over = money(Math.round((pair[0] - limit) * 100) / 100);
    return over + (pair[0] === pair[1] ? '' : ' or more') + ' over your limit.';
}

function costBar(amounts, limit, scale) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('class', 'awp-bar');
    svg.setAttribute('viewBox', '0 0 600 18');
    svg.setAttribute('preserveAspectRatio', 'none');
    svg.setAttribute('aria-hidden', 'true');
    const width = n => 596 * n / scale;
    function segment(x, y, w, h, color) {
        const rect = document.createElementNS(ns, 'rect');
        for (const [k,v] of Object.entries({x, y, width: w, height: h, fill: color, rx: 1})) rect.setAttribute(k, v);
        svg.append(rect);
    }
    segment(2, 4, 596, 10, '#e3ece7');
    segment(2, 4, width(amounts[1]), 10, '#7bc1ad');
    segment(2, 4, width(amounts[0]), 10, '#126452');
    if (limit !== null) segment(width(limit), 0, 4, 18, '#ae482b');
    return svg;
}

function scenario(label, amounts, limit, scale, explanation, extra = '') {
    const row = block('awp-scenario');
    const header = block('awp-row');
    header.append(el('h4', '', label), el('strong', '', amounts ? range(amounts, money) : 'To verify'));
    row.append(header);
    if (amounts && scale > 0) row.append(costBar(amounts, limit, scale));
    row.append(el('p', '', explanation));
    const delta = compareBudget(amounts, limit);
    if (extra || delta) row.append(line([extra, delta].filter(Boolean).join(' ')));
    return row;
}

function homeScenario(plan, q, title, scale) {
    const parts = q.assumption ? [q.assumption] : [];
    if (!plan.tasks.length) parts.push('Add visits to price a typical week.');
    else if (q.visits === 0) parts.push('No additional timed visits to price.');
    else if (q.visits === null) parts.push('Add the days, time of day and minutes for each planned visit.');
    else {
        parts.push(count(q.visits, 'additional visit') + ' per week.');
        if (q.billedHours) {
            const hours = range(q.billedHours, n => n.toLocaleString('en-US', {maximumFractionDigits: 2}));
            parts.push(hours + ' billed hr per week.');
        }
        if (q.monthly) parts.push(range(q.monthly, money) + ' extra per month.');
        else if (!q.issue) parts.push('Enter an hourly rate and minimum visit length.');
    }
    if (plan.base === null) parts.push('Add current monthly costs to see a total.');
    if (q.excluded) parts.push(count(q.excluded, 'task') + ' priced separately.');
    return scenario(title, plan.tasks.length ? q.total : null, plan.limit, scale, parts.join(' '),
        plan.repairs !== null ? 'Home changes once · ' + money(plan.repairs) + '.' : '');
}

const hasCosts = plan => Object.keys(fields).some(key => plan[key] !== null);
function prices(plan, stats) {
    const wrap = block('awp-comparison');
    if (!hasCosts(plan)) {
        wrap.append(line('Add your own numbers to see monthly estimates. Unknown costs stay blank.'));
        return wrap;
    }
    const notes = [];
    if (plan.base !== null) notes.push('Current month · ' + money(plan.base));
    if (plan.limit !== null) notes.push('Monthly limit · ' + money(plan.limit));
    if (plan.rate !== null) notes.push('Per hour · ' + range([plan.rate, plan.highRate ?? plan.rate], money));
    if (plan.minimum !== null) notes.push('Minimum visit · ' + range([plan.minimum, plan.highMinimum ?? plan.minimum], String) + ' hr');
    if (notes.length) wrap.append(el('p', 'awp-terms', notes.join('   /   ')));
    if (stats.fill.issue) wrap.append(el('p', 'awp-warning', 'Check the higher quote. Neither the rate nor the minimum can be below the first figure.'));
    const residence = plan.residence !== null && plan.extras !== null ? plan.residence + plan.extras : null;
    const replacing = plan.tasks.some(t => t.coverage === 'family' && priced(t));
    const shared = !replacing && stats.fill.visits ? sharedVisit(plan) : null;
    const scale = Math.max(plan.limit, residence, stats.fill.total?.[1] || 0, stats.replace.total?.[1] || 0);
    if (scale > 0 && (residence !== null || (plan.tasks.length && stats.fill.total))) {
        const legend = ['Bars compare monthly costs.'];
        if (stats.replace.total && stats.replace.total[1] > stats.replace.total[0]) legend.push('Light green shows the range.');
        if (plan.limit !== null) legend.push('The red line marks your limit.');
        wrap.append(line(legend.join(' ')));
    }
    if (shared) wrap.append(homeScenario(plan, shared, 'With one visit from family or a friend', scale));
    wrap.append(homeScenario(plan, stats.fill, 'Hire for open and unconfirmed visits', scale));
    if (replacing) wrap.append(homeScenario(plan, stats.replace, 'Also cover unpaid visits', scale));
    wrap.append(
        scenario('Residential option', residence === null ? null : [residence, residence], plan.limit, scale,
            residence === null
                ? 'Ask for the base fee and all other costs, including expenses that continue at home.'
                : money(plan.residence) + ' base fee plus ' + money(plan.extras) + ' for care, extras and continuing costs. Check staffing and move-in terms.',
            plan.move !== null ? 'Move and deposits once · ' + money(plan.move) + '.' : ''),
        line('Monthly estimates use the longer of each visit or the minimum, multiplied by the hourly rate and 52 weeks, divided by 12. Each entry counts as a separate visit. Confirm discounts for combined visits, travel and weekend fees. No coverage or savings assumed.'),
    );
    if (stats.replace.excluded) wrap.append(line('Get separate quotes for rides, skilled care and unpredictable help. The home totals exclude additional costs for those visits.'));
    return wrap;
}

function planningIdeas(items) {
    const prompts = candidateTasks(items).map(t => t.name.toLowerCase());
    const next = block('awp-ideas');
    next.append(
        el('h4', '', 'Start with one day'),
        el('p', '', prompts.length
            ? 'From the review, ask when help would be welcome with ' + new Intl.ListFormat('en-US').format(prompts) + '.'
            : 'Walk through yesterday from getting up to going to bed. Include any check-ins or help needed at night.'),
        line('Write down who agreed, when they can arrive, how long they can stay and who could step in at short notice.'),
    );
    return next;
}

export function renderPlanReport(root, state, items = []) {
    const plan = normalizePlan(state.plan);
    const stats = planStats(state, items);
    const week = block('awp awp-report');
    week.append(section('The week at a glance'), weeklyView(plan, stats));
    if (plan.tasks.length) week.append(detailsList(plan));
    if (!stats.visits) week.append(planningIdeas(items));
    week.append(contingencyNote(stats));
    root.append(week);
    if (hasCosts(plan)) {
        const budget = block('awp awp-report awp-budget aw-private');
        budget.append(section('Monthly cost comparison'), prices(plan, stats));
        root.append(budget);
    } else {
        const quotes = block('awp awp-report awp-ideas');
        quotes.append(el('h4', '', 'Before comparing prices'), el('p', '',
            'Ask for the hourly rate and minimum visit length at home. For a residence, ask for a total including care, meals and fees. Separate deposits and one-time changes from ongoing costs.'));
        root.append(quotes);
    }
}

function field(title, control) {
    const label = el('label', 'awp-field');
    label.append(el('span', '', title), control);
    return label;
}

function input(title, obj, key, update, length, placeholder = '') {
    const box = el('input');
    box.type = 'text';
    box.autocomplete = 'off';
    box.spellcheck = false;
    box.placeholder = placeholder;
    box.maxLength = length;
    box.value = obj[key];
    box.addEventListener('input', () => {
        obj[key] = text(box.value, length);
        update();
    });
    return field(title, box);
}

function number(title, obj, key, update, max, minutes = false) {
    const box = el('input');
    box.type = 'number';
    box.min = minutes ? '1' : '0';
    box.max = String(max);
    box.step = minutes ? '1' : '0.01';
    box.inputMode = minutes ? 'numeric' : 'decimal';
    box.autocomplete = 'off';
    box.value = obj[key] ?? '';
    const label = field(title, box);
    const error = el('small', 'awp-warning', minutes
        ? 'Use whole minutes from 1 to 1,440.'
        : 'Enter 0 to ' + max.toLocaleString('en-US') + ' with up to two decimals.');
    error.hidden = true;
    label.append(error);
    box.addEventListener('input', () => {
        obj[key] = amount(box.value, max, minutes ? 1 : 0, minutes);
        error.hidden = box.validity.valid && (box.value === '' || obj[key] !== null);
        box.setAttribute('aria-invalid', String(!error.hidden));
        update();
    });
    return label;
}

function select(title, obj, key, choices, update) {
    const control = el('select');
    control.autocomplete = 'off';
    for (const [value, label] of Object.entries(choices)) control.add(new Option(label, value));
    control.value = obj[key];
    control.addEventListener('change', () => {
        obj[key] = control.value;
        update();
    });
    return field(title, control);
}

function dayPicker(task, update) {
    const group = el('fieldset', 'awp-days');
    const strip = block('awp-strip');
    group.append(el('legend', '', 'Which days?'), strip);
    const controls = days.map((name, day) => {
        const label = el('label');
        const box = el('input');
        box.type = 'checkbox';
        box.autocomplete = 'off';
        box.setAttribute('aria-label', name);
        box.checked = task.days.includes(day);
        box.addEventListener('change', save);
        label.append(box, el('span', '', name.slice(0, 3)));
        strip.append(label);
        return box;
    });
    const all = button('Every day', () => {
        const checked = task.days.length !== 7;
        controls.forEach(c => c.checked = checked);
        save();
    }, 'awp-link');
    function save() {
        task.days = controls.flatMap((c, i) => c.checked ? [i] : []);
        all.textContent = task.days.length === 7 ? 'Clear days' : 'Every day';
        update();
    }
    if (task.days.length === 7) all.textContent = 'Clear days';
    strip.append(all);
    return group;
}

function taskEditor(task, notify, remove) {
    const card = el('details', 'awp-task');
    const summary = el('summary');
    const name = el('strong');
    const info = el('small');
    summary.append(name, info);
    const body = block('awp-task-body');
    const length = number('Minutes each time', task, 'minutes', update, 1440, true);
    const backupBox = el('label', 'awp-check');
    const backup = el('input');
    backup.type = 'checkbox';
    backup.autocomplete = 'off';
    backup.checked = task.hasBackup;
    backup.addEventListener('change', () => {
        task.hasBackup = backup.checked;
        update();
    });
    backupBox.append(backup, el('span', '', 'The backup has agreed and can do this task.'));
    const hint = line('');
    const warning = el('p', 'awp-warning');
    const people = block('awp-grid');
    people.append(input('Helper or service', task, 'helper', update, 35, 'First name or role'),
        input('Backup person or service', task, 'backup', update, 35, 'First name or role'));
    const timing = block('awp-grid');
    timing.append(select('Time of day', task, 'period', { '': 'Choose a time', ...periods }, update), length);
    const types = block('awp-grid');
    // Keep select labels readable at 320px with the large text setting.
    types.append(
        select('Support needed', task, 'kind', {
            ...kinds, reminder:'Check-in', ride:'Ride', standby:'Stay nearby', response:'Unpredictable',
        }, update),
        select('Who has agreed?', task, 'coverage', {
            ...coverage, check:'Offer pending', family:'Unpaid helper', paid:'Paid service',
        }, update),
    );
    const controls = block('awp-row');
    controls.append(button('Close details', () => { card.open = false; summary.focus(); }),
        button('Remove visit', () => remove(card), 'awp-link awp-remove'));
    body.append(input('Visit or task', task, 'name', update, 60, 'For example, shower at 9 a.m.'),
        dayPicker(task, update), types, timing, hint, people, backupBox, warning, controls);
    card.append(summary, body);
    function refresh() {
        name.textContent = task.name.trim() || kinds[task.kind];
        info.textContent = taskTime(task) + ' · ' + labels[status(task)];
        length.hidden = !timed(task);
        hint.hidden = priced(task);
        hint.textContent = {
            response: 'This needs a response plan. Who can come when called, including at night? It stays separate from timed visits and prices.',
            skilled: 'Confirm the skills, training and schedule with the treating team. Ask for a separate quote.',
            ride: 'Confirm the ride home too. Ask about fares, waiting and escort fees separately from personal care.',
        }[task.kind] || '';
        backupBox.hidden = !confirmed(task);
        warning.hidden = !confirmed(task) || !task.hasBackup || Boolean(backed(task));
        warning.textContent = 'Enter a different backup person or service to count this as covered.';
    }
    function update() {
        refresh();
        notify();
    }
    refresh();
    return card;
}

function budgetEditor(plan, notify) {
    const panel = el('details', 'awp-prices');
    panel.open = hasCosts(plan);
    panel.append(el('summary', '', 'Compare costs for home and residential care'));
    const fieldsWrap = block('awp-costs');
    fieldsWrap.append(line('Use your quotes in U.S. dollars. Leave unknown amounts blank. Enter 0 only for a confirmed zero. No policy numbers or bank details.'));
    function group(title, prompt, ...keys) {
        const grid = block('awp-grid');
        for (const key of keys) {
            const [label, max] = fields[key];
            grid.append(number(label, plan, key, notify, max));
        }
        fieldsWrap.append(el('h4', '', title), line(prompt), grid);
    }
    group('Your household today', 'Include housing, food, transportation and existing paid care. The limit is for the whole month.', 'base', 'limit');
    group('Additional home visits', 'Include a second quote if prices vary. We use the lower rate with the shorter minimum and the higher rate with the longer minimum.',
        'rate', 'highRate', 'minimum', 'highMinimum');
    group('Residential quote', 'Put care fees, personal costs and any expenses continuing at home under other costs. Count included services only once.', 'residence', 'extras');
    group('One-time expenses', 'These stay separate from the monthly totals.', 'repairs', 'move');
    panel.append(fieldsWrap);
    return panel;
}

export function renderPlanner(root, state, items = [], changed = () => {}) {
    const plan = state.plan = normalizePlan(state.plan);
    const wrapper = block('awp awp-builder');
    const editors = block('awp-editors');
    const picks = block('awp-picks');
    const suggestionsList = candidateTasks(items);
    wrapper.append(section('Map a typical week'),
        line('Optional. Add one visit per time of day. Choose several days for a repeating visit. Use the same short helper label each time to test the backup plan.'));
    if (suggestionsList.length) {
        wrapper.append(el('h4', '', 'From your review'), picks);
        for (const task of suggestionsList) {
            picks.append(button('+ ' + task.name, () => add(task), 'awp-suggestion'));
        }
    }
    const addButton = button('+ Add a visit', () => add({}));
    const undone = block('awp-undo');
    const limit = line('You can add up to ' + maxTasks + ' repeating visits.');
    const preview = block('awp-preview');
    const estimate = block('awp-estimate');
    const live = el('p', 'awp-live');
    live.setAttribute('role', 'status');
    function mount(task, index) {
        const card = taskEditor(task, update, () => {
            const position = plan.tasks.indexOf(task);
            if (position === -1) return;
            plan.tasks.splice(position, 1);
            card.remove();
            const undo = button('Undo', () => {
                if (plan.tasks.length < maxTasks) {
                    plan.tasks.splice(position, 0, task);
                    const restored = mount(task, position);
                    restored.querySelector('summary').focus();
                    undone.replaceChildren();
                    update();
                }
            }, 'awp-link');
            undone.replaceChildren(el('span', '', 'Visit removed.'), undo);
            update();
            undo.focus();
        });
        editors.insertBefore(card, editors.children[index] ?? null);
        return card;
    }
    function add(values) {
        if (plan.tasks.length >= maxTasks) return;
        const task = normalizeTask(values);
        plan.tasks.push(task);
        const card = mount(task);
        card.open = true;
        update();
        card.querySelector('summary').focus();
        card.scrollIntoView({block: 'nearest'});
    }
    function refresh() {
        const stats = planStats(state, items);
        const full = plan.tasks.length >= maxTasks;
        addButton.disabled = full;
        picks.querySelectorAll('button').forEach(b => b.disabled = full);
        if (full) undone.replaceChildren();
        limit.hidden = !full;
        preview.replaceChildren();
        if (plan.tasks.length) {
            preview.append(weeklyView(plan, stats));
            if (stats.visits) preview.append(contingencyNote(stats));
        }
        live.textContent = stats.summary;
        estimate.replaceChildren();
        if (hasCosts(plan)) estimate.append(prices(plan, stats));
    }
    function update() {
        refresh();
        changed();
    }
    plan.tasks.forEach(mount);
    wrapper.append(editors, addButton, limit, undone, live, preview, budgetEditor(plan, update), estimate);
    root.replaceChildren(wrapper);
    refresh();
}
