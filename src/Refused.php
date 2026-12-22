<?php

namespace Estcool9\McpBridge;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** A refusal whose message is safe to show to the caller. */
class Refused extends HttpException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($status, $message);
    }
}
