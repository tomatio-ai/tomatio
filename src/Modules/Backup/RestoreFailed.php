<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Backup;

/**
 * #1297: a backup restore that stopped. The message is shown to the
 * administrator as it is (escaped where it is shown) and always says
 * whether anything changed.
 */
final class RestoreFailed extends \RuntimeException {
}
