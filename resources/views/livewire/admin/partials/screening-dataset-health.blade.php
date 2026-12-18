<section role="alert" aria-label="Screening data status" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
    @if (collect($datasetHealth)->contains('blocker', '!=', null))
        <h4 class="font-semibold">Name search paused</h4>
        <p class="mt-1">Each source needs one active, validated import. Searching again won’t update the records.</p>
        <ul class="my-3 space-y-1">
            @foreach ($datasetHealth as $source)
                <li>
                    <strong>{{ $source['label'] }}</strong> · {{ $source['blocker'] ?? 'Ready' }}
                    @if ($source['downloaded_at'])
                        · Downloaded {{ $source['downloaded_at']->format('M j, Y g:i A T') }}
                    @endif
                    @if ($source['last_status'] === 'failed')
                        · Last import failed
                    @elseif ($source['last_status'] === 'importing')
                        · Import started
                    @endif
                </li>
            @endforeach
        </ul>
        <p>Ask the server administrator to check the affected imports. Once both sources are ready, run the name search again.</p>
    @else
        <p class="font-semibold">Both sources are ready. Run the name search again.</p>
        <p class="mt-1">The last search stopped because the {{ $datasetHealth[$failedSource]['label'] }} data was unavailable.</p>
    @endif
    <p class="mt-2 text-xs">Account access has not changed.</p>
</section>
