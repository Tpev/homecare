<?php

namespace App\Console\Commands;

use App\Exceptions\Payments\PaymentException;
use App\Models\User;
use App\Services\Payments\LynVisitCredit;
use Illuminate\Console\Command;
use Throwable;

class ApplyLynVisitCredit extends Command
{
    protected $signature = 'care-hours:lyn-dec30-credit {--admin= : Administrator ID} {--apply : Record the credit only}';

    protected $description = 'Preview or apply the Dec 30 family credit for booking #584. Never capture or transfer.';

    public function handle(LynVisitCredit $credit): int
    {
        $id = (string) $this->option('admin');
        if (! ctype_digit($id) || ! ($admin = User::find($id))) {
            $this->error('Provide an existing --admin ID.');

            return self::FAILURE;
        }
        try {
            $result = $credit->prepare($admin, (bool) $this->option('apply'));
        } catch (PaymentException $exception) {
            $this->error($exception->userMessage);

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Could not verify #584. No charge or transfer requested. Check '.class_basename($exception).'.');

            return self::FAILURE;
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
