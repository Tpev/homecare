@extends('layouts.marketing-lean')

@php
    $title = 'Free Home Care Assessment & Weekly Hours Estimate | LoLo Care';
    $description = 'Do you or a parent need home care? Take a free 5-minute assessment of 12 daily activities, estimate weekly care hours and get a personalized plan.';
    $canonical = route('home-care-assessment.index');
    $image = asset('images/marketing/assessment/home-care-assessment.jpg');
    $imageAlt = 'Free LoLo home care assessment for yourself or a parent, illustrated with a mother and daughter.';
    $sources = \App\Services\HomeCareActivities::SOURCES;
    $illustration = asset('images/marketing/assessment/together');
    $imageSet = "{$illustration}-400.webp 400w, {$illustration}-640.webp 640w, {$illustration}-1200.webp 1200w, {$illustration}.webp 1774w";
    $imageSizes = '(max-width: 600px) 51vw, (max-width: 860px) 300px, (max-width: 1340px) 44vw, 564px';
@endphp

@section('title', $title)
@section('meta_description', $description)
@section('canonical', $canonical)
@section('robots', 'index,follow,max-image-preview:large')
@section('og_image', $image)
@section('og_image_alt', $imageAlt)
@section('og_image_width', '1200')
@section('og_image_height', '630')
@section('og_image_type', 'image/jpeg')
@section('disable_marketing_tracking', '1')

@section('structured_data')
    @include('marketing.assessment.structured-data')
@endsection

@push('head')
    <meta property="og:locale" content="en_US">
    <link rel="preload" as="image" type="image/webp" imagesrcset="{{ $imageSet }}" imagesizes="{{ $imageSizes }}" fetchpriority="high">
    <link rel="preload" href="{{ asset('fonts/SourceSerif4-Assessment.woff') }}" as="font" type="font/woff" crossorigin>
    <link rel="preload" href="{{ asset('fonts/Inter-Assessment.woff') }}" as="font" type="font/woff" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/home-care-assessment.css') }}?v={{ filemtime(public_path('css/home-care-assessment.css')) }}">
    <script defer src="{{ asset('js/home-care-assessment.js') }}?v={{ filemtime(public_path('js/home-care-assessment.js')) }}"></script>
@endpush

@section('content')
    @include('marketing.assessment.icons')
    <div class="assessment">
        <header class="masthead">
            <nav class="wrap" aria-label="Assessment navigation">
                <a class="brand" href="{{ route('landing') }}" aria-label="LoLo Care home">
                    <img src="{{ asset('images/marketing/lolo/lolo-wordmark-evergreen.svg') }}" width="652" height="222" alt="LoLo Care">
                </a>
                <button type="button" class="link how" data-dialog="how">
                    <svg aria-hidden="true"><use href="#i-help"/></svg>How it works
                </button>
                <a href="tel:+19844004008" class="call"><svg aria-hidden="true"><use href="#i-phone"/></svg>Talk to LoLo</a>
            </nav>
        </header>

        <main class="wrap">
            <section id="wizard" aria-labelledby="heading">
                <div class="intro">
                    <p class="eyebrow"><span></span> Free home care assessment</p>
                    <h1 id="heading" class="question-title">Is it time for<br> <em>home care?<svg viewBox="0 0 42 46" aria-hidden="true"><path d="M4 20Q6 10 10 4M15 27Q25 16 32 13M21 39l17-2"/></svg></em></h1>
                    <p class="ready-title">A plan for<br> <em>this week.</em></p>
                    <p class="lede">Check 12 daily activities to see where you or a parent could use help and estimate weekly home care hours.</p>
                    <p class="lede ready-description">Find out which daily routines could use support and how much time to set aside. Keep a copy to talk through together.</p>
                    <button class="link sample" type="button" data-dialog="sample">
                        <svg aria-hidden="true"><use href="#i-file"/></svg>See a sample report
                        <svg aria-hidden="true"><use href="#i-arrow"/></svg>
                    </button>
                    <img class="illustration" src="{{ $illustration }}-640.webp" srcset="{{ $imageSet }}" sizes="{{ $imageSizes }}"
                         width="1774" height="887" fetchpriority="high" alt="A mother and daughter smiling together outside their home.">
                </div>

                <noscript>Turn on JavaScript to take the assessment, or call LoLo at (984) 400-4008 to talk about help at home.</noscript>
                <div class="interactive" data-nosnippet>
                    <form id="questions" class="card" method="post" action="{{ route('home-care-assessment.report') }}" data-preview="{{ route('home-care-assessment.preview') }}" autocomplete="off" novalidate>
                        <div class="progress-label">
                            <span id="counter" aria-live="polite">Step 1 of {{ count($questions) }}</span>
                            <span id="phase"><svg aria-hidden="true"><use href="#i-clock"/></svg>About 5 min</span>
                        </div>
                        <progress id="progress" value="1" max="{{ count($questions) }}" aria-labelledby="counter"></progress>
                        @foreach($questions as $question)
                            <fieldset data-step="{{ $question['id'] }}" @if(! $loop->first) hidden @endif
                                @isset($question['when']) data-when="{{ json_encode($question['when']) }}" @endisset
                                aria-labelledby="title-{{ $question['id'] }}" @if(! $loop->first) aria-describedby="hint-{{ $question['id'] }}" @endif>
                                <h2 tabindex="-1" id="title-{{ $question['id'] }}" data-copy="{{ $question['title'] }}">{{ str_replace('{person}', 'you', $question['title']) }}</h2>
                                @if(! $loop->first)
                                    <p id="hint-{{ $question['id'] }}" class="hint" data-copy="{{ $question['hint'] }}"></p>
                                @endif
                                @isset($question['activities'])
                                    @foreach($question['activities'] as $activity)
                                        <div class="activity" role="radiogroup" aria-labelledby="name-{{ $activity['id'] }}" aria-describedby="task-{{ $activity['id'] }}">
                                            <h3 id="name-{{ $activity['id'] }}"><svg aria-hidden="true"><use href="#i-{{ $activity['icon'] }}"/></svg>{{ $activity['title'] }}</h3>
                                            <p id="task-{{ $activity['id'] }}">{{ $activity['hint'] }}</p>
                                            <div class="levels">
                                                @foreach($activity['options'] as $option)
                                                    <label>
                                                        <input type="radio" name="{{ $activity['id'] }}" value="{{ $option['value'] }}" required>
                                                        <span>{{ $option['label'] }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                    <details class="scale-help">
                                        <summary>What counts as help?<svg class="chevron" aria-hidden="true"><use href="#i-chevron"/></svg></summary>
                                        <p>Think about the past week. Include help already provided. Using equipment alone counts as independent. Choose “Some help” for setup, reminders or help with part of a task. Choose “Extensive help” when someone must do most or all of it. If someone else does a task by choice, consider what the person could manage safely.</p>
                                    </details>
                                @else
                                    <div class="choices">
                                        @foreach($question['options'] as $option)
                                            <label class="choice">
                                                @isset($option['icon'])
                                                    <span class="portrait {{ $option['icon'] }}"><svg aria-hidden="true"><use href="#i-{{ $option['icon'] }}"/></svg></span>
                                                @endisset
                                                <span>{{ $option['label'] }}@isset($option['example'])<small>{{ $option['example'] }}</small>@endisset</span>
                                                @isset($option['time'])<span class="time">{{ $option['time'] }}</span>@endisset
                                                <input type="radio" name="{{ $question['id'] }}" value="{{ $option['value'] }}" required>
                                            </label>
                                        @endforeach
                                    </div>
                                @endisset
                            </fieldset>
                        @endforeach
                        <p role="alert" class="error" id="question-error"></p>
                        <div class="controls">
                            <button class="link" id="back" type="button" hidden><svg class="left" aria-hidden="true"><use href="#i-arrow"/></svg>Back</button>
                            <button id="next" type="submit" class="primary"><span>Continue</span><svg aria-hidden="true"><use href="#i-arrow"/></svg></button>
                        </div>
                        <p class="privacy"><svg aria-hidden="true"><use href="#i-lock"/></svg>Private answers <span>·</span> Contact details for full report</p>
                    </form>
                    @include('marketing.assessment.contact')
                </div>
            </section>
            <section id="results" aria-label="Your home care report" data-nosnippet hidden></section>
            @include('marketing.assessment.guide')
        </main>

        <footer class="wrap">
            <span>© {{ now()->year }} LoLo Care</span>
            <span>This tool is for planning only and does not provide medical advice.</span>
            <a href="{{ route('legal.show', 'privacy-policy') }}" target="_blank" rel="noopener">Privacy policy</a>
        </footer>

        <dialog id="how" aria-labelledby="about-title">
            <div class="dialog-header">
                <h2 id="about-title">How it works</h2>
                <button class="close" type="button" aria-label="Close"><svg aria-hidden="true"><use href="#i-close"/></svg></button>
            </div>
            <div class="dialog-body">
                <ol class="steps">
                    <li><h3>Start with everyday life</h3><p>Think about the past week. Include support that family or caregivers already provide. If answering for someone else, ask which activities they prefer to do on their own.</p></li>
                    <li><h3>Find gaps in support</h3><p>Consider how often help is missing, how long a visit takes and whether help can safely wait for a planned visit. Choose “Unsure” when you don’t know.</p></li>
                    <li><h3>Get your personal report</h3><p>Preview your support score, then enter your first name, email and the ZIP code where care is needed to see the full report. Download it or email yourself a copy for free.</p></li>
                </ol>
                @include('marketing.assessment.method')
                <p class="note">LoLo saves your contact details and follow-up preference. We don’t save your assessment answers or score to your contact record. Refreshing this page clears your progress.</p>
                <button class="primary close" type="button">Got it<svg aria-hidden="true"><use href="#i-check"/></svg></button>
            </div>
        </dialog>
        <dialog id="review" aria-labelledby="review-title">
            <div class="dialog-header">
                <h2 id="review-title">Edit answers</h2>
                <button class="close" type="button" aria-label="Close"><svg aria-hidden="true"><use href="#i-close"/></svg></button>
            </div>
            <div class="dialog-body">
                <p>Choose an answer to change.</p>
                <div id="review-list"></div>
            </div>
        </dialog>
        <dialog id="sample" aria-labelledby="sample-title">
            <div class="dialog-header">
                <h2 id="sample-title">Sample report</h2>
                <button class="close" type="button" aria-label="Close"><svg aria-hidden="true"><use href="#i-close"/></svg></button>
            </div>
            <div class="dialog-body" data-nosnippet>
                <p class="sample-note">Example only · A mother who lives alone and gets weekly visits</p>
                @include('marketing.assessment.summary', ['report' => $sample])
                @include('marketing.assessment.overview', ['report' => $sample])
                @include('marketing.assessment.details', ['report' => $sample])
                <button class="primary close" type="button">Back to assessment<svg aria-hidden="true"><use href="#i-arrow"/></svg></button>
            </div>
        </dialog>
    </div>
@endsection
