<?php

namespace Tests\Feature\Marketing;

use App\Models\Lead;
use App\Services\HomeCareAssessment;
use App\Services\HomeCareReportPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HomeCareAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'reader@example.test';

    private const CONTACT = ['name' => 'Avery', 'email' => self::EMAIL, 'zip' => '02139'];

    protected function setUp(): void
    {
        parent::setUp();

        // Exercise the real transport event listeners and MIME rendering without sending mail.
        config(['mail.default' => 'array']);
    }

    public function test_public_assessment_is_discoverable_and_free_of_marketing_trackers(): void
    {
        $url = route('home-care-assessment.index');
        $page = $this->get($url.'?utm_source=community')->assertOk()
            ->assertSee('rel="canonical" href="'.$url.'"', false)
            ->assertSee('Who is this assessment for?')
            ->assertDontSee('fbevents.js')
            ->assertDontSee('googletagmanager.com');
        $this->assertPrivate($page);

        $this->get('/')->assertOk()->assertSee('href="'.$url.'"', false);
        $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>'.$url.'</loc>', false);
        $this->get('/llms.txt')->assertOk()->assertSee($url, false);
    }

    public function test_preview_exposes_the_score_and_safety_guidance_before_requesting_contact_details(): void
    {
        $answers = ['safety' => 'priority', 'bathing' => 'unknown'] + $this->answers();
        $expected = (new HomeCareAssessment)->report($answers);
        $preview = $this->postJson(route('home-care-assessment.preview'), ['answers' => $answers])
            ->assertOk()->assertSee($expected['score']['display'])->assertSee($expected['safety'])
            ->assertDontSee($expected['steps'][0]['description'])->assertDontSee($expected['hours']['display']);
        $this->assertPrivate($preview);

        foreach (['report', 'download', 'email'] as $action) {
            $payload = ['answers' => $answers];
            if ($action === 'email') {
                $payload['email'] = self::EMAIL;
            }
            $this->postJson(route('home-care-assessment.'.$action), $payload)->assertForbidden();
        }
        $this->assertDatabaseCount('leads', 0);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_only_a_completed_assessment_can_submit_valid_contact_details_separately(): void
    {
        $url = route('home-care-assessment.contact');
        $this->postJson(route('home-care-assessment.preview'), ['answers' => ['subject' => 'self']])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.living');
        $this->postJson($url, self::CONTACT)->assertForbidden();

        $payload = ['answers' => $this->answers()];
        $this->postJson(route('home-care-assessment.preview'), $payload)->assertOk();
        $this->postJson($url, ['name' => '   ', 'email' => 'invalid', 'zip' => 'ABC12'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'zip']);
        $this->postJson($url, ['zip' => '1234'] + self::CONTACT)
            ->assertUnprocessable()->assertJsonValidationErrors('zip');
        $this->postJson($url, ['zip' => 27514, 'consent_to_contact' => 'false'] + self::CONTACT)
            ->assertUnprocessable()->assertJsonValidationErrors(['zip', 'consent_to_contact']);
        $this->postJson($url, self::CONTACT + $payload)->assertUnprocessable();
        $this->postJson(route('home-care-assessment.report'), $payload)->assertForbidden();
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_retries_save_one_contact_without_saving_answers_or_requesting_follow_up(): void
    {
        $this->submitContact(['email' => strtoupper(self::EMAIL)] + self::CONTACT);
        $this->submitContact();

        $lead = Lead::query()->sole();
        $this->assertSame('assessment', $lead->lead_type);
        $this->assertSame('home_care_assessment', $lead->source);
        $this->assertSame('closed', $lead->status);
        $this->assertSame(self::CONTACT['name'], $lead->name);
        $this->assertSame(self::EMAIL, $lead->email);
        $this->assertSame(self::CONTACT['zip'], $lead->zip);
        $this->assertSame($lead->zip, $lead->location);
        $this->assertSame(['consent_to_contact' => false], $lead->data);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_requesting_follow_up_records_consent_without_automatically_sending_a_report(): void
    {
        $this->submitContact();
        $this->submitContact(self::CONTACT + ['consent_to_contact' => true]);
        $this->assertSame(['consent_to_contact' => true], Lead::query()->sole()->data);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_contacts_at_different_care_locations_do_not_inherit_follow_up_consent(): void
    {
        $this->submitContact(self::CONTACT + ['consent_to_contact' => true]);
        $this->submitContact(['zip' => '27514'] + self::CONTACT);

        $this->assertDatabaseCount('leads', 2);
        $this->assertSame(['consent_to_contact' => false], Lead::query()->where('zip', '27514')->sole()->data);
    }

    public function test_full_report_and_pdf_are_available_after_contact_submission_without_an_account(): void
    {
        $this->submitContact();
        $payload = ['answers' => $this->answers()];
        $expected = (new HomeCareAssessment)->report($payload['answers']);
        $report = $this->postJson(route('home-care-assessment.report'), $payload)->assertOk()
            ->assertSee('your father')->assertSee($expected['headline'])
            ->assertSee($expected['score']['display'])->assertSee($expected['hours']['display'])
            ->assertSee($expected['steps'][0]['description'])->assertSee('Support network')
            ->assertSee(route('home-care-assessment.email'), false)
            ->assertSee(route('landing.get-care'), false);
        $this->assertPrivate($report);

        $pdf = $this->postJson(route('home-care-assessment.download'), $payload)->assertOk()
            ->assertDownload(HomeCareReportPdf::FILENAME)->assertHeader('Content-Type', 'application/pdf');
        $this->assertPrivate($pdf);
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_only_complete_answers_on_the_active_branch_are_accepted(): void
    {
        $this->submitContact();
        $url = route('home-care-assessment.report');
        $this->post($url, ['answers' => $this->answers()])->assertBadRequest()->assertSessionMissing('_old_input');
        $this->postJson($url.'?answers[subject]=self', ['answers' => $this->answers()])->assertBadRequest();
        $this->postJson($url, ['answers' => ['subject' => 'self']])->assertJsonValidationErrors('answers.living');
        $answers = ['visits' => 'never'] + $this->answers();
        $this->postJson($url, ['answers' => $answers])->assertJsonValidationErrors('answers');
        unset($answers['helpers']);
        $this->postJson($url, ['answers' => $answers])->assertOk()
            ->assertDontSee('Support network')->assertSee('There are no regular visits.');

        $invalid = ['answers' => ['meals' => '<script>'] + $this->answers(), 'email' => self::EMAIL];
        foreach (['report', 'download', 'email'] as $action) {
            $this->postJson(route('home-care-assessment.'.$action), $invalid)
                ->assertUnprocessable()->assertJsonValidationErrors('answers.meals');
        }
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_changing_supervision_removes_the_estimate_and_rejects_stale_schedule_answers(): void
    {
        $this->submitContact();
        $url = route('home-care-assessment.report');
        $answers = ['supervision' => 'priority', 'coverage' => 'few', 'duration' => 'routine'] + $this->answers();
        $this->postJson($url, ['answers' => $answers])->assertUnprocessable()->assertJsonValidationErrors('answers');
        unset($answers['coverage'], $answers['duration']);
        $report = $this->postJson($url, ['answers' => $answers])->assertOk()->viewData('report');
        $this->assertNull($report['hours']['low']);
        $this->assertNull($report['hours']['high']);
        $this->assertNotEmpty($report['hours']['basis']);
    }

    public function test_report_displays_the_uncertainty_range_and_uncovered_hours_calculated_from_answers(): void
    {
        $this->submitContact();
        $answers = [
            'transfer' => 'unknown', 'bathing' => 'unknown', 'medication' => 'priority',
            'supervision' => 'steady', 'coverage' => 'most', 'duration' => 'combined',
        ] + $this->answers();
        $score = (new HomeCareAssessment)->report($answers)['score'];
        $this->postJson(route('home-care-assessment.report'), ['answers' => $answers])->assertOk()
            ->assertSee($score['low'].'–'.$score['high'])
            ->assertSee('8–18 hrs');
    }

    public function test_email_delivers_a_personalized_pdf_only_to_the_requested_inbox_without_creating_another_lead(): void
    {
        $this->submitContact();
        $response = $this->sendReport(self::EMAIL)->assertOk()->assertJson(['sent' => true]);
        $this->assertPrivate($response);
        $message = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertCount(1, $message->getTo());
        $this->assertSame(self::EMAIL, $message->getTo()[0]->getAddress());
        $this->assertEmpty($message->getCc());
        $this->assertEmpty($message->getBcc());
        $expected = (new HomeCareAssessment)->report($this->answers());
        foreach ([$message->getHtmlBody(), $message->getTextBody()] as $body) {
            $this->assertStringContainsString('your father', $body);
            $this->assertStringContainsString($expected['headline'], $body);
            $this->assertStringContainsString($expected['score']['display'].'/'.$expected['score']['max'], $body);
            $this->assertStringContainsString($expected['hours']['display'], $body);
        }
        $this->assertCount(1, $message->getAttachments());
        $pdf = $message->getAttachments()[0];
        $this->assertSame(HomeCareReportPdf::FILENAME, $pdf->getFilename());
        $this->assertSame('application/pdf', $pdf->getMediaType().'/'.$pdf->getMediaSubtype());
        $this->assertStringStartsWith('%PDF-', $pdf->getBody());
        $this->assertDatabaseCount('leads', 1);
        $this->assertSame(['consent_to_contact' => false], Lead::query()->sole()->data);
    }

    public function test_invalid_or_suppressed_addresses_do_not_receive_a_report(): void
    {
        $this->submitContact();
        $this->sendReport('invalid')->assertUnprocessable()->assertJsonValidationErrors('email');
        DB::table('staff_access_blocks')->insert([
            'kind' => 'email', 'value' => self::EMAIL, 'reason' => 'Suppressed recipient',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $response = $this->sendReport(self::EMAIL)->assertServiceUnavailable()->assertDontSee(self::EMAIL);
        $this->assertPrivate($response);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_a_log_mailer_cannot_capture_private_reports(): void
    {
        $this->submitContact();
        config(['mail.default' => 'log']);
        Mail::shouldReceive('mailer')->never();
        $this->sendReport(self::EMAIL)->assertServiceUnavailable();
        config(['mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['log', 'smtp']]);
        $this->sendReport(self::EMAIL)->assertServiceUnavailable();
    }

    public function test_email_is_throttled_by_normalized_inbox_and_by_ip(): void
    {
        $this->submitContact();
        for ($i = 0; $i < 3; $i++) {
            $this->sendReport(self::EMAIL)->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.31']);
        $this->sendReport(strtoupper(self::EMAIL))->assertTooManyRequests();

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.32']);
        for ($i = 0; $i < 5; $i++) {
            $this->sendReport("reader$i@example.test")->assertOk();
        }
        $this->sendReport('another@example.test')->assertTooManyRequests();
        $this->assertCount(8, Mail::mailer()->getSymfonyTransport()->messages());
    }

    private function answers(): array
    {
        return ['subject' => 'father'] + HomeCareAssessment::sampleAnswers();
    }

    private function submitContact(array $contact = self::CONTACT): void
    {
        $this->postJson(route('home-care-assessment.preview'), ['answers' => $this->answers()])->assertOk();
        $response = $this->postJson(route('home-care-assessment.contact'), $contact)
            ->assertOk()->assertExactJson(['saved' => true]);
        $this->assertPrivate($response);
    }

    private function sendReport(string $email): TestResponse
    {
        return $this->postJson(route('home-care-assessment.email'), ['answers' => $this->answers(), 'email' => $email]);
    }

    private function assertPrivate(TestResponse $response): void
    {
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
}
