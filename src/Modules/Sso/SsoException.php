<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

/**
 * A single sign-on step that failed (#1296). The message is a short code
 * (such as claim_nonce or token_signature), written to the audit log; the
 * sign-in page shows a plain sentence instead (Login::messageFor()).
 */
final class SsoException extends \RuntimeException {
}
