<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

/** One kind of large print job (fee_print_batches.kind), rendered by GenerateFeePrintBatch as the batch's school. */
interface PrintSource
{
    /**
     * @param  array<string, mixed>  $params  validated when the batch was requested
     * @return array{pdf: string, count: int} count 0: nothing to print, and the batch fails with a reason
     */
    public function render(array $params): array;
}
