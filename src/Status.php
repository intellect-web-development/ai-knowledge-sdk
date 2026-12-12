<?php

declare(strict_types=1);

namespace IWD\AiKnowledgeSdk;

enum Status: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
