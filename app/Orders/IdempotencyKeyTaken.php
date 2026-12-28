<?php

namespace App\Orders;

use RuntimeException;

/** Internal signal: another committed request already owns this key. */
final class IdempotencyKeyTaken extends RuntimeException {}
