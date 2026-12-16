<?php

namespace App\Services;

use FPDF;

class HomeCareReportPdf
{
    public const FILENAME = 'lolo-home-care-report.pdf';

    private const GREEN = [23, 63, 53];

    private const INK = [57, 78, 71];

    private const CLAY = [167, 71, 54];

    private const RULE = [214, 224, 219];

    /** Render the same server-generated assessment for download and email, entirely in memory. */
    public function render(array $report): string
    {
        $pdf = new FPDF('P', 'pt', 'Letter');
        $pdf->SetTitle('Your home care report');
        $pdf->SetAuthor('LoLo Care');
        $pdf->SetMargins(40, 0, 40);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetDrawColor(...self::RULE);
        $pdf->AliasNbPages();

        $this->page($pdf);
        $this->overview($pdf, $report);

        foreach (collect($report['areas'])->groupBy('section') as $section => $areas) {
            $this->page($pdf);
            $this->details($pdf, $section, $areas->all());
        }

        return $pdf->Output('S');
    }

    private function page(FPDF $pdf): void
    {
        $pdf->AddPage();
        $pdf->SetY(21);
        $this->font($pdf, 32, self::GREEN, 'B', 'Times');
        $pdf->Cell(78, 35, 'LoLo');
        $this->font($pdf, 16, self::GREEN);
        $pdf->Cell(48, 41, 'Care');
        $pdf->SetFillColor(...self::CLAY);
        $pdf->Rect(44, 58, 69, 2, 'F');
        $pdf->SetY(25);
        $this->font($pdf, 10, self::GREEN, 'B');
        $pdf->Cell(0, 16, 'HOME CARE ASSESSMENT', 0, 1, 'R');
        $this->font($pdf, 10, self::INK);
        $pdf->Cell(0, 16, now()->format('F j, Y'), 0, 1, 'R');
        $pdf->Line(43, 76, 569, 76);

        $pdf->Line(43, 735, 569, 735);
        $pdf->SetY(744);
        $this->font($pdf, 9.5, self::INK);
        $pdf->Cell(455, 15, 'Based on your answers. For care planning only. This report does not replace medical advice.');
        $pdf->Cell(0, 15, $pdf->PageNo().' / {nb}', 0, 0, 'R');
        $pdf->SetY(95);
    }

    private function overview(FPDF $pdf, array $report): void
    {
        $this->font($pdf, 10, self::CLAY, 'B');
        $pdf->Cell(0, 16, strtoupper('A plan for '.$report['person']), 0, 1);
        $pdf->Ln(4);
        $this->font($pdf, 26, self::GREEN, 'B', 'Times');
        $pdf->MultiCell(0, 29, $this->encode($report['headline']), 0, 'L');
        $pdf->Ln(7);
        $this->font($pdf, 12.5, self::INK);
        $pdf->MultiCell(0, 17, $this->encode($report['summary']), 0, 'L');

        $score = $report['score'];
        $hours = $report['hours'];
        $top = $pdf->GetY() + 16;
        $this->metric($pdf, 43, $top, 'LoLo support score',
            $score['display'].($score['known'] ? '/'.$score['max'] : ''),
            $score['explanation'], self::GREEN, [255, 255, 255]);
        $left = $pdf->GetY();
        $this->metric($pdf, 313, $top, 'Extra help per week', $hours['display'],
            trim($hours['basis'].' '.$hours['note']), [255, 246, 230], self::GREEN);
        $pdf->SetY(max($left, $pdf->GetY()));

        if ($report['safety']) {
            $pdf->Ln(13);
            $top = $pdf->GetY();
            $this->font($pdf, 11, self::CLAY, 'B');
            $pdf->SetX(52);
            $pdf->MultiCell(0, 15, $this->encode($report['safety']), 0, 'L');
            $pdf->SetFillColor(...self::CLAY);
            $pdf->Rect(43, $top, 3, $pdf->GetY() - $top, 'F');
        }

        $pdf->Ln(20);
        $this->font($pdf, 21, self::GREEN, 'B', 'Times');
        $pdf->Cell(0, 24, 'A plan for this week', 0, 1);
        $pdf->Ln(9);
        foreach ($report['steps'] as $step) {
            $top = $pdf->GetY();
            $pdf->Line(43, $top, 569, $top);
            $pdf->Ln(11);
            $this->font($pdf, 11.5, self::GREEN, 'B');
            $pdf->Cell(135, 16, $this->encode($step['title']));
            $this->font($pdf, 11.5, self::INK);
            $pdf->MultiCell(0, 16, $this->encode($step['description']), 0, 'L');
            $pdf->Ln(11);
        }

        $top = max(635, $pdf->GetY() + 4);
        $pdf->SetFillColor(238, 246, 241);
        $pdf->Rect(43, $top, 526, 80, 'F');
        $pdf->SetXY(58, $top + 12);
        $this->font($pdf, 12, self::GREEN, 'B');
        $pdf->Cell(0, 16, 'When to check in again', 0, 1);
        $pdf->Ln(3);
        $pdf->SetX(58);
        $this->font($pdf, 11.5, self::INK);
        $pdf->MultiCell(496, 15, $this->encode($report['revisit']), 0, 'L');
    }

    private function metric(FPDF $pdf, float $x, float $top, string $label, string $value, string $explanation, array $background, array $color): void
    {
        $pdf->SetFillColor(...$background);
        $pdf->Rect($x, $top, 256, 78, 'F');
        $pdf->SetXY($x + 12, $top + 11);
        $this->font($pdf, 11, $color, 'B');
        $pdf->Cell(230, 15, $label, 0, 2);
        $this->font($pdf, 27, $color, 'B', 'Times');
        $pdf->Cell(230, 37, $this->encode($value));
        $pdf->SetXY($x - 2, $top + 87);
        $this->font($pdf, 11, self::INK);
        $pdf->MultiCell(258, 14.5, $this->encode($explanation), 0, 'L');
    }

    private function details(FPDF $pdf, string $section, array $areas): void
    {
        $scored = $section !== 'Support and safety';
        $this->font($pdf, 10, self::CLAY, 'B');
        $pdf->Cell(0, 16, $scored ? 'DAILY ACTIVITIES' : 'ADDITIONAL CONSIDERATIONS', 0, 1);
        $pdf->Ln(4);
        $this->font($pdf, 26, self::GREEN, 'B', 'Times');
        $pdf->Cell(0, 30, $this->encode($section), 0, 1);
        $pdf->Ln(8);
        if ($scored) {
            $this->counts($pdf, $areas);
        } else {
            $this->font($pdf, 11.5, self::INK);
            $pdf->MultiCell(0, 16, 'Consider these factors alongside the score. A safety concern can need attention even when everyday tasks are manageable.', 0, 'L');
            $pdf->Ln(16);
        }

        foreach ($areas as $area) {
            $top = $pdf->GetY();
            $pdf->Line(43, $top, 569, $top);
            $pdf->Ln($scored ? 16 : 9);
            $this->font($pdf, 12, self::GREEN, 'B');
            $pdf->MultiCell(140, 16, $this->encode($area['name']), 0, 'L');
            $color = match ($area['level']) {
                'steady' => [39, 111, 87],
                'support' => [144, 92, 12],
                'priority' => self::CLAY,
                'unknown' => [81, 98, 119],
            };
            $this->font($pdf, 10, $color, 'B');
            $pdf->Cell(140, 19, $this->encode($area['status']));

            $pdf->SetXY(180, $top + ($scored ? 16 : 9));
            $this->font($pdf, $scored ? 12 : 11, self::GREEN, 'B');
            $pdf->MultiCell(0, $scored ? 16 : 14, $this->encode($area['description']), 0, 'L');
            $pdf->Ln(4);
            $pdf->SetX(180);
            $this->font($pdf, $scored ? 12 : 11, self::INK);
            $pdf->MultiCell(0, $scored ? 16 : 14, $this->encode($area['action']), 0, 'L');
            $pdf->SetY(max($top + ($scored ? 81 : 61), $pdf->GetY() + 9));
        }

        if (! $scored) {
            $this->method($pdf);
        }
    }

    private function counts(FPDF $pdf, array $areas): void
    {
        $counts = array_count_values(array_column($areas, 'level'));
        $labels = [
            'steady' => 'Independent',
            'support' => 'Some help',
            'priority' => 'Extensive help',
            'unknown' => 'Unsure',
        ];
        $top = $pdf->GetY();
        $pdf->SetFillColor(238, 246, 241);
        $pdf->Rect(43, $top, 526, 57, 'F');
        $x = 43;
        foreach ($labels as $key => $label) {
            $pdf->SetXY($x, $top + 7);
            $this->font($pdf, 20, self::GREEN, 'B', 'Times');
            $pdf->Cell(131.5, 23, (string) ($counts[$key] ?? 0), 0, 2, 'C');
            $this->font($pdf, 10.5, self::GREEN);
            $pdf->Cell(131.5, 16, $label, 0, 0, 'C');
            $x += 131.5;
        }
        $pdf->SetY($top + 74);
    }

    private function method(FPDF $pdf): void
    {
        $pdf->SetY(max(526, $pdf->GetY() + 10));
        $this->font($pdf, 20, self::GREEN, 'B', 'Times');
        $pdf->Cell(0, 24, 'How to read this report', 0, 1);
        $pdf->Ln(5);
        $this->font($pdf, 11, self::INK);
        $pdf->MultiCell(0, 14, 'LoLo gives each of 12 activities 0 points for independence, 1 for some help or 2 for extensive help. Higher scores indicate more assistance. An unsure answer adds 0 to 2 points, so the score can be a range.', 0, 'L');
        $pdf->Ln(5);
        $pdf->MultiCell(0, 14, 'Weekly hours reflect gaps in the current schedule and the length of visits. Family, friends or paid caregivers may share this time. These planning estimates cannot determine medical needs or eligibility for benefits.', 0, 'L');
        $pdf->Ln(9);
        $this->font($pdf, 10, self::GREEN, 'B');
        $pdf->Cell(0, 14, 'These sources informed the topics. The LoLo score and estimates have not been clinically validated.', 0, 1);
        $this->font($pdf, 10, self::GREEN, 'U');
        foreach ([
            'Hartford Institute for Geriatric Nursing, Katz Index of Independence in Activities of Daily Living' => HomeCareActivities::SOURCES['katz'],
            'Hartford Institute for Geriatric Nursing, Lawton Instrumental Activities of Daily Living Scale' => HomeCareActivities::SOURCES['lawton'],
            'Medicaid.gov, Functional Assessments and Quality Improvement' => HomeCareActivities::SOURCES['cms'],
            'NC Medicaid, Personal Care Services in Home Settings, Appendix A on unmet needs' => HomeCareActivities::SOURCES['nc'],
        ] as $title => $url) {
            $pdf->Cell(0, 14, $title, 0, 1, 'L', false, $url);
        }
    }

    private function font(FPDF $pdf, float $size, array $color, string $style = '', string $family = 'Helvetica'): void
    {
        $pdf->SetFont($family, $style, $size);
        $pdf->SetTextColor(...$color);
    }

    private function encode(string $text): string
    {
        // FPDF's built-in fonts use Windows-1252, including curly quotes.
        return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }
}
