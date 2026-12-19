<?php

namespace Wexample\SymfonyRemoteVies\Exception;

use Throwable;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemoteVies\Service\ViesClient;

/**
 * VIES gave no verdict: unreachable, overloaded, or the member state's own register
 * away (MS_UNAVAILABLE, TIMEOUT…), which happens daily. The number is neither valid
 * nor invalid, only unchecked: worth a retry later, never read as a refusal.
 */
class ViesException extends RemoteException
{
    /**
     * @param string|null $errorCode what VIES itself named the failure, when it answered one
     */
    public function __construct(
        string $message,
        public readonly ?string $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(ViesClient::KEY, $message, $previous);
    }
}
