<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Secure payment · LoLo</title>
    <style>
        :root{color-scheme:light;--green:#204b40;--ink:#183f39;--muted:#66756f}*{box-sizing:border-box}body{margin:0;background:#fbf6ed;color:var(--ink);font:16px/1.6 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}main{max-width:560px;margin:0 auto;padding:36px 20px 48px}.brand{font:700 33px Georgia,serif;text-align:center;letter-spacing:-1px;margin-bottom:26px}.card{background:#fffdfa;border:1px solid #e0dfd5;border-radius:26px;padding:32px;box-shadow:0 16px 50px #23483f0a}.eyebrow{font-size:11px;font-weight:750;letter-spacing:1.6px;text-transform:uppercase;color:var(--muted);margin:0 0 8px}h1{font:600 32px/1.15 Georgia,serif;letter-spacing:-.7px;margin:0 0 14px}p{margin:0 0 20px;color:var(--muted);font-size:15px}.summary{border-radius:18px;background:#f0f5ef;padding:22px;margin:24px 0}.amount{font-size:42px;font-weight:650;letter-spacing:-1.5px;line-height:1.25}.currency{font-size:13px;font-weight:500;letter-spacing:0;margin-left:6px;color:var(--muted)}.summary p{margin:8px 0 0;font-size:13px}.visit{border-top:1px solid #d6e0d4;margin-top:18px;padding-top:14px;font-size:14px}.visit span{display:block;color:var(--muted);font-size:13px}.button{width:100%;border:0;border-radius:14px;padding:16px 20px;background:var(--green);color:white;font:650 16px system-ui;cursor:pointer}.button:hover{background:#173c32}.button:disabled{opacity:.6;cursor:wait}.button:focus-visible{outline:3px solid #9bb9a5;outline-offset:3px}.small{font-size:12px;margin:12px 0 0;text-align:center}.help{text-align:center;margin:24px 0 0;font-size:13px}.secure{display:flex;align-items:center;justify-content:center;gap:7px;margin:22px 0 0;font-size:12px;color:var(--muted)}.icon{width:56px;height:56px;display:grid;place-items:center;background:#e8f1e5;border-radius:50%;font-size:27px;margin-bottom:20px}.error{background:#fff1ef;color:#a52a21;border:1px solid #f4c8c0;padding:13px;border-radius:12px;font-size:14px;margin:16px 0}.status{background:#edf3ee;padding:16px;border-radius:14px;margin:16px 0}#payment-element{margin:20px 0}.secondary{display:block;border:0;background:none;color:var(--green);text-decoration:underline;font:inherit;margin:18px auto 0;cursor:pointer}[hidden]{display:none!important}@media(max-width:480px){main{padding:24px 14px}.card{padding:24px 21px;border-radius:22px}h1{font-size:29px}.amount{font-size:38px}}
    </style>
</head>
<body><main><div class="brand" aria-label="LoLo">LoLo<span style="color:#a7bda5">.</span></div>
<section class="card" aria-labelledby="title">
    @if($state === 'unavailable')
        <div class="icon" aria-hidden="true">↗</div><p class="eyebrow">Secure payment</p><h1 id="title">Let’s get you a new link.</h1><p>This link has expired or the visit details have changed. Please ask your LoLo contact for a new one.</p><p class="small">No payment was taken by opening this page.</p>
    @else
        @php($authorization = $link->purpose === 'authorization')
        <div id="success" @if($state !== 'completed') hidden @endif><div class="icon" aria-hidden="true">✓</div><p class="eyebrow">You’re all set</p><h1 id="title" tabindex="-1">{{ $authorization ? 'Your card is authorized.' : 'Your payment is complete.' }}</h1><p>{{ $authorization ? 'Your visit is payment protected. This is a temporary hold, not a charge.' : 'Thank you. Your LoLo care team has the updated payment status.' }}</p><p id="default-card-saved" @if(! $link->default_card_saved_at) hidden @endif>Your card is saved as your default for future care payments, including recurring visits.</p><p class="small">You can safely close this page.</p></div>
        <div id="recovery" @if($state === 'completed') hidden @endif>
            <p class="eyebrow">One simple step</p><h1 id="recovery-title">{{ $authorization ? 'Keep your care on track.' : 'Let’s finish your payment.' }}</h1>
            <p>{{ $authorization ? 'Confirm your card for this visit. Your bank may ask for a quick verification.' : 'Review your visit below and pay securely. You can use a different card if needed.' }}</p>
            <div class="summary"><div class="eyebrow">{{ $authorization ? 'Temporary card hold' : ($link->purpose === 'balance' ? 'Remaining balance' : 'Amount to pay') }}</div><div class="amount">${{ number_format($link->amount_cents / 100, 2) }}<span class="currency">{{ strtoupper($link->currency) }}</span></div><p>{{ $authorization ? 'This reserves funds. You are not paying now.' : 'Includes the applicable care and processing charges.' }}</p><div class="visit"><strong>Care visit · {{ $link->booking->scheduled_start_at->timezone(config('marketplace.timezone', 'America/New_York'))->format('M j, Y') }}</strong><span>@if($authorization){{ $link->booking->scheduled_start_at->timezone(config('marketplace.timezone', 'America/New_York'))->format('g:i A') }} – {{ $link->booking->scheduled_end_at->timezone(config('marketplace.timezone', 'America/New_York'))->format('g:i A') }} · Eastern Time @else{{ intdiv($link->booking->worked_minutes, 60) }}h {{ $link->booking->worked_minutes % 60 }}m of recorded care @endif</span></div></div>
            <div id="error" class="error" role="alert" hidden></div><div id="status" class="status" role="status" hidden></div>
            <form id="payment-form"><div id="payment-element"></div><button id="submit" class="button" type="submit">{{ $authorization ? 'Continue to authorize card' : 'Continue to secure payment' }}</button><p class="small">{{ $authorization ? 'Continuing authorizes the temporary hold shown above.' : 'Continuing confirms the recorded care hours and payment amount above.' }} You also agree to save the card you confirm as your default for future care payments, including recurring visits.</p></form>
            <button id="check-status" class="secondary" type="button" hidden>Check payment status</button>
            <button id="new-card" class="secondary" type="button" hidden>Use another card</button>
        </div>
    @endif
    <div class="secure"><svg width="14" height="16" viewBox="0 0 14 16" fill="none" aria-hidden="true"><rect x="1" y="7" width="12" height="8" rx="2" stroke="currentColor"/><path d="M4 7V4a3 3 0 0 1 6 0v3" stroke="currentColor"/></svg>Secure payment with Stripe · No login needed</div>
</section><p class="help">Need a hand? Reply to the message from your LoLo care team.</p></main>
@if($state === 'ready')
<script src="https://js.stripe.com/v3/"></script>
<script>
(() => {
    const form = document.getElementById('payment-form'), button = document.getElementById('submit'), error = document.getElementById('error'), status = document.getElementById('status'), check = document.getElementById('check-status');
    const key = @js(config('services.stripe.publishable_key')), startUrl = @js($startUrl), syncUrl = @js($syncUrl), returnUrl = @js($returnUrl);
    let stripe, elements, confirming = false, newCard = false;
    const anotherCard = document.getElementById('new-card');
    function showError(message) { error.textContent = message; error.hidden = false; }
    async function post(url, data = {}) {
        const response = await fetch(url, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}, body: JSON.stringify(data)});
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Please try again or reply to your LoLo contact.');
        return result;
    }
    function complete(result) { document.getElementById('recovery').hidden = true; document.getElementById('success').hidden = false; document.getElementById('default-card-saved').hidden = !result.defaultCardSaved; document.getElementById('title').focus(); }
    async function sync() {
        const result = await post(syncUrl);
        if (result.state === 'completed') { complete(result); return; }
        form.hidden = true; check.hidden = false; status.hidden = false;
        status.textContent = result.state === 'processing' ? 'We’re confirming your payment. Please do not submit another payment.' : 'Your payment still needs attention. You can try your card again or use another card.';
        if (result.state === 'ready') { form.hidden = false; elements = null; document.getElementById('payment-element').replaceChildren(); button.textContent = 'Try again'; }
    }
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (confirming) return; confirming = true; button.disabled = true; error.hidden = true;
        try {
            if (!elements) {
                const result = await post(startUrl, {consent:true, save_default:true, new_card:newCard});
                newCard = false;
                if (result.state === 'completed') { complete(result); return; }
                if (result.state === 'processing') { await sync(); return; }
                if (!key || !window.Stripe) throw new Error('Secure payment is temporarily unavailable. Please try again or contact LoLo.');
                stripe = Stripe(key);
                if (result.needsAuthentication) {
                    const authentication = await stripe.handleNextAction({clientSecret: result.clientSecret});
                    if (authentication.error) { anotherCard.hidden = false; throw new Error(authentication.error.message || 'Your bank could not confirm the payment. Please try again.'); }
                    await sync(); return;
                }
                elements = stripe.elements({clientSecret: result.clientSecret, appearance:{theme:'stripe',variables:{colorPrimary:'#204b40',borderRadius:'12px',fontFamily:'system-ui, sans-serif'}}});
                elements.create('payment', {layout:'tabs'}).mount('#payment-element');
                button.textContent = @js($authorization ? 'Authorize $'.number_format($link->amount_cents / 100, 2).' hold' : 'Pay $'.number_format($link->amount_cents / 100, 2));
            } else {
                const result = await stripe.confirmPayment({elements, confirmParams:{return_url:returnUrl}, redirect:'if_required'});
                if (result.error) throw new Error(result.error.message || 'Your card could not be confirmed. Please try another card.');
                await sync();
            }
        } catch (e) { showError(e.message || 'We could not confirm the result. Check payment status before trying again.'); check.hidden = false; }
        finally { confirming = false; button.disabled = false; }
    });
    check.addEventListener('click', () => sync().catch(e => showError(e.message)));
    anotherCard.addEventListener('click', () => { newCard = true; elements = null; anotherCard.hidden = true; form.hidden = false; form.requestSubmit(); });
    if (new URLSearchParams(location.search).has('return')) sync().catch(e => showError(e.message));
})();
</script>
@endif
</body></html>
