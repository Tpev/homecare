<?php

namespace App\Exceptions\Payments;

/** Stripe rejected the request before creating a transfer; a new attempt is safe. */
class DefinitiveTransferFailure extends PaymentException {}
