<?php

namespace App\Services;

use RuntimeException;

/** Semaphore did not accept an SMS, or the SMS spend guard is exhausted. */
class SmsDeliveryException extends RuntimeException {}
