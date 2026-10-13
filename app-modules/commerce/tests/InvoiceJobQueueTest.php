<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Konventix\Commerce\Jobs\AdmitWaitingRoomBatch;
use Konventix\Commerce\Jobs\GenerateCreditNoteDocument;
use Konventix\Commerce\Jobs\GenerateInvoiceDocument;

it('puts document rendering on the low queue and admission on the waiting-room queue', function (): void {
    Queue::fake();

    GenerateInvoiceDocument::dispatch('i1', 'b1');
    GenerateCreditNoteDocument::dispatch('c1', 'b1');
    AdmitWaitingRoomBatch::dispatch('b1');

    Queue::assertPushedOn('low', GenerateInvoiceDocument::class);
    Queue::assertPushedOn('low', GenerateCreditNoteDocument::class);
    Queue::assertPushedOn('waiting-room', AdmitWaitingRoomBatch::class);
});
