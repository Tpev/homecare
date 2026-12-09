<?php

namespace Tests\Unit;

use App\Support\CaregiverPublicIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CaregiverPublicIdentityTest extends TestCase
{
    #[DataProvider('names')]
    public function test_public_names_keep_first_name_and_only_surname_initial(?string $name, string $display, string $initials): void
    {
        $this->assertSame($display, CaregiverPublicIdentity::displayName($name));
        $this->assertSame($initials, CaregiverPublicIdentity::initials($name));
    }

    public static function names(): array
    {
        return [
            'full name' => ['Sarah Johnson', 'Sarah J.', 'SJ'],
            'middle name' => ['Sarah Anne Johnson', 'Sarah J.', 'SJ'],
            'whitespace' => ["  Sarah\t Johnson \n", 'Sarah J.', 'SJ'],
            'unicode' => ['Élodie Öztürk', 'Élodie Ö.', 'ÉÖ'],
            'compound names' => ['Anne-Marie Smith-Jones', 'Anne-Marie S.', 'AS'],
            'suffix' => ['John Smith Jr.', 'John S.', 'JS'],
            'title and suffix' => ['Dr. John Smith III', 'John S.', 'JS'],
            'mononym' => ['Cher', 'Cher', 'C'],
            'empty' => ['', 'Caregiver', 'CG'],
            'missing' => [null, 'Caregiver', 'CG'],
            'markup' => ['<b>Sarah</b> Johnson', 'Sarah J.', 'SJ'],
        ];
    }
}
