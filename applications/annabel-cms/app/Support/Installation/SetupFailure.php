<?php

namespace Codemonster\Cms\Support\Installation;

final class SetupFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 409)
    {
        parent::__construct($reason);
    }
}
