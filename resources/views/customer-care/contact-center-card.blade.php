<x-app-layout>
    <x-slot:title>{{ ucfirst($contact['type']) }} · Contact Center</x-slot:title>
    <div class="hc-page max-w-3xl space-y-5 py-8">
        <a href="{{ route('customer-care.contact-center') }}" class="hc-care-text-link">← Contact Center</a>
        <article class="hc-surface p-6">
            <p class="hc-care-eyebrow">{{ ucfirst($contact['type']) }} · #{{ $contact['id'] }}</p>
            <h1 class="hc-care-title break-words">{{ $contact['name'] }}</h1>
            <dl class="mt-5 divide-y">
                @foreach($details as $label => $value)
                    <div class="grid gap-1 py-3 sm:grid-cols-3">
                        <dt class="hc-care-meta">{{ $label }}</dt>
                        <dd class="break-words font-medium sm:col-span-2">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </article>
    </div>
</x-app-layout>
