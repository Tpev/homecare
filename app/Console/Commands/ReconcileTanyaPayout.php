<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\CareHours\TanyaPayoutReconciliation;
use Illuminate\Console\Command;
use Throwable;

class ReconcileTanyaPayout extends Command
{
    protected $signature = 'care-hours:pay-tanya-189 {--admin=1 : Existing administrator actor} {--apply : Preview, then require PAY 189 before dispatch} {--reconcile : Read Stripe and finish an existing receipt; never send money}';

    protected $description = 'Reconcile exactly $189 for Tanya/Sonya bookings 402-405 with a permanent automatic-payment guard.';

    public function handle(TanyaPayoutReconciliation $service): int
    {
        $phase = 'preview';
        try {
            $admin = User::findOrFail((int) $this->option('admin'));
            if ($this->option('apply') && $this->option('reconcile')) {
                throw new \RuntimeException('Choose --apply or --reconcile, not both.');
            }
            if (($this->option('apply') || $this->option('reconcile')) && ! app()->environment('testing')) {
                $floor = '/var/www/homecare-deploy/compatibility/prepaid-care-hours.floor';
                if (! app()->environment('production') || realpath(base_path()) !== realpath('/var/www/homecare')
                    || ! is_readable($floor) || trim(file_get_contents($floor)) !== 'homecare-prepaid-care-hours-v4') {
                    throw new \RuntimeException('Deploy the complete v4 release through deploy.sh and restart/drain workers before applying this reconciliation.');
                }
            }
            if ($this->option('reconcile')) {
                $phase = 'reconcile';
                $this->line(json_encode($service->recover($admin), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $preview = $service->preview($admin);
            $this->line(json_encode($preview, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            if (! $this->option('apply')) {
                $this->info('Read-only preview. To apply, run the same command with --apply.');

                return self::SUCCESS;
            }
            if (! $this->input->isInteractive() || $this->ask('Type PAY 189 to authorize exactly $189 and the displayed ledger allocation') !== 'PAY 189') {
                $this->warn('Nothing applied.');

                return self::FAILURE;
            }
            $phase = 'apply';
            $this->line(json_encode($service->apply($admin, $preview['expected_state']), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            // Never print provider responses, config or a traceback containing credentials.
            if ($phase === 'preview') {
                $this->error('Preview failed. This run made no payment attempt or reconciliation changes.');
                if (get_class($error) === \RuntimeException::class) {
                    $this->error($error->getMessage());
                }
                $safeIdentifier = static fn (?string $value): ?string => $value !== null
                    && preg_match('/\A[A-Za-z0-9_]{1,120}\z/', $value) ? $value : null;
                $providerError = $error instanceof \Stripe\Exception\ApiErrorException;
                $this->line(json_encode(['exception' => get_class($error),
                    'http_status' => $providerError ? $error->getHttpStatus() : null,
                    'stripe_code' => $providerError ? $safeIdentifier($error->getStripeCode()) : null,
                    'request_id' => $providerError ? $safeIdentifier($error->getRequestId()) : null,
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            } else {
                $this->error(get_class($error) === \RuntimeException::class
                    ? $error->getMessage() : 'Provider or database check failed. No blind retry: inspect the saved receipt and use --reconcile.');
            }

            return self::FAILURE;
        }
    }
}
