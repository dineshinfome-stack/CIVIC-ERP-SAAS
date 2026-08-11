<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\DocumentNumberService when a document_sequences row's
 * next_number is not a valid positive integer at allocation time. This should
 * be unreachable given the column's unsigned type and default, but converts
 * any such corruption into a loud failure instead of issuing an invalid
 * document number - see docs/erp/phase-a/numbering-design.md.
 */
class InvalidSequenceStateException extends RuntimeException
{
    public function __construct(string $documentType, int $companyId, int $badValue)
    {
        parent::__construct(sprintf(
            'document_sequences row for company_id=%d, document_type=%s has an invalid next_number (%d). ' .
            'Refusing to allocate a document number from a corrupted sequence state.',
            $companyId,
            $documentType,
            $badValue
        ));
    }
}
