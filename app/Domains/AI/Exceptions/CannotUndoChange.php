<?php

namespace App\Domains\AI\Exceptions;

use RuntimeException;

// Why a change can't be undone, in words an AI app can pass on as they are
class CannotUndoChange extends RuntimeException
{
}
