<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="assessment-title">
    <div class="space-y-4 border-b border-slate-200 p-5">
        <div>
            <h2 id="assessment-title" class="text-lg font-bold text-slate-950">Home care assessment contacts</h2>
            <p class="mt-1 text-sm text-slate-600">Email only the people who requested a follow-up. Assessment answers and scores stay private.</p>
        </div>
        <div class="flex flex-col gap-3 md:flex-row md:items-center md:gap-6">
            <input type="search" aria-label="Search assessment contacts" placeholder="Search name, email or ZIP code"
                wire:model.live.debounce.300ms="assessmentSearch"
                class="min-h-11 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-100 md:max-w-md">
            <label class="inline-flex items-center gap-2 text-sm font-medium text-slate-700">
                <input type="checkbox" wire:model.live="assessmentFollowUpsOnly" class="rounded border-slate-300 text-emerald-700 focus:ring-emerald-600">
                Show email follow-up requests only
            </label>
        </div>
    </div>
    <div class="overflow-x-auto">
        <table class="min-w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase tracking-[0.12em] text-slate-500">
                <tr>
                    <th scope="col" class="px-5 py-3">Contact</th>
                    <th scope="col" class="px-5 py-3">Care ZIP</th>
                    <th scope="col" class="px-5 py-3">Contact preference</th>
                    <th scope="col" class="px-5 py-3">Submitted</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 text-slate-700">
                @forelse ($contacts as $contact)
                    <tr wire:key="assessment-contact-{{ $contact->id }}">
                        <td class="px-5 py-3">
                            <span class="block font-semibold text-slate-950">{{ $contact->name }}</span>
                            <span class="text-slate-600">{{ $contact->email }}</span>
                        </td>
                        <td class="px-5 py-3">{{ $contact->zip }}</td>
                        <td class="px-5 py-3">
                            @if ($contact->do_not_contact_at)
                                <span class="inline-block whitespace-nowrap rounded-full bg-rose-50 px-3 py-1 text-xs font-semibold text-rose-700">Do not contact</span>
                            @elseif (($contact->data['consent_to_contact'] ?? false) === true)
                                <span class="inline-block whitespace-nowrap rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">Email follow-up requested</span>
                            @else
                                <span class="inline-block whitespace-nowrap rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">Report only</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-5 py-3">{{ $contact->submitted_at?->format('M j, Y · g:i A T') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-5 py-10 text-center text-slate-500">No assessment contacts found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($contacts->hasPages())
        <div class="border-t border-slate-200 p-4">{{ $contacts->links() }}</div>
    @endif
</section>
