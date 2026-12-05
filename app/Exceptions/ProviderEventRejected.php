<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The event cannot be applied to our books. The message is shown to the ops reviewer.
 */
class ProviderEventRejected extends RuntimeException {}
