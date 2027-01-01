<?php

namespace App\Console\Commands;

use App\Exceptions\Payments\PaymentException;
use App\Models\User;
use App\Services\Payments\DecemberVisitSettlement;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class SettleDecemberVisits extends Command
{
    protected $signature = 'payments:settle-december-four {--admin=1} {--apply : Confirm and settle only the ready visits shown}';

    protected $description = 'Review or settle only bookings 399, 555, 518 and 597 from December 2026.';

    public function handle(DecemberVisitSettlement $service): int
    {
        $admin = User::find($this->option('admin'));
        if (! $admin?->isAdministrator()) {
            $this->error('Select an active administrator.');

            return self::FAILURE;
        }
        if ($this->option('apply') && ! app()->environment('testing')) {
            $floor = '/var/www/homecare-deploy/compatibility/prepaid-care-hours.floor';
            if (! app()->environment('production') || realpath(base_path()) !== realpath('/var/www/homecare')
                || ! is_readable($floor) || trim(file_get_contents($floor)) !== 'homecare-prepaid-care-hours-v4') {
                $this->error('Use the current production release deployed through deploy.sh.');

                return self::FAILURE;
            }
        }

        $ready = $rows = [];
        $failed = false;
        foreach (DecemberVisitSettlement::VISITS as $id => $visit) {
            try {
                $result = $service->preview($id);
            } catch (Throwable $e) {
                $result = ['status' => 'blocked', 'reason' => $this->reason($e)];
            }
            $rows[] = [$id, $visit['label'], $visit['minutes'], $this->usd($visit['charge']), $this->usd($visit['gross']), $result['status']];
            if ($result['status'] === 'ready') {
                $ready[$id] = $visit;
            } else {
                $this->line('#'.$id.' skipped '.json_encode($result, JSON_UNESCAPED_UNICODE));
                $failed = $failed || $result['status'] !== 'paid';
            }
        }
        $this->table(['ID', 'Visit', 'Minutes', 'Original due', 'Gross', 'Status'], $rows);
        $total = $this->usd(array_sum(array_column($ready, 'charge')));
        $gross = $this->usd(array_sum(array_column($ready, 'gross')));
        $this->info('Ready only — new family charges '.$total.', gross earnings '.$gross.' less actual Stripe fees.');
        if (isset($ready[597])) {
            $this->line('Jim prepaid — correct $150.20 fee to $4.80, close superseded request #33, use 42 minutes, release 18, pay Marisol $16.13.');
        }
        if (! $this->option('apply') || ! $ready) {
            $this->info('Read-only. No money or records changed.');

            return $failed ? self::FAILURE : self::SUCCESS;
        }
        $this->warn('Each ready visit settles separately. Confirm hours, saved-card authorization for each charge and no separate payments.');
        $phrase = 'SETTLE '.implode(',', array_keys($ready));
        if (! $this->input->isInteractive() || $this->ask('Type '.$phrase.' to confirm') !== $phrase) {
            $this->warn('Nothing applied.');

            return self::FAILURE;
        }

        $previous = auth()->user();
        try {
            auth()->setUser($admin);
            foreach (array_keys($ready) as $id) {
                try {
                    $result = $service->apply($id, $admin);
                    $this->line('#'.$id.' '.json_encode($result, JSON_UNESCAPED_UNICODE));
                    if ($result['status'] !== 'paid') {
                        $failed = true;
                        $this->warn('Review #'.$id.' before any further payment.');
                    }
                } catch (Throwable $e) {
                    $this->error('#'.$id.' stopped. '.$this->reason($e));
                    $this->warn('Payment may have started. Inspect Stripe and the saved receipt. Do not retry manually.');

                    return self::FAILURE;
                }
            }
        } finally {
            $previous ? auth()->setUser($previous) : auth()->forgetUser();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function usd(int $cents): string
    {
        return '$'.number_format($cents / 100, 2, '.', '');
    }

    private function reason(Throwable $e): string
    {
        return match (true) {
            $e instanceof PaymentException => $e->userMessage,
            $e instanceof \Stripe\Exception\ApiErrorException => 'Stripe '.$e->getHttpStatus().' '.$e->getStripeCode().' '.$e->getRequestId(),
            $e::class === RuntimeException::class => $e->getMessage(),
            default => class_basename($e).' in '.basename($e->getFile()).' line '.$e->getLine(),
        };
    }
}
