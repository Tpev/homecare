@php
    $canonical = 'https://carelolo.com/play-for-memories';
    $title = 'Play for Memories | Free daily brain games by LoLo Care';
    $description = 'Play a free, untimed daily game supporting Alzheimer’s awareness. Try memory, language and logic challenges, read a health tip and invite friends to play.';
    $image = 'https://carelolo.com/memories/art/share.jpg';
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'WebApplication',
        'name' => 'Play for Memories',
        'url' => $canonical, 'description' => $description, 'image' => $image,
        'applicationCategory' => 'GameApplication', 'operatingSystem' => 'Any',
        'browserRequirements' => 'Requires JavaScript', 'inLanguage' => 'en-US',
        'isAccessibleForFree' => true,
        'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
        'publisher' => ['@type' => 'Organization', 'name' => 'LoLo Care', 'url' => 'https://carelolo.com/'],
    ];
@endphp
<title>{{ $title }}</title>
<meta name="description" content="{{ $description }}">
<meta name="robots" content="{{ config('memories.discoverable') ? 'index,follow,max-image-preview:large' : 'noindex,nofollow' }}">
<link rel="canonical" href="{{ $canonical }}">
<meta property="og:type" content="website">
<meta property="og:site_name" content="LoLo Care">
<meta property="og:title" content="Play for Memories · A free game every day">
<meta property="og:description" content="{{ $description }}">
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:image" content="{{ $image }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="A bee flies over a meadow beside the Play for Memories invitation from LoLo Care.">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $title }}">
<meta name="twitter:description" content="{{ $description }}">
<meta name="twitter:image" content="{{ $image }}">
<script type="application/ld+json">@json($schema)</script>
