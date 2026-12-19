<section class="aw-library" id="resources" aria-labelledby="library-title">
    <div class="wrap">
        <div class="aw-library-section" id="faq">
            <div>
                <p class="eyebrow">Questions families ask</p>
                <h2 id="library-title">Before you begin</h2>
                <p>Use the review on your own or with someone you trust. You can also explore the contacts below without answering a single question.</p>
            </div>
            <div class="aw-folds">
                @foreach ($faqs as $question => $answer)
                    <details>
                        <summary>{{ $question }}</summary>
                        <p>{{ $answer }}</p>
                    </details>
                @endforeach
            </div>
        </div>

        <div class="aw-library-section" id="directory">
            <div>
                <p class="eyebrow">Resource guide</p>
                <h2>Find help near you</h2>
                <p>Start with the services closest to home. Check cost, eligibility, timing and availability before counting on a service.</p>
                <p>In the U.S., call <strong>911</strong> for immediate danger or sudden confusion.</p>
            </div>
            <div class="aw-folds">
                @php
                    $groups = [
                        'Wake, Durham and Orange counties' => ['nc-wake', 'nc-durham', 'nc-orange'],
                        'North Carolina services and support' => ['nc-options', 'nc-caregiver', 'nc-transport', 'nc-meals', 'nc-repairs', 'nc-housing', 'nc-ombudsman', 'nc-aps'],
                        'North Carolina benefits and legal help' => ['nc-shiip', 'nc-medicaid', 'nc-pace', 'nc-food', 'nc-energy', 'nc-legal'],
                        'U.S. care options and family support' => ['locator', 'housing', 'nursing', 'caregivers'],
                        'U.S. insurance and benefits' => ['ship', 'home-health', 'long-term', 'medicaid', 'pace', 'va', 'policy', 'savings'],
                        'Health, daily life and safety' => ['wellness', 'discharge', 'falls', 'medicines', 'changes', 'dementia', 'driving', 'emergency-plan', 'abuse'],
                        'Decisions and documents' => ['planning', 'money'],
                    ];
                    $byId = array_column($resources, null, 'id');
                @endphp
                @foreach ($groups as $label => $ids)
                    <details>
                        <summary>{{ $label }}</summary>
                        <ul>
                            @foreach ($ids as $id)
                                @php($entry = $byId[$id])
                                <li>
                                    <a href="{{ $entry['url'] }}" target="_blank" rel="noopener noreferrer">{{ $entry['title'] }}<span aria-hidden="true">&nbsp;↗</span></a>
                                    @if ($entry['phone'])
                                        <a class="aw-phone" href="tel:+{{ strlen(str_replace('-', '', $entry['phone'])) === 10 ? '1' : '' }}{{ str_replace('-', '', $entry['phone']) }}">{{ $entry['phone'] }}</a>
                                    @endif
                                    <p>{{ $entry['description'] }}</p>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endforeach
            </div>
        </div>

        <div class="aw-basis">
            <h3>How the review works</h3>
            <p>LoLo Care created these questions for U.S. families. They draw on daily activities in Medicare wellness guidance and on age-friendly care principles. Follow-up questions explore changes, timing and who can help. Your report highlights gaps, costs to verify and questions to take to a professional. These references do not validate or endorse this tool.</p>
            <ul>
                @foreach ($sources as $title => $url)
                    <li><a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $title }}<span aria-hidden="true">&nbsp;↗</span></a></li>
                @endforeach
            </ul>
        </div>
    </div>
</section>
