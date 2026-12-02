@props(['banner' => false])

<div {{ $attributes->class(['marketing-phone-contact', 'marketing-phone-contact--banner' => $banner]) }}>
    <p class="marketing-phone-copy">Prefer to talk? Call or <a href="sms:+19844004008" aria-label="Text LoLo at (984) 400-4008">text</a> <a href="tel:+19844004008" aria-label="Call LoLo at (984) 400-4008">(984) 400-4008</a>. <span class="marketing-phone-reassurance">No app needed.</span></p>
</div>
