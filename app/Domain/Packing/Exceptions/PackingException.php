<?php

declare(strict_types=1);

namespace App\Domain\Packing\Exceptions;

use RuntimeException;

/** A packing step refused, with a message for the person at the table. */
class PackingException extends RuntimeException {}
