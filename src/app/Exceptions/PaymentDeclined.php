<?php

namespace App\Exceptions;

use RuntimeException;

/** The payment provider refused the payment, so nothing was charged. Trying again won't help. */
class PaymentDeclined extends RuntimeException
{
}
