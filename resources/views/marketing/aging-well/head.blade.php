@php
    $title = 'The Aging Well Review | Free Family Care Planner | LoLo Care';
    $description = 'Review 42 areas of aging at home, from medicines and insurance to wills and daily support. Compare care options and print your free, private family plan.';
    $canonical = route('admin.aging-well.index');
    $image = route('admin.aging-well.image');
    $imageAlt = 'The Aging Well Review by LoLo Care. A free family care plan with 42 areas of daily life.';
    $home = route('landing');
    $publisher = ['@id' => $home.'#organization'];
    $page = ['@id' => $canonical.'#webpage'];
    $schema = [
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'Organization',
                '@id' => $publisher['@id'],
                'name' => 'LoLo Care',
                'url' => $home,
                'logo' => asset('images/marketing/lolo/lolo-app-icon-1024.png'),
            ],
            [
                '@type' => 'WebPage',
                '@id' => $page['@id'],
                'name' => $title,
                'url' => $canonical,
                'description' => $description,
                'inLanguage' => 'en-US',
                'publisher' => $publisher,
                'mainEntity' => ['@id' => $canonical.'#app'],
                'hasPart' => ['@id' => $canonical.'#faq'],
                'citation' => array_values($sources),
                'significantLink' => array_column($resources, 'url'),
                'primaryImageOfPage' => ['@id' => $canonical.'#image'],
                'breadcrumb' => ['@id' => $canonical.'#breadcrumb'],
            ],
            [
                '@type' => 'WebApplication',
                '@id' => $canonical.'#app',
                'name' => 'The Aging Well Review',
                'url' => $canonical,
                'description' => $description,
                'mainEntityOfPage' => $page,
                'publisher' => $publisher,
                'inLanguage' => 'en-US',
                'applicationCategory' => 'LifestyleApplication',
                'operatingSystem' => 'Any',
                'browserRequirements' => 'JavaScript for interactive planning. The FAQ and resource directory work without JavaScript.',
                'isAccessibleForFree' => true,
                'offers' => ['@type' => 'Offer', 'price' => 0, 'priceCurrency' => 'USD', 'url' => $canonical],
                'featureList' => [
                    'Guided review of 42 areas of life for older adults and families',
                    'Optional primary care contacts, medicine list and allergy record',
                    'Will, decision-maker and insurance review',
                    'Weekly care calendar and backup planning',
                    'Comparison of living options and monthly costs',
                    'Personalized report and action checklist to print or save as PDF',
                    'Password-protected file to reopen and track progress',
                    'U.S. and North Carolina resources',
                ],
            ],
            [
                '@type' => 'ImageObject',
                '@id' => $canonical.'#image',
                'contentUrl' => $image,
                'encodingFormat' => 'image/jpeg',
                'width' => 1200,
                'height' => 630,
                'caption' => $imageAlt,
            ],
            [
                '@type' => 'BreadcrumbList',
                '@id' => $canonical.'#breadcrumb',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'LoLo Care', 'item' => $home],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'The Aging Well Review', 'item' => $canonical],
                ],
            ],
            [
                '@type' => 'FAQPage',
                '@id' => $canonical.'#faq',
                'isPartOf' => $page,
                'mainEntity' => array_map(static fn ($question, $answer) => [
                    '@type' => 'Question',
                    'name' => $question,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
                ], array_keys($faqs), array_values($faqs)),
            ],
        ],
    ];
@endphp
<title>{{ $title }}</title>
<meta name="description" content="{{ $description }}">
<link rel="canonical" href="{{ $canonical }}">
<meta name="robots" content="noindex,nofollow,noarchive">
<meta property="og:type" content="website">
<meta property="og:locale" content="en_US">
<meta property="og:site_name" content="LoLo Care">
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:title" content="{{ $title }}">
<meta property="og:description" content="{{ $description }}">
<meta property="og:image" content="{{ $image }}">
<meta property="og:image:type" content="image/jpeg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="{{ $imageAlt }}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $title }}">
<meta name="twitter:description" content="{{ $description }}">
<meta name="twitter:image" content="{{ $image }}">
<meta name="twitter:image:alt" content="{{ $imageAlt }}">
<script type="application/ld+json">{!! \Illuminate\Support\Js::encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
