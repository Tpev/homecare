<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\User;
use App\Services\ContactCenter\ContactResolver;
use App\Services\ContactCenter\ThreadHistory;
use App\Services\Messaging\TwilioSmsClient;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ContactCenterCardController extends Controller
{
    public function __invoke(Request $request, string $type, int $id, ThreadHistory $history, ContactResolver $resolver): View
    {
        $actor = $request->user()->fresh();
        abort_unless($actor?->canUseContactCenter(), 403);

        // CS may inspect an existing SMS contact without being granted access to the CRM.
        $record = $type === 'lead'
            ? Lead::findOrFail($id)
            : User::where('role', 'caregiver')->whereNull('access_revoked_at')->findOrFail($id);
        $phone = TwilioSmsClient::validPhone($record->phone);
        abort_unless($phone && $history->hasContact($phone), 404);
        $match = collect($resolver->resolve([$phone], $actor)[$phone] ?? [])
            ->first(fn ($item) => $item['type'] === $type && $item['id'] === $id);
        abort_unless($match, 404);

        $details = ['Phone' => $record->phone, 'Email' => $record->email];
        if ($record instanceof Lead) {
            $details += [
                'Company' => $record->company,
                'Location' => $record->location,
                'Lead type' => Str::headline((string) $record->lead_type),
                'Stage' => Str::headline((string) $record->status),
                'Source' => Str::headline((string) $record->source),
                'Contact preference' => $record->do_not_contact_at ? 'Do not contact' : null,
            ];
        } else {
            $profile = $record->caregiverProfile;
            $details += [
                'Location' => implode(', ', array_filter([$record->city, $record->state])),
                'Profile status' => Str::headline((string) $profile?->status),
                'Service ZIP' => $profile?->service_area_zip,
                'Experience' => isset($profile->years_experience) ? $profile->years_experience.' years' : null,
            ];
        }

        return view('customer-care.contact-center-card', [
            'contact' => $match, 'details' => array_filter($details, 'filled'),
        ]);
    }
}
