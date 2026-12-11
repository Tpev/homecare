<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Payments\KeriAdrianPayout;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class PayKeriAdrian extends Command
{
    protected $signature = 'payments:pay-keri-adrian {--admin=1} {--apply : Pay exactly $51.90 after interactive confirmation} {--reconcile : Finish an existing receipt; never send money}';

    protected $description = 'Refresh Keri’s Stripe status and settle Adrian’s December 9 shift without duplicate payment.';

    public function handle(KeriAdrianPayout $service): int
    {
        $phase = 'preview';
        try {
            if ($this->option('apply') && $this->option('reconcile')) {
                throw new RuntimeException('Choose --apply or --reconcile.');
            }
            $admin = User::findOrFail((int) $this->option('admin'));
            if (($this->option('apply') || $this->option('reconcile')) && ! app()->environment('testing')) {
                $floor = '/var/www/homecare-deploy/compatibility/prepaid-care-hours.floor';
                if (! app()->environment('production') || realpath(base_path()) !== realpath('/var/www/homecare')
                    || ! is_readable($floor) || trim(file_get_contents($floor)) !== 'homecare-prepaid-care-hours-v4') {
                    throw new RuntimeException('Deploy the complete release through deploy.sh before running this settlement.');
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
                $this->info('Read-only preview. No payment or record changes made.');

                return self::SUCCESS;
            }
            if (! $this->input->isInteractive() || $this->ask('Type PAY 51.90 to pay Keri and reconcile booking 528') !== 'PAY 51.90') {
                $this->warn('Nothing applied.');

                return self::FAILURE;
            }
            $phase = 'apply';
            $this->line(json_encode($service->apply($admin, $preview['expected_state']), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($phase === 'preview' ? 'Preview failed; no payment was attempted and no records changed.'
                : 'Stopped. Do not send a separate payment. Use --reconcile to check the saved receipt.');
            if (get_class($error) === RuntimeException::class) {
                $this->error($error->getMessage());
            } else {
                $this->line(json_encode(['exception' => get_class($error), 'http_status' => $error instanceof \Stripe\Exception\ApiErrorException ? $error->getHttpStatus() : null]));
            }

            return self::FAILURE;
        }
    }
}
