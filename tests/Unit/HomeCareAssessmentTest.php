<?php

namespace Tests\Unit;

use App\Services\HomeCareAssessment;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HomeCareAssessmentTest extends TestCase
{
    private const BASELINE = [
        'subject' => 'mother',
        'living' => 'alone',
        'mobility' => 'steady',
        'transfer' => 'steady',
        'bathing' => 'steady',
        'dressing' => 'steady',
        'toileting' => 'steady',
        'eating' => 'steady',
        'meals' => 'steady',
        'household' => 'steady',
        'travel' => 'steady',
        'medication' => 'steady',
        'finances' => 'steady',
        'phone' => 'steady',
        'visits' => 'weekly',
        'company' => 'steady',
        'helpers' => 'steady',
        'safety' => 'steady',
        'changes' => 'steady',
        'supervision' => 'steady',
        'goal' => 'independence',
        'coverage' => 'covered',
    ];

    private function report(array $answers): array
    {
        $assessment = new HomeCareAssessment;

        return $assessment->report($assessment->validateAnswers($answers));
    }

    public function test_living_alone_is_not_treated_as_a_need_for_care(): void
    {
        $report = $this->report(self::BASELINE);

        $this->assertSame('0', $report['score']['display']);
        $this->assertSame(12, $report['score']['known']);
        $this->assertSame('0 hrs', $report['hours']['display']);
        $this->assertStringContainsString('your mother', $report['summary']);
        $this->assertSame(['steady'], array_unique(array_column($report['areas'], 'level')));
        $this->assertStringContainsString('nearby contact', $report['steps'][1]['description']);
        $this->assertNull($report['safety']);
    }

    public function test_no_visits_skips_the_helper_follow_up_without_assuming_loneliness(): void
    {
        $answers = ['visits' => 'never'] + self::BASELINE;
        unset($answers['helpers']);
        $report = $this->report($answers);

        $this->assertSame('0', $report['score']['display']);
        $this->assertSame('0 hrs', $report['hours']['display']);
        $this->assertNotContains('Support network', array_column($report['areas'], 'name'));
        $this->assertSame('steady', array_column($report['areas'], 'level', 'name')['Time together']);
    }

    public function test_daily_visits_do_not_cancel_out_a_request_for_more_company(): void
    {
        $report = $this->report(['visits' => 'daily', 'company' => 'priority'] + self::BASELINE);

        $this->assertSame('0', $report['score']['display']);
        $this->assertSame('priority', array_column($report['areas'], 'level', 'name')['Time together']);
        $this->assertStringContainsString('existing visit', $report['steps'][2]['description']);
    }

    public function test_personal_goals_shape_the_follow_up_without_changing_the_estimates(): void
    {
        $independence = $this->report(self::BASELINE);
        $respite = $this->report(['goal' => 'relief'] + self::BASELINE);

        $this->assertSame($independence['score'], $respite['score']);
        $this->assertSame($independence['hours'], $respite['hours']);
        $this->assertStringContainsString('independently', $independence['revisit']);
        $this->assertStringContainsString('real break', $respite['revisit']);
    }

    public function test_unconfirmed_essential_care_is_reviewed_before_suggesting_zero_hours(): void
    {
        $answers = ['visits' => 'never', 'eating' => 'priority'] + self::BASELINE;
        unset($answers['helpers']);
        $report = $this->report($answers);

        $this->assertSame('2', $report['score']['display']);
        $this->assertNull($report['hours']['low']);
        $this->assertStringContainsString('hands-on help', $report['safety']);
        $this->assertStringContainsString('no regular visits', $report['summary']);
    }

    public function test_check_ins_are_recognized_even_if_the_activity_score_is_zero(): void
    {
        $report = $this->report(['supervision' => 'support'] + self::BASELINE);
        $this->assertSame('0', $report['score']['display']);
        $this->assertStringContainsString('regular check-ins', $report['headline']);
        $this->assertStringContainsString('one week', $report['revisit']);
    }

    public function test_meals_and_companionship_can_be_combined_into_one_practical_visit(): void
    {
        $report = $this->report([
            'meals' => 'support', 'company' => 'support', 'coverage' => 'one', 'duration' => 'combined',
        ] + self::BASELINE);

        $this->assertSame('1', $report['score']['display']);
        $this->assertSame('2–3 hrs', $report['hours']['display']);
        $this->assertStringContainsString('meal', $report['steps'][0]['description']);
        $this->assertStringContainsString('shared', $report['steps'][2]['description']);
    }

    public function test_unknown_answers_are_not_scored_as_either_independence_or_need(): void
    {
        $answers = ['subject' => 'self'] + array_fill_keys(array_keys(self::BASELINE), 'unknown');
        unset($answers['coverage']);
        $report = $this->report($answers);

        $this->assertSame('Incomplete', $report['score']['display']);
        $this->assertSame(0, $report['score']['known']);
        $this->assertSame(12, $report['score']['unknown']);
        $this->assertNull($report['hours']['low']);
        $this->assertNull($report['hours']['high']);
        $this->assertSame(['unknown'], array_unique(array_column($report['areas'], 'level')));
        $this->assertSame('you', $report['person']);
        $this->assertStringContainsString('care professional', $report['safety']);
    }

    public function test_priorities_come_before_milder_concerns_and_shape_the_week(): void
    {
        $report = $this->report([
            'subject' => 'father',
            'mobility' => 'support',
            'meals' => 'priority',
            'living' => 'caregiver',
        ] + self::BASELINE);

        $this->assertStringContainsString('your father', $report['summary']);
        $this->assertStringContainsString('meal preparation and getting around', $report['summary']);
        $this->assertSame(array_column($report['areas'], 'action', 'name')['Meal preparation'], $report['steps'][0]['description']);
        $this->assertStringContainsString('live-in caregiver', $report['steps'][1]['description']);
    }

    public function test_overstretched_helpers_receive_an_action_even_when_daily_tasks_are_covered(): void
    {
        $report = $this->report(['helpers' => 'priority'] + self::BASELINE);

        $this->assertSame('0', $report['score']['display']);
        $this->assertStringContainsString('break', $report['summary']);
        $this->assertStringContainsString('break', $report['steps'][2]['description']);
    }

    public function test_falls_and_major_changes_always_surface_safety_guidance(): void
    {
        foreach ([['safety' => 'support'], ['safety' => 'priority'], ['changes' => 'priority'], ['safety' => 'priority', 'changes' => 'priority']] as $answers) {
            $report = $this->report($answers + self::BASELINE);
            $this->assertSame('0', $report['score']['display']);
            $this->assertSame('0 hrs', $report['hours']['display']);
            $this->assertStringContainsString('safety', $report['headline']);
            $this->assertStringContainsString('911', $report['safety']);
            $this->assertStringContainsString('health professional', $report['steps'][0]['description']);
        }
    }

    public function test_only_daily_activities_affect_the_score_and_uncertainty_is_visible(): void
    {
        $answers = [
            'transfer' => 'support', 'meals' => 'support', 'medication' => 'priority',
            'finances' => 'unknown', 'phone' => 'unknown',
        ] + self::BASELINE;
        $score = $this->report($answers)['score'];
        $this->assertSame(24, $score['max']);
        $this->assertSame(4, $score['low']);
        $this->assertSame(8, $score['high']);
        $this->assertSame('4–8', $score['display']);
        $this->assertSame(10, $score['known']);
        $this->assertSame(2, $score['unknown']);
        $this->assertSame(2, $score['some']);
        $this->assertSame(1, $score['extensive']);
        $this->assertNotEmpty($score['explanation']);

        $differentContext = [
            'subject' => 'self', 'living' => 'shared', 'visits' => 'daily', 'helpers' => 'priority',
            'company' => 'priority', 'safety' => 'priority', 'changes' => 'priority',
            'supervision' => 'support', 'coverage' => 'daily', 'duration' => 'extended',
        ] + $answers;
        $this->assertSame($score, $this->report($differentContext)['score']);
    }

    public function test_full_support_can_be_in_place_even_with_the_maximum_activity_score(): void
    {
        $answers = array_fill_keys([
            'mobility', 'transfer', 'bathing', 'dressing', 'toileting', 'eating',
            'meals', 'household', 'travel', 'medication', 'finances', 'phone',
        ], 'priority') + self::BASELINE;
        $report = $this->report($answers);
        $this->assertSame(24, $report['score']['low']);
        $this->assertSame(24, $report['score']['high']);
        $this->assertSame(12, $report['score']['extensive']);
        $this->assertSame('24', $report['score']['display']);
        $this->assertSame('0 hrs', $report['hours']['display']);
    }

    public function test_hours_reflect_the_uncovered_visits_and_duration_independently_of_the_activity_score(): void
    {
        foreach ([
            ['one', 'short', 0.5, 1],
            ['few', 'routine', 2, 6],
            ['most', 'combined', 8, 18],
            ['daily', 'short', 3.5, 7],
            ['twice', 'extended', 42, 70],
        ] as [$coverage, $duration, $low, $high]) {
            $report = $this->report(['coverage' => $coverage, 'duration' => $duration] + self::BASELINE);
            $this->assertSame('0', $report['score']['display']);
            $hours = $report['hours'];
            $this->assertEquals($low, $hours['low']);
            $this->assertEquals($high, $hours['high']);
            $this->assertSame("{$low}–{$high} hrs", $hours['display']);
            $this->assertNotEmpty($hours['basis']);
            $this->assertNotEmpty($hours['note']);
        }
    }

    public function test_continuous_supervision_or_unresolved_scheduling_questions_prevent_a_numeric_estimate(): void
    {
        foreach ([
            ['supervision' => 'priority'],
            ['supervision' => 'unknown'],
            ['coverage' => 'unknown'],
            ['coverage' => 'daily', 'duration' => 'unknown'],
        ] as $case) {
            $hours = $this->report($case + array_diff_key(self::BASELINE, ['coverage' => true]))['hours'];
            $this->assertNull($hours['low']);
            $this->assertNull($hours['high']);
            $this->assertSame('Review needed', $hours['display']);
            $this->assertNotEmpty($hours['basis']);
        }
    }

    public function test_sample_has_an_explainable_score_and_visit_calculation(): void
    {
        $report = $this->report(HomeCareAssessment::sampleAnswers());
        $this->assertSame('6', $report['score']['display']);
        $this->assertSame(2, $report['score']['some']);
        $this->assertSame(2, $report['score']['extensive']);
        $this->assertSame('4–9 hrs', $report['hours']['display']);
        $this->assertStringContainsString('2–3 visits', $report['hours']['basis']);
        $this->assertStringContainsString('2–3 hrs', $report['hours']['basis']);
    }

    public function test_grouped_steps_include_every_activity_once_and_keep_them_individually_answerable(): void
    {
        $assessment = new HomeCareAssessment;
        $groups = array_column($assessment->steps(), 'activities');
        $this->assertCount(4, $groups);
        foreach ($groups as $activities) {
            $this->assertCount(3, $activities);
            foreach ($activities as $activity) {
                $this->assertSame(['steady', 'support', 'priority', 'unknown'], array_column($activity['options'], 'value'));
            }
        }
        $this->assertSame(array_slice(array_keys(self::BASELINE), 2, 12), array_column(array_merge(...$groups), 'id'));
    }

    public static function invalidAnswers(): array
    {
        return [
            'extra answer' => [['notes' => 'Some free text'] + self::BASELINE],
            'missing visible follow-up' => [array_diff_key(self::BASELINE, ['helpers' => true])],
            'stale hidden follow-up' => [['visits' => 'never'] + self::BASELINE],
            'missing coverage' => [array_diff_key(self::BASELINE, ['coverage' => true])],
            'stale coverage for continuous supervision' => [['supervision' => 'priority'] + self::BASELINE],
            'stale coverage when supervision is unclear' => [['supervision' => 'unknown'] + self::BASELINE],
            'missing duration' => [['coverage' => 'few'] + self::BASELINE],
            'stale duration when covered' => [['duration' => 'routine'] + self::BASELINE],
            'client supplied score' => [['score' => 24] + self::BASELINE],
            'unknown choice' => [['subject' => 'uncle'] + self::BASELINE],
            'nested input' => [['meals' => ['steady']] + self::BASELINE],
            'non-string value' => [['safety' => true] + self::BASELINE],
        ];
    }

    #[DataProvider('invalidAnswers')]
    public function test_only_complete_answers_matching_the_active_branch_are_accepted(array $answers): void
    {
        $this->expectException(ValidationException::class);
        (new HomeCareAssessment)->validateAnswers($answers);
    }

    public function test_every_offered_choice_has_a_report_and_no_internal_copy_is_sent_in_questions(): void
    {
        $assessment = new HomeCareAssessment;
        $questions = $assessment->questions();
        $this->assertEqualsCanonicalizing([...array_keys(self::BASELINE), 'duration'], array_column($questions, 'id'));
        foreach ($questions as $question) {
            $this->assertArrayNotHasKey('choices', $question);
            foreach ($question['options'] as $option) {
                $answers = [$question['id'] => $option['value']] + HomeCareAssessment::sampleAnswers();
                if ($answers['visits'] === 'never') {
                    unset($answers['helpers']);
                }
                if (in_array($answers['supervision'], ['priority', 'unknown'], true)) {
                    unset($answers['coverage'], $answers['duration']);
                } elseif (in_array($answers['coverage'], ['covered', 'unknown'], true)) {
                    unset($answers['duration']);
                }
                $report = $assessment->report($assessment->validateAnswers($answers));
                $this->assertCount(isset($answers['helpers']) ? 17 : 16, $report['areas']);
                $this->assertCount(3, $report['steps']);
                $this->assertNotEmpty($report['summary']);
            }
        }
    }
}
