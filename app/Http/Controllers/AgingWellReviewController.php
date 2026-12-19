<?php

namespace App\Http\Controllers;

use App\Support\AgingWellResources;
use Illuminate\Http\Response;

class AgingWellReviewController extends Controller
{
    public const MODULES = [
        'book', 'domains', 'guidance', 'main', 'medical', 'model',
        'planner', 'records', 'report', 'tracking', 'ui', 'vault',
    ];

    private const STYLES = [
        'aging-well', 'aging-well-resources', 'aging-well-planner', 'aging-well-medical',
        'aging-well-records', 'aging-well-report', 'aging-well-print',
    ];

    // This GET serves a blank tool. No answers, reports or files belong on the server.
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self'; connect-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'",
        'Referrer-Policy' => 'no-referrer',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        'X-Content-Type-Options' => 'nosniff',
        'X-DNS-Prefetch-Control' => 'off',
        'X-Frame-Options' => 'DENY',
        'Cross-Origin-Opener-Policy' => 'same-origin',
    ];

    public function index(): Response
    {
        return response()->view('marketing.aging-well.index', [
            'faqs' => [
                'What is The Aging Well Review?' => 'A free, guided review of 42 areas of daily life. You get a personalized family report with a weekly support plan, living options, cost comparisons, questions to ask and a checklist you can update.',
                'Can I use it for an aging parent?' => 'You can answer for yourself, together with someone you trust or on someone else’s behalf. Ask first and use their own words for what matters. If you have not seen something recently, mark it as uncertain and check together.',
                'Which daily activities will we review?' => 'The review covers activities of daily living (ADLs), such as dressing, eating, bathing and using the bathroom. It also covers instrumental activities of daily living (IADLs), such as arranging rides, preparing meals, handling medicines and paying bills.',
                'Can I keep a list of medicines and doctors?' => 'Yes. The private review can include your primary care provider (PCP), other clinicians, pharmacy, emergency contact, allergies and a list of medicines. Check the list against current labels and confirm changes with your care team. Skip any detail you prefer to keep elsewhere.',
                'Does the review cover wills and insurance?' => 'It helps you check whether your will, health care wishes and financial arrangements are up to date. You can also prepare questions about prescriptions, health coverage and long-term care policies. It does not create legal documents or determine coverage. Leave out policy numbers and document scans.',
                'Do I have to finish in one sitting?' => 'Allow about 20 to 30 minutes for a first pass. A full medicine list, insurance review and weekly schedule can take longer. Save a password-protected file to come back later.',
                'How can I tell if more help at home is needed?' => 'Walk through a real week, including nights. Which tasks went undone? Which depended on one person? Check who could cover a missed visit. A reminder over the phone and in-person help getting out of bed require different arrangements.',
                'How do I compare staying home with assisted living?' => 'Start with the help needed on a typical day and overnight. Check who can reliably provide it. Compare the cost of housing, meals, help and extra fees for each option. Ask providers what happens if needs change or a helper cancels.',
                'Does Medicare pay for ongoing help with daily activities?' => 'Medicare generally does not cover long-term personal care on its own. It may cover certain home health services when you qualify. Ask your plan about the exact service and what you would pay. Check local options with a benefits counselor.',
                'Where can I find help for older adults in North Carolina?' => 'NC DHHS lists local options counselors, meals, transportation, home improvements and caregiver support. NC SHIIP offers free Medicare counseling at 855-408-1212. The directory below includes Wake, Durham and Orange county contacts.',
                'Does this replace an assessment by a professional?' => 'This tool helps you prepare for a conversation. It cannot diagnose a condition, establish safety, decide where someone should live or determine eligibility for benefits. For immediate danger in the U.S., call 911.',
                'Who can see my answers?' => 'Only signed-in administrators can open this preview. Sharing its link starts a blank review. Your entries stay in this browser tab unless you save, print or share them. LoLo does not upload or autosave your answers. Leaving or reloading can clear unsaved work.',
                'Can I update my checklist or share a copy?' => 'Save the password-protected file to keep your progress. Reopen it here and save a new copy after changes. LoLo cannot recover your password. To share, review what is included and print or save a PDF. The password does not protect printouts or PDFs.',
            ],
            'resources' => AgingWellResources::directory(),
            'sources' => AgingWellResources::SOURCES,
        ], 200, self::HEADERS);
    }

    // Keep preview assets outside public/. The web server handles static
    // extensions directly, so the protected URLs must be extensionless.
    public function module(string $module): Response
    {
        abort_unless(in_array($module, self::MODULES, true), 404);
        $script = file_get_contents(resource_path("aging-well/modules/{$module}.js"));
        $script = preg_replace('~(from [\'"]\./[a-z]+)\.js([\'"])~', '$1$2', $script);

        return response($script, 200, self::HEADERS + ['Content-Type' => 'text/javascript; charset=UTF-8']);
    }

    public function styles(): Response
    {
        $styles = array_map(fn (string $sheet) => file_get_contents(resource_path("aging-well/styles/{$sheet}.css")), self::STYLES);

        return response(implode("\n", $styles), 200, self::HEADERS + ['Content-Type' => 'text/css; charset=UTF-8']);
    }

    public function image(): Response
    {
        return response(file_get_contents(resource_path('aging-well/aging-well.jpg')), 200, self::HEADERS + ['Content-Type' => 'image/jpeg']);
    }
}
