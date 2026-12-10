@extends('layouts.marketing-lean')

@section('title', 'Request care | LoLo Care')
@section('meta_description', 'Tell us about the support and schedule your family needs, then post your care request.')
@section('robots', 'noindex,follow')
@section('canonical', route('landing.request-care'))

@push('head')
    @livewireStyles
    @vite('resources/css/homepage-care-request.css')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,500;9..144,600&display=optional" rel="stylesheet" media="print" onload="this.media='all'">
@endpush

@section('content')
    <header class="care-request-nav">
        <a href="{{ route('landing') }}" aria-label="LoLo Care home"><img src="{{ asset('images/marketing/lolo/lolo-wordmark-evergreen.svg') }}" alt="LoLo Care" width="78" height="27"></a>
        <a href="{{ route('landing') }}#booking">← Back to home</a>
    </header>
    <main class="care-request-page">
        <noscript><p>Please enable JavaScript to post a request online, or <a href="{{ route('landing.get-care') }}">ask the LoLo team for help</a>.</p></noscript>
        <livewire:marketing.homepage-care-request :initial-type="$initialType" />
    </main>
    @livewireScripts
@endsection
