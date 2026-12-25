<?php

declare(strict_types=1);

namespace App\Backup;

/** Its message is shown on the Settings page. Never put a path of the host, a bucket name or another exception's message in it. */
final class BackupException extends \RuntimeException
{
}
