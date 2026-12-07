<?php

namespace App\Services\Messaging;

use App\Models\SmsMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SmsMediaService
{
    public const MAX_FILES = 5;

    public const MAX_FILE_KB = 10240;

    public const MAX_TOTAL_BYTES = 20 * 1024 * 1024;

    // Leave room beneath Twilio's 5 MB limit for the message itself.
    public const MMS_BYTES = 4500000;

    public const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    /** Validate content, not the browser's declared MIME type or file extension. */
    public function describeUploads(array $uploads): array
    {
        Validator::make(['attachments' => $uploads], [
            'attachments' => ['array', 'max:'.self::MAX_FILES],
            'attachments.*' => ['required', 'file', 'min:0.001', 'max:'.self::MAX_FILE_KB, 'mimetypes:image/jpeg,image/png,image/gif,application/pdf'],
        ], [
            'attachments.max' => 'Attach up to 5 files per message.',
            'attachments.*.max' => 'Each attachment must be 10 MB or smaller.',
            'attachments.*.min' => 'This file is empty. Choose a file with content.',
            'attachments.*.mimetypes' => 'Choose a JPG, PNG, GIF or PDF file.',
        ])->validate();

        if (array_sum(array_map(fn (UploadedFile $file) => $file->getSize(), $uploads)) > self::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages(['attachments' => 'Keep the total attachment size under 20 MB.']);
        }

        foreach ($uploads as $index => $file) {
            $actualType = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
            if (! in_array($actualType, [...self::PHOTO_TYPES, 'application/pdf'], true)) {
                throw ValidationException::withMessages(['attachments.'.$index => 'This file is not a valid JPG, PNG, GIF or PDF.']);
            }
        }

        $photosSize = array_sum(array_map(fn (UploadedFile $file) => in_array($file->getMimeType(), self::PHOTO_TYPES, true) ? $file->getSize() : 0, $uploads));

        return array_values(array_map(fn (UploadedFile $file) => [
            'name' => $this->safeName($file->getClientOriginalName()),
            'content_type' => $file->getMimeType(),
            'size' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'delivery' => in_array($file->getMimeType(), self::PHOTO_TYPES, true) && $photosSize <= self::MMS_BYTES ? 'mms' : 'link',
        ], $uploads));
    }

    public function fingerprint(array $media): array
    {
        return array_map(fn (array $file) => [$file['sha256'] ?? '', $file['name'] ?? '', $file['delivery'] ?? ''], $media);
    }

    public function storeUploads(array $uploads, array $descriptions): array
    {
        $stored = [];
        try {
            foreach (array_values($uploads) as $index => $file) {
                $path = $file->storeAs('crm-sms/outgoing', (string) Str::uuid(), 'local');
                if (! $path) {
                    throw new RuntimeException('Attachment storage failed.');
                }
                $stored[] = [...$descriptions[$index], 'path' => $path];
            }
        } catch (\Throwable $exception) {
            $this->deleteStored($stored);
            throw ValidationException::withMessages(['attachments' => 'The attachments could not be saved. Please try again.']);
        }

        return $stored;
    }

    public function deleteStored(array $media): void
    {
        foreach ($media as $file) {
            if (isset($file['path']) && str_starts_with($file['path'], 'crm-sms/outgoing/')) {
                Storage::disk('local')->delete($file['path']);
            }
        }
    }

    public function sharedUrl(SmsMessage $message, int $index): string
    {
        $days = ($message->media[$index]['delivery'] ?? '') === 'mms' ? 2 : 30;

        return URL::temporarySignedRoute('sms.media.shared', $message->created_at->copy()->addDays($days), [
            'message' => $message->id, 'index' => $index,
        ]);
    }

    /** Keep the original text in CRM; only the transport body includes download links. */
    public function deliveryBody(SmsMessage $message): string
    {
        $parts = $message->body === '' ? [] : [$message->body];
        foreach ($message->media ?? [] as $index => $file) {
            if ($file['delivery'] === 'link') {
                $parts[] = $file['name'].': '.$this->sharedUrl($message, $index);
            }
        }
        $body = implode("\n\n", $parts);
        if (mb_strlen($body) > 1600) {
            throw ValidationException::withMessages(['smsBody' => 'Shorten the message to leave room for the attachment download links (1,600 characters total).']);
        }

        return $body;
    }

    public function deliveryUrls(SmsMessage $message): array
    {
        $urls = [];
        foreach ($message->media ?? [] as $index => $file) {
            if ($file['delivery'] === 'mms') {
                $urls[] = $this->sharedUrl($message, $index);
            }
        }

        return $urls;
    }

    /** Works for historical webhook/recovery records as well as newly received media. */
    public function file(SmsMessage $message, int $index): array
    {
        $media = $message->media[$index] ?? null;
        abort_unless(is_array($media), 404);
        $disk = Storage::disk('local');
        if ($message->direction === SmsMessage::DIRECTION_OUTGOING) {
            $path = $media['path'] ?? '';
            abort_unless(preg_match('~^crm-sms/outgoing/[a-f0-9-]{36}$~D', $path) && $disk->exists($path), 404);
        } else {
            $url = $this->incomingUrl($message, $media);
            $path = 'crm-sms/incoming/'.$message->id.'/'.$index.'-'.hash('sha256', $url);
            Cache::lock('sms-media:'.hash('sha256', $path), 40)->block(5, function () use ($path, $url, $disk): void {
                if ($disk->exists($path)) {
                    return;
                }
                $bytes = $this->fetchIncoming($url);
                if (! $disk->put($path, $bytes)) {
                    throw new RuntimeException('Attachment storage is unavailable.');
                }
            });
        }
        $mime = $disk->mimeType($path) ?: 'application/octet-stream';
        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime] ?? 'bin';

        return [
            'path' => $disk->path($path),
            'mime' => $mime,
            'name' => $this->safeName($media['name'] ?? 'Attachment-'.($index + 1).'.'.$extension),
        ];
    }

    private function incomingUrl(SmsMessage $message, array $media): string
    {
        $account = (string) config('services.twilio.account_sid');
        $url = (string) ($media['url'] ?? '');
        // Never fetch arbitrary webhook URLs or send Twilio credentials to another host/account.
        if (! preg_match('/^AC[0-9a-f]{32}$/iD', $account)
            || ! preg_match('/^(SM|MM)[0-9a-f]{32}$/iD', (string) $message->twilio_sid)
            || ($message->twilio_account_sid && $message->twilio_account_sid !== $account)
            || ! preg_match('~^https://api\.twilio\.com/2010-04-01/Accounts/'.preg_quote($account, '~').'/Messages/'.preg_quote((string) $message->twilio_sid, '~').'/Media/ME[0-9a-f]{32}$~iD', $url)) {
            throw new RuntimeException('The attachment source could not be verified.');
        }

        return $url;
    }

    private function fetchIncoming(string $url): string
    {
        $account = (string) config('services.twilio.account_sid');
        $token = (string) config('services.twilio.auth_token');
        if ($token === '') {
            throw new RuntimeException('Twilio media access is not configured.');
        }
        for ($hop = 0; $hop < 3; $hop++) {
            $request = Http::withoutRedirecting()->connectTimeout(5)->timeout(20)->withOptions([
                'on_headers' => function ($response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_TOTAL_BYTES) {
                        throw new RuntimeException('The attachment is too large to download.');
                    }
                },
                'progress' => function ($total, $downloaded): void {
                    if ($total > self::MAX_TOTAL_BYTES || $downloaded > self::MAX_TOTAL_BYTES) {
                        throw new RuntimeException('The attachment is too large to download.');
                    }
                },
            ]);
            if ($hop === 0) {
                $request = $request->withBasicAuth($account, $token);
            }
            $response = $request->get($url);
            if ($response->redirect()) {
                $url = (string) $response->header('Location');
                $parts = parse_url($url);
                // Twilio may redirect to its media CDN. Credentials never follow redirects.
                if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
                    || ! preg_match('/^(?:[a-z0-9-]+\.)*twiliocdn\.com$/iD', $parts['host'] ?? '')) {
                    throw new RuntimeException('The attachment redirect could not be verified.');
                }

                continue;
            }
            if (! $response->successful() || $response->body() === '' || strlen($response->body()) > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('Twilio could not provide this attachment.');
            }

            return $response->body();
        }

        throw new RuntimeException('Twilio could not provide this attachment.');
    }

    private function safeName(string $name): string
    {
        return Str::limit(preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '_', $name) ?: 'Attachment', 120, '');
    }
}
