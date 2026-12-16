<?php

namespace App\Http\Controllers;

use App\Models\CareBooking;
use App\Services\CustomerCare\CleanupReview;
use App\Services\CustomerCare\PastVisitReview;
use App\Services\CustomerCare\SilentCleanup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class CareCleanupController extends Controller
{
    public function index(Request $http, PastVisitReview $visits): View
    {
        SilentCleanup::authorize($http->user());
        $http->validate(['before' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'search' => 'nullable|string|max:100']);
        $before = $http->input('before') ?: today()->toDateString();
        $search = trim((string) $http->input('search'));
        $bookings = CareBooking::where('status', 'scheduled')->where('scheduled_end_at', '<', $before)
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($q) use ($search) {
                    if (ctype_digit(ltrim($search, '#'))) {
                        $id = (int) ltrim($search, '#');
                        $q->whereKey($id)->orWhere('care_request_id', $id)->orWhere('care_plan_id', $id)
                            ->orWhereHas('carePlan', fn ($p) => $p->where('source_care_request_id', $id));
                    } else {
                        $q->whereHas('family', fn ($f) => $f->where('name', 'like', '%'.$search.'%'))
                            ->orWhereHas('caregiver', fn ($c) => $c->where('name', 'like', '%'.$search.'%'));
                    }
                });
            })
            ->orderBy('family_account_id')->orderBy('scheduled_start_at')->orderBy('id')
            ->paginate(SilentCleanup::BATCH_SIZE)->withQueryString();
        $review = new CleanupReview(null);
        $visits->inspect($bookings->getCollection(), $review);

        return view('customer-care.cleanup.index', compact('review', 'bookings', 'search', 'before'));
    }

    public function archive(Request $http, int $requestId, SilentCleanup $cleanup): View
    {
        return view('customer-care.cleanup.review', $cleanup->preview($http->user(), $requestId));
    }

    public function preview(Request $http, SilentCleanup $cleanup): View
    {
        SilentCleanup::authorize($http->user());
        $data = $http->validate([
            'bookings' => 'required|array|min:1|max:'.SilentCleanup::BATCH_SIZE,
            'bookings.*' => 'integer|min:1|distinct',
        ]);

        return view('customer-care.cleanup.review', $cleanup->preview($http->user(), null, array_values(array_map('intval', $data['bookings']))));
    }

    public function apply(Request $http, SilentCleanup $cleanup): RedirectResponse
    {
        SilentCleanup::authorize($http->user());
        try {
            $data = $http->validate([
                'preview' => 'required|string|max:10000', 'verified' => 'accepted',
                'reason' => 'required|string|min:5|max:1000',
            ]);
            $review = $cleanup->confirm($http->user(), $data['preview'], trim($data['reason']));
        } catch (ValidationException $e) {
            return redirect()->route('customer-care.cleanup')->withErrors($e->errors());
        }
        $status = ($review->root ? 'Request #'.$review->root->id.' archived. ' : '')
            .$review->visitCount().' past '.\Illuminate\Support\Str::plural('visit', $review->visitCount()).' cancelled. History retained. No notifications sent.';

        return redirect()->route('customer-care.cleanup')->with('status', $status);
    }
}
