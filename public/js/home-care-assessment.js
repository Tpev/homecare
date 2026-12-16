(() => {
    const wizard = document.querySelector('#wizard');
    const form = document.querySelector('#questions');
    const access = document.querySelector('#report-access');
    const preview = access.querySelector('#preview');
    const unlock = access.querySelector('button[type="submit"]');
    const accessBack = access.querySelector('#access-back');
    const accessError = access.querySelector('.error');
    const results = document.querySelector('#results');
    const review = document.querySelector('#review');
    const progress = form.querySelector('progress');
    const counter = form.querySelector('#counter');
    const phase = form.querySelector('#phase');
    const timeLabel = phase.innerHTML;
    const phases = {
        living: 'Living situation',
        moving: 'Personal care', care: 'Personal care',
        home: 'Independent living', managing: 'Independent living',
        visits: 'Support network', company: 'Support network', helpers: 'Support network',
        supervision: 'Safety at home', safety: 'Safety at home', changes: 'Recent changes',
        goal: 'Personal priorities',
        coverage: 'Weekly schedule', duration: 'Weekly schedule',
    };
    const next = form.querySelector('#next');
    const back = form.querySelector('#back');
    const error = form.querySelector('#question-error');
    const steps = [...form.querySelectorAll('fieldset')];
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const people = {
        self: ['you', 'your'],
        mother: ['your mother', 'her'],
        father: ['your father', 'his'],
        partner: ['your partner', 'their'],
        other: ['your loved one', 'their'],
    };
    let current = steps[0];
    let editing = false;

    document.querySelectorAll('[data-dialog]').forEach(button => {
        const dialog = document.getElementById(button.dataset.dialog);
        button.onclick = () => dialog.showModal();
    });
    document.querySelectorAll('dialog').forEach(dialog => {
        dialog.onclose = () => dialog.scrollTop = 0;
        dialog.querySelectorAll('.close').forEach(close => close.onclick = () => dialog.close());
        dialog.onclick = event => {
            if (event.target === dialog) dialog.close();
        };
    });
    review.addEventListener('close', () => review.querySelector('#review-list').replaceChildren());

    // The form is the only copy of the answers. Remove any inapplicable follow-up
    // when a previous choice changes, before computing progress or submitting.
    function activeSteps() {
        const skipped = new Set();
        return steps.filter(step => {
            if (!step.dataset.when) return true;
            const { id, values } = JSON.parse(step.dataset.when);
            const value = form.elements.namedItem(id).value;
            const include = !skipped.has(id) && (!value || values.includes(value));
            if (!include) {
                skipped.add(step.dataset.step);
                step.querySelectorAll('input').forEach(input => input.checked = false);
            }
            return include;
        });
    }

    // Each required radio group represents a separate activity, even on a shared screen.
    function missingAnswer(step) {
        return step.querySelector('input:invalid');
    }

    function personalize(element) {
        const [person, their] = people[form.elements.namedItem('subject').value] || people.self;
        return element.dataset.copy.replaceAll('{person}', person).replaceAll('{their}', their);
    }

    function updateProgress() {
        const active = activeSteps();
        const index = active.indexOf(current);
        const canUpdate = editing && active.every(step => step === current || !missingAnswer(step));
        const label = canUpdate ? 'Update report' : index === active.length - 1 ? 'Preview my report' : 'Continue';
        next.querySelector('span').textContent = label;
        counter.textContent = 'Step ' + (index + 1) + ' of ' + active.length;
        progress.max = active.length;
        progress.value = index + 1;
    }

    function showStep(step) {
        current.hidden = true;
        current = step;
        current.hidden = false;
        error.textContent = '';
        step.querySelectorAll('[data-copy]').forEach(element => {
            element.textContent = personalize(element);
        });
        wizard.classList.toggle('started', step !== steps[0]);
        if (step === steps[0]) phase.innerHTML = timeLabel;
        else phase.textContent = phases[step.dataset.step];
        back.hidden = step === steps[0];
        updateProgress();
        step.querySelector('h2').focus({ preventScroll: true });
        if (window.scrollY > 0) window.scrollTo(0, 0);
    }

    function request(url, extra = {}) {
        return postJson(url, { answers: Object.fromEntries(new FormData(form)), ...extra });
    }

    async function postJson(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(body),
        });
        if ([403, 419].includes(response.status)) throw new Error('Your session expired. Refresh the page to start again.');
        if (response.status === 429) throw new Error('Too many requests. Please try again later.');
        if (response.status === 422) {
            const { errors } = await response.json();
            if (url === access.action) {
                const field = ['name', 'zip', 'email'].find(key => errors?.[key]);
                if (field) {
                    access.elements.namedItem(field).focus();
                    throw new Error(errors[field][0]);
                }
            }
            throw new Error(errors?.email ? 'Please enter a valid email address.' : 'Review your answers and try again.');
        }
        if (response.status === 503 && body.answers && body.email) throw new Error('We couldn’t send your report right now.');
        if (!response.ok || response.redirected) throw new Error('Please try again in a moment.');
        return response;
    }

    function message(reason, fallback) {
        return reason instanceof TypeError ? 'Check your connection and try again.' : reason.message || fallback;
    }

    form.onchange = () => {
        error.textContent = '';
        updateProgress();
    };
    back.onclick = () => {
        const active = activeSteps();
        showStep(active[active.indexOf(current) - 1]);
    };
    form.onsubmit = async event => {
        event.preventDefault();
        if (next.disabled) return;
        const missing = missingAnswer(current);
        if (missing) {
            const task = missing.closest('.activity')?.querySelector('h3').textContent;
            error.textContent = task ? 'Choose a level for “' + task + '” to continue.' : 'Select one answer to continue.';
            missing.focus();
            return;
        }
        const active = activeSteps();
        const following = editing
            ? active.find(missingAnswer)
            : active[active.indexOf(current) + 1];
        if (following) return showStep(following);

        error.textContent = '';
        next.disabled = back.disabled = current.inert = true;
        next.querySelector('span').textContent = 'Preparing your report…';
        try {
            if (editing) {
                await showReport();
            } else {
                const response = await request(form.dataset.preview);
                preview.innerHTML = await response.text();
                form.hidden = true;
                access.hidden = false;
                access.querySelector('h2').focus({ preventScroll: true });
                window.scrollTo(0, 0);
            }
        } catch (reason) {
            error.textContent = message(reason, 'We couldn’t create your report. Please try again.');
        } finally {
            next.disabled = back.disabled = current.inert = false;
            updateProgress();
        }
    };

    accessBack.onclick = () => {
        access.hidden = true;
        accessError.textContent = '';
        preview.replaceChildren();
        form.hidden = false;
        showStep(current);
    };
    access.oninput = () => { accessError.textContent = ''; };
    access.onsubmit = async event => {
        event.preventDefault();
        if (unlock.disabled) return;
        accessError.textContent = '';
        unlock.disabled = accessBack.disabled = true;
        unlock.querySelector('span').textContent = 'Opening report…';
        const fields = access.elements;
        const contact = {
            name: fields.namedItem('name').value.trim(),
            zip: fields.zip.value.trim(),
            email: fields.email.value.trim(),
            consent_to_contact: fields.consent_to_contact.checked,
        };
        access.querySelectorAll('input').forEach(input => input.readOnly = true);
        fields.consent_to_contact.disabled = true;
        try {
            // Post contact details alone. Only the assessment requests carry answers.
            await postJson(access.action, contact);
            await showReport();
        } catch (reason) {
            accessError.textContent = message(reason, 'We couldn’t open your report. Please try again.');
        } finally {
            unlock.disabled = accessBack.disabled = fields.consent_to_contact.disabled = false;
            access.querySelectorAll('input').forEach(input => input.readOnly = false);
            unlock.querySelector('span').textContent = 'View full report';
        }
    };

    async function showReport() {
        const response = await request(form.action);
        results.innerHTML = await response.text();
        bindReport();
        wizard.hidden = true;
        access.hidden = true;
        preview.replaceChildren();
        results.hidden = false;
        results.querySelector('.summary [tabindex]').focus({ preventScroll: true });
        window.scrollTo(0, 0);
    }

    function bindReport() {
        const email = results.querySelector('#email-report');
        email.elements.email.value = access.elements.email.value.trim();
        const send = email.querySelector('button');
        const download = results.querySelector('[data-download]');
        const edit = results.querySelector('#edit');
        const restart = results.querySelector('#restart');
        const hours = results.querySelector('#hours');
        const cost = results.querySelector('output[for="hours"]');
        hours.oninput = () => {
            const total = hours.valueAsNumber * Number(hours.dataset.cents) / 100;
            cost.textContent = hours.validity.badInput || !hours.validity.valid
                ? 'Use 1–168 hours in half-hour steps.'
                : hours.value ? total.toLocaleString('en-US', { style: 'currency', currency: 'USD' }) + ' / week' : '';
        };
        function returnToForm(step) {
            results.hidden = true;
            results.replaceChildren();
            wizard.hidden = false;
            form.hidden = false;
            editing = !!step;
            if (!editing) {
                form.reset();
                access.reset();
            }
            showStep(step || steps[0]);
        }
        edit.onclick = () => {
            const list = review.querySelector('#review-list');
            for (const step of activeSteps()) {
                const button = document.createElement('button');
                button.textContent = personalize(step.querySelector('h2'));
                for (const input of step.querySelectorAll('input:checked')) {
                    const choice = document.createElement('span');
                    const activity = input.closest('.activity')?.querySelector('h3').textContent;
                    const label = input.labels[0].querySelector('span:not(.portrait)').firstChild.textContent;
                    choice.textContent = activity ? activity + ' · ' + label : label;
                    button.append(choice);
                }
                button.onclick = () => {
                    review.close();
                    returnToForm(step);
                };
                list.append(button);
            }
            review.showModal();
            review.scrollTop = 0;
        };
        restart.onclick = () => returnToForm();
        email.onsubmit = async event => {
            event.preventDefault();
            if (send.disabled) return;
            const warning = email.querySelector('.error');
            warning.textContent = '';
            send.disabled = edit.disabled = restart.disabled = email.elements.email.readOnly = true;
            send.querySelector('span').textContent = 'Sending…';
            try {
                const response = await request(email.action, { email: email.elements.email.value.trim() });
                if (!(await response.json()).sent) throw new Error();
                email.hidden = true;
                results.querySelector('#sent').hidden = false;
            } catch (reason) {
                warning.textContent = message(reason, 'Email unavailable.') + ' You can still download the PDF below.';
            } finally {
                send.disabled = edit.disabled = restart.disabled = email.elements.email.readOnly = false;
                send.querySelector('span').textContent = 'Email my report';
            }
        };
        download.onclick = async () => {
            const warning = results.querySelector('#download-error');
            warning.textContent = '';
            download.disabled = true;
            download.querySelector('span').textContent = 'Preparing PDF…';
            try {
                const response = await request(download.dataset.download);
                const blob = await response.blob();
                if (blob.type !== 'application/pdf') throw new Error();
                const link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'LoLo-care-report.pdf';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            } catch (reason) {
                warning.textContent = message(reason, 'Download unavailable. Please try again.');
            } finally {
                download.disabled = false;
                download.querySelector('span').textContent = 'Download PDF';
            }
        };
    }
})();
