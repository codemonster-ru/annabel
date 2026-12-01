<?php

declare(strict_types=1);

namespace AnnabelExtension\Northstar\Noticeboard;

/** The module's read-only interface for required dependents. */
interface NoticeReader
{
    public function visibleMessage(): ?string;
}
