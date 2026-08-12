<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Thrown only by PostingFaultInjector::maybeFail(). A distinct type so a
 * test can assert the transaction failed for the injected reason and not
 * some other, unrelated error.
 */
class PostingFaultInjectedException extends RuntimeException
{
}
