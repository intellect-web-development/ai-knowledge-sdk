<?php

declare(strict_types=1);

namespace IWD\AiKnowledgeSdk;

use DateTimeImmutable;

final readonly class Note
{
    /** @param list<string> $tags */
    public function __construct(
        public string $id,
        public string $key,
        public string $title,
        public string $body,
        public array $tags,
        public string $source,
        public Status $status,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?float $score = null,
    ) {
    }
}
