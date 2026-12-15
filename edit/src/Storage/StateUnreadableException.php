<?php
declare(strict_types=1);

namespace WYSite\Storage;

use RuntimeException;

/** A state file exists but cannot be read or parsed. Callers must stop rather than treat it as empty. */
final class StateUnreadableException extends RuntimeException
{
}
