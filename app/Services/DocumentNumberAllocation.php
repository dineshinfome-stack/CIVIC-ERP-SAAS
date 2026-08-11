<?php

namespace App\Services;

/**
 * Immutable result of App\Services\DocumentNumberService::allocate() - carries
 * both the raw integer (for the document's original_*_number column) and the
 * formatted display string (for its *_number column), matching every in-scope
 * document type's existing two-column shape.
 */
final class DocumentNumberAllocation
{
    public function __construct(
        public readonly int $number,
        public readonly string $formatted
    ) {
    }
}
