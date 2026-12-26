<?php

namespace App\Exceptions;

use Exception;

/**
 * A checkout problem the customer can act on. Its message is written for the
 * customer and is safe to display; every other exception is only logged.
 */
class CheckoutException extends Exception {}
