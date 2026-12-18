<?php

namespace App\Http\Controllers;

use App\Models\SmsMessage;
use App\Services\Messaging\SmsMediaService;
use App\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\HeaderUtils;

class SmsMediaController extends Controller
{
    public function show(Request $request, SmsMessage $message, int $index, SmsMediaService $media)
    {
        $actor = $request->user()?->fresh();
        abort_unless($actor && StaffAccess::allowsUser($actor) && ($actor->canUseContactCenter()
            || ($message->lead_id && $actor->canAccessCrm())
            || ($message->caregiver_user_id && $actor->canAccessCaregiverCrm())), 403);

        return $this->respond($request, $message, $index, $media, $request->boolean('download'));
    }

    public function shared(Request $request, SmsMessage $message, int $index, SmsMediaService $media)
    {
        if (! $request->hasValidSignature()) {
            return response()->view('sms.media-unavailable', [
                'title' => 'This download link is no longer available',
                'description' => 'The link has expired or is incomplete. Ask the sender to send the file again.',
            ], 403)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }
        abort_unless($message->direction === SmsMessage::DIRECTION_OUTGOING && isset($message->media[$index]['path']), 404);

        return $this->respond($request, $message, $index, $media, ($message->media[$index]['delivery'] ?? '') !== 'mms');
    }

    private function respond(Request $request, SmsMessage $message, int $index, SmsMediaService $media, bool $download)
    {
        try {
            $file = $media->file($message, $index);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            // Provider URLs may contain credentials/signatures; never log exception text.
            Log::warning('SMS attachment retrieval failed', ['message_id' => $message->id, 'index' => $index]);

            return response()->view('sms.media-unavailable', [], 503)->header('Cache-Control', 'private, no-store');
        }
        $inline = ! $download && in_array($file['mime'], [...SmsMediaService::PHOTO_TYPES, 'image/webp'], true);

        return response()->file($file['path'], [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $file['name'], preg_replace('/[^A-Za-z0-9._ -]/', '_', $file['name'])),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
