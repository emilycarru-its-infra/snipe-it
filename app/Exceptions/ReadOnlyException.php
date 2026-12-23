<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Something tried to change data while Snipe-IT is read-only (423 Locked). */
class ReadOnlyException extends HttpException
{
    public function __construct()
    {
        parent::__construct(423, trans('general.read_only_message'));
    }
}
