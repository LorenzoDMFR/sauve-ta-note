<?php

namespace App\Report;

use App\Entity\Notion;

/** Close notions exist: the user picks one of them or confirms the new name. */
final class SimilarNotionsException extends ReportException
{
    /** @param list<Notion> $similar */
    public function __construct(public readonly string $name, public readonly array $similar)
    {
        parent::__construct('Une notion proche existe déjà.');
    }
}
