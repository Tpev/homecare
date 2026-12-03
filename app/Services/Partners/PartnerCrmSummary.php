<?php

namespace App\Services\Partners;

use App\Models\PartnerProfile;

class PartnerCrmSummary
{
    /** @return array{new: int, active: int, due: int, won: int} */
    public function for(PartnerProfile $profile): array
    {
        $counts = $profile->leads()->selectRaw(
            "SUM(CASE WHEN sales_status = 'new' THEN 1 ELSE 0 END) AS new_count,
             SUM(CASE WHEN sales_status NOT IN ('won', 'lost') THEN 1 ELSE 0 END) AS active_count,
             SUM(CASE WHEN sales_status NOT IN ('won', 'lost') AND DATE(follow_up_on) <= ? THEN 1 ELSE 0 END) AS due_count,
             SUM(CASE WHEN sales_status = 'won' THEN 1 ELSE 0 END) AS won_count",
            [now()->toDateString()],
        )->first();

        return [
            'new' => (int) ($counts->new_count ?? 0),
            'active' => (int) ($counts->active_count ?? 0),
            'due' => (int) ($counts->due_count ?? 0),
            'won' => (int) ($counts->won_count ?? 0),
        ];
    }
}
