<?php

namespace App\Console\Commands;

use App\Services\Payments\JosefInvoiceSettlement;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ReconcileJosefInvoice extends Command
{
    protected $signature = 'payments:reconcile-josef-invoice {--apply : Cancel the old failed attempts and link the reviewed invoice} {--reconcile : Record verified invoice payment without Stripe writes}';

    protected $description = 'Link Joseph Jones’s $127.10 invoice to visits 359 and 360 without collecting money.';

    public function handle(JosefInvoiceSettlement $service): int
    {
        try {
            if ($this->option('apply') && $this->option('reconcile')) {
                throw new RuntimeException('Choose --apply or --reconcile.');
            }
            if (($this->option('apply') || $this->option('reconcile')) && ! app()->environment('testing')) {
                $floor = '/var/www/homecare-deploy/compatibility/prepaid-care-hours.floor';
                if (! app()->environment('production') || realpath(base_path()) !== realpath('/var/www/homecare')
                    || ! is_readable($floor) || trim(file_get_contents($floor)) !== 'homecare-prepaid-care-hours-v4') {
                    throw new RuntimeException('Deploy the complete release through deploy.sh before linking this invoice.');
                }
            }
            $result = $this->option('apply') ? $service->activate() : $service->reconcile((bool) $this->option('reconcile'));
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Stopped; no money was collected or sent. Keep the invoice unsent until --apply succeeds.');
            $this->error($e instanceof RuntimeException ? $e->getMessage() : 'Provider/database check failed: '.get_class($e));

            return self::FAILURE;
        }
    }
}
