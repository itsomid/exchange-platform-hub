<?php

namespace App\Exceptions\V1\Spot;

use App\Exceptions\ServiceException;

class SelfTradeException extends ServiceException
{
    protected $code = 422;
}
