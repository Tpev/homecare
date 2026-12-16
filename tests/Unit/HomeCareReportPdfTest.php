<?php

namespace Tests\Unit;

use App\Services\HomeCareActivities;
use App\Services\HomeCareAssessment;
use App\Services\HomeCareReportPdf;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HomeCareReportPdfTest extends TestCase
{
    public static function scenarios(): array
    {
        return [
            'sample' => [null, []],
            'continuous supervision' => ['priority', ['coverage' => null, 'duration' => null]],
            'safety concerns with long visits' => ['priority', [
                'supervision' => 'support', 'coverage' => 'twice', 'duration' => 'extended',
            ]],
            'no regular visitors' => ['steady', [
                'visits' => 'never', 'helpers' => null, 'coverage' => 'covered', 'duration' => null,
            ]],
            'uncertain answers' => ['unknown', [
                'visits' => 'unknown', 'coverage' => null, 'duration' => null,
            ]],
            'score range' => ['support', [
                'bathing' => 'unknown', 'phone' => 'unknown', 'duration' => 'unknown',
            ]],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_pages_include_the_complete_report_above_the_footer(?string $level, array $overrides): void
    {
        $assessment = new HomeCareAssessment;
        $answers = $assessment->sampleAnswers();
        if ($level !== null) {
            $topics = [...array_keys(HomeCareActivities::TASKS), 'supervision', 'safety', 'company', 'helpers', 'changes'];
            $answers = array_filter($overrides + array_fill_keys($topics, $level)
                + ['subject' => 'other', 'living' => 'shared', 'visits' => 'rarely'] + $answers);
        }
        $report = $assessment->report($assessment->validateAnswers($answers));
        $pdf = (new HomeCareReportPdf)->render($report);

        $this->assertSame(4, substr_count($pdf, '/Type /Page'."\n"));
        // Inspect FPDF's text operations without requiring a system PDF reader in CI.
        preg_match_all("/stream\n(.*?)\nendstream/s", $pdf, $streams);
        $pages = [];
        foreach (array_slice($streams[1], 0, 4) as $page => $stream) {
            $commands = mb_convert_encoding(gzuncompress($stream), 'UTF-8', 'Windows-1252');
            preg_match_all('/BT [\d.]+ ([-\d.]+) Td \((.*?)\) Tj/', $commands, $lines);
            // Header and footer are drawn first. Content must clear the 57 pt footer rule.
            $footer = array_search(($page + 1).' / 4', $lines[2], true);
            $this->assertNotFalse($footer);
            $this->assertGreaterThan(57, min(array_slice($lines[1], $footer + 1)));
            $pages[] = str_replace(['\(', '\)'], ['(', ')'], implode(' ', $lines[2]));
        }
        $this->assertStringContainsString($report['headline'], $pages[0]);
        $this->assertStringContainsString($report['summary'], $pages[0]);
        $this->assertStringContainsString($report['revisit'], $pages[0]);
        $score = $report['score'];
        $this->assertStringContainsString($score['display'].($score['known'] ? '/24' : ''), $pages[0]);
        $this->assertStringNotContainsString('Incomplete/24', $pages[0]);
        $this->assertStringContainsString($score['explanation'], $pages[0]);
        foreach (['display', 'basis', 'note'] as $field) {
            $this->assertStringContainsString($report['hours'][$field], $pages[0]);
        }
        if ($report['safety']) {
            $this->assertStringContainsString($report['safety'], $pages[0]);
        }
        foreach ($report['steps'] as $step) {
            $this->assertStringContainsString($step['description'], $pages[0]);
        }
        $sections = ['Personal care' => 1, 'Independent living' => 2, 'Support and safety' => 3];
        foreach ($report['areas'] as $area) {
            $section = $pages[$sections[$area['section']]];
            foreach (['section', 'name', 'status', 'description', 'action'] as $field) {
                $this->assertStringContainsString($area[$field], $section);
            }
        }
        $this->assertStringContainsString('How to read this report', $pages[3]);
        $this->assertSame(count(HomeCareActivities::SOURCES), substr_count($pdf, '/S /URI'));
    }
}
