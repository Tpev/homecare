<?php

namespace App\Http\Controllers;

use App\Mail\HomeCareReportMail;
use App\Models\Lead;
use App\Services\HomeCareAssessment;
use App\Services\HomeCareReportPdf;
use App\Support\MarketplacePricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class HomeCareAssessmentController extends Controller
{
    private const PAGE_HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    private const PRIVATE_HEADERS = self::PAGE_HEADERS + ['X-Robots-Tag' => 'noindex, nofollow'];

    private const SOURCE = 'home_care_assessment';

    public function __construct(private HomeCareAssessment $assessment) {}

    public function index(): Response
    {
        return response()->view('marketing.assessment.index', [
            'questions' => $this->assessment->steps(),
            'sample' => $this->assessment->report(HomeCareAssessment::sampleAnswers()),
            'faqs' => config('marketing.assessment_faqs'),
        ], 200, self::PAGE_HEADERS);
    }

    public function preview(Request $request): Response
    {
        $report = $this->buildReport($request, preview: true);
        $request->session()->put('home_care_assessment.previewed', true);

        return response()->view('marketing.assessment.preview', [
            'score' => $report['score'],
            'safety' => $report['safety'],
        ], 200, self::PRIVATE_HEADERS);
    }

    public function contact(Request $request): JsonResponse
    {
        $this->requireJson($request);
        abort_unless($request->session()->get('home_care_assessment.previewed'), 403);
        $input = $request->validate([
            'name' => ['bail', 'required', 'string', 'max:100', 'regex:/\p{L}/u', 'not_regex:/[<>\p{Cc}]/u'],
            'zip' => ['bail', 'required', 'string', 'regex:/^[0-9]{5}$/D', 'not_in:00000'],
            'email' => ['bail', 'required', 'string', 'max:254', 'email:rfc'],
            'consent_to_contact' => ['sometimes', 'boolean'],
            'answers' => ['missing'],
        ], [
            'name.regex' => 'Enter your first name.',
            'name.not_regex' => 'Enter your first name.',
            'zip.regex' => 'Enter the five-digit ZIP code where care is needed.',
            'zip.not_in' => 'Enter a valid ZIP code.',
        ]);

        // Keep contact capture separate from assessment data and family callback automations.
        // A single inbox can be arranging care in different locations.
        $email = mb_strtolower($input['email']);
        $consent = (bool) ($input['consent_to_contact'] ?? false);
        $lead = Lead::query()->firstOrCreate([
            'external_source' => self::SOURCE,
            'external_id' => hash('sha256', $email."\0".$input['zip']),
        ], [
            'lead_type' => Lead::TYPE_ASSESSMENT,
            'source' => self::SOURCE,
            'name' => $input['name'],
            'email' => $email,
            'zip' => $input['zip'],
            'location' => $input['zip'],
            'status' => 'closed',
            'submitted_at' => now(),
            'data' => ['consent_to_contact' => $consent],
        ]);
        if ($consent && ! data_get($lead->data, 'consent_to_contact') && ! $lead->do_not_contact_at) {
            $lead->update(['data' => ['consent_to_contact' => true], 'submitted_at' => now()]);
        }

        // No contact details or answers in session storage. Edits and exports reuse this grant.
        $request->session()->put('home_care_assessment.unlocked', true);

        return response()->json(['saved' => true], 200, self::PRIVATE_HEADERS);
    }

    public function report(Request $request, MarketplacePricing $pricing): Response
    {
        return response()->view('marketing.assessment.report', [
            'report' => $this->buildReport($request),
            'careCents' => $pricing->familyCareHourlyCents(),
            'feeCents' => $pricing->familyProcessingFeeHourlyCents(),
        ], 200, self::PRIVATE_HEADERS);
    }

    public function download(Request $request, HomeCareReportPdf $pdf): Response
    {
        return response($pdf->render($this->buildReport($request)), 200, self::PRIVATE_HEADERS + [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.HomeCareReportPdf::FILENAME.'"',
        ]);
    }

    public function email(Request $request): JsonResponse
    {
        $report = $this->buildReport($request);
        $email = $request->validate(['email' => ['required', 'string', 'max:254', 'email:rfc']])['email'];
        $failure = response()->json([
            'message' => 'We couldn’t send your report. Download the PDF below or try again later.',
        ], 503, self::PRIVATE_HEADERS);

        // Never write a private report to a log, including a failover mailer's log fallback.
        $mailer = config('mail.default');
        if (config("mail.mailers.{$mailer}.transport") === 'failover') {
            $mailer = config("mail.mailers.{$mailer}.mailers.0");
        }
        $transport = config("mail.mailers.{$mailer}.transport");
        if (! $transport || in_array($transport, ['log', 'failover', 'roundrobin'], true)
            || ($transport === 'array' && ! app()->runningUnitTests())) {
            return $failure;
        }

        try {
            $sent = Mail::mailer($mailer)->to($email)->send(new HomeCareReportMail($report));
        } catch (Throwable $exception) {
            // Transport exception messages can contain the address or report.
            Log::warning('Home care report delivery failed.', ['exception_type' => $exception::class]);

            return $failure;
        }

        return $sent ? response()->json(['sent' => true], 200, self::PRIVATE_HEADERS) : $failure;
    }

    private function requireJson(Request $request): void
    {
        // Only accept JSON posts so answers never enter URLs or validation redirect sessions.
        abort_unless($request->isJson() && $request->expectsJson() && ! $request->query(), 400);
    }

    private function buildReport(Request $request, bool $preview = false): array
    {
        $this->requireJson($request);
        $input = $request->validate(['answers' => ['required', 'array']]);
        $answers = $this->assessment->validateAnswers($input['answers']);
        abort_unless($preview || $request->session()->get('home_care_assessment.unlocked'), 403);

        return $this->assessment->report($answers);
    }
}
