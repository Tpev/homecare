@if($impersonatedPartner = request()->attributes->get('impersonated_partner'))
    <aside aria-label="Partner impersonation" class="border-b border-amber-300 bg-amber-50 text-amber-950">
        <div class="mx-auto flex max-w-7xl flex-col gap-3 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8">
            <div><strong>Signed in as {{ $impersonatedPartner->business_name }}</strong><p class="mt-1 text-xs">Actions apply to this partner account.</p></div>
            <form method="POST" action="{{ route('partner.impersonation.leave') }}" data-partner-session-handoff>
                @csrf
                <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-amber-700 px-4 py-2 text-sm font-semibold hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-800 focus:ring-offset-2">Return to admin</button>
            </form>
        </div>
    </aside>
@endif
