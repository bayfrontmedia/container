<?php

namespace Bayfront\Container;

use Exception;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

class NotFoundException extends Exception implements NotFoundExceptionInterface
{

    /**
     * @param string $resource
     * @param int $code
     * @param Throwable|null $previous
     */
    public function __construct($resource, $code = 0, ?Throwable $previous = NULL)
    {

        $message = sprintf('Resource not found in container: %s', $resource);

        parent::__construct($message, $code, $previous);

    }

}