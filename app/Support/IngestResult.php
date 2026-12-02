<?php

namespace App\Support;

/** What happened to a batch: stored, skipped as already received, refused. */
final class IngestResult
{
    /**
     * @param  list<int>  $createdIds
     * @param  list<array{item: int, errors: array<string, string>}>  $rejected
     */
    public function __construct(
        public array $createdIds = [],
        public int $duplicates = 0,
        public array $rejected = [],
    ) {}
}
