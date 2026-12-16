@php
    // Only public page content belongs here. Keep the report and the example result out of the graph.
    $home = route('landing');
    $publisher = ['@id' => $home.'#organization'];
    $page = ['@id' => $canonical.'#webpage'];
    $graph = [
        [
            '@type' => 'Organization',
            '@id' => $publisher['@id'],
            'name' => 'LoLo Care',
            'url' => $home,
            'logo' => asset('images/marketing/lolo/lolo-app-icon-1024.png'),
            'areaServed' => array_map(static fn ($city) => [
                '@type' => 'City', 'name' => $city,
                'containedInPlace' => ['@type' => 'State', 'name' => 'North Carolina'],
            ], ['Raleigh', 'Durham', 'Chapel Hill']),
        ],
        [
            '@type' => 'WebPage',
            '@id' => $page['@id'],
            'url' => $canonical,
            'name' => $title,
            'description' => $description,
            'inLanguage' => 'en-US',
            'publisher' => $publisher,
            'mainEntity' => ['@id' => $canonical.'#assessment'],
            'hasPart' => ['@id' => $canonical.'#faq'],
            'primaryImageOfPage' => ['@id' => $canonical.'#primaryimage'],
            'breadcrumb' => ['@id' => $canonical.'#breadcrumb'],
            'citation' => array_values($sources),
        ],
        [
            '@type' => 'WebApplication',
            '@id' => $canonical.'#assessment',
            'url' => $canonical,
            'name' => 'LoLo Home Care Assessment',
            'description' => $description,
            'mainEntityOfPage' => $page,
            'publisher' => $publisher,
            'inLanguage' => 'en-US',
            'applicationCategory' => 'LifestyleApplication',
            'operatingSystem' => 'Any',
            'browserRequirements' => 'Requires JavaScript',
            'isAccessibleForFree' => true,
            'offers' => ['@type' => 'Offer', 'price' => 0, 'priceCurrency' => 'USD', 'url' => $canonical],
            'featureList' => ['12 daily activities', 'Support score', 'Weekly hours estimate', 'Personalized PDF report'],
        ],
        [
            '@type' => 'ImageObject',
            '@id' => $canonical.'#primaryimage',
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
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Free home care assessment', 'item' => $canonical],
            ],
        ],
        [
            '@type' => 'FAQPage',
            '@id' => $canonical.'#faq',
            'isPartOf' => $page,
            'mainEntity' => array_map(static fn ($faq) => [
                '@type' => 'Question',
                'name' => $faq['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
            ], $faqs),
        ],
    ];
    $schema = ['@context' => 'https://schema.org', '@graph' => $graph];
@endphp
<script type="application/ld+json">{!! \Illuminate\Support\Js::encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
