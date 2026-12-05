<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The provider call failed. The message says what happened to the money and is shown to the owner.
 */
class PaymentNotSent extends RuntimeException {}
