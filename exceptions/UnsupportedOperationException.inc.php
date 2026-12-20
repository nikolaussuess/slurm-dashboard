<?php

namespace exceptions;

use Throwable;
require_once __DIR__ . '/BaseException.inc.php';

/**
 * Thrown if an operation is not supported, e.g. because the REST API version of the client does not offer it.
 */
class UnsupportedOperationException extends BaseException {

    /** @inheritDoc */
    public function __construct(string $message = 'Operation not supported.',
                                ?string $debug_info = NULL,
                                ?string $html_message = NULL,
                                int $code = 0,
                                ?Throwable $previous = null){
        parent::__construct($message, $debug_info, $html_message, $code, $previous);
    }

}
