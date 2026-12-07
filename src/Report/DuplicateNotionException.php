<?php

namespace App\Report;

use App\Entity\Notion;

/** The notion already exists: the caller can pick the existing one instead. */
final class DuplicateNotionException extends ReportException
{
    public function __construct(public readonly Notion $existing)
    {
        parent::__construct(sprintf('« %s » est déjà dans la liste.', $existing->getName()));
    }
}
