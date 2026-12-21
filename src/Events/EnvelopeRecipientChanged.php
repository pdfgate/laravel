<?php

declare(strict_types=1);

namespace PdfGate\Laravel\Events;

/**
 * Dispatched for "envelope.recipient.changed": a recipient who had not signed was replaced with another recipient on a document. Data holds sourceDocumentId, newRecipientId and previousRecipientId.
 */
final class EnvelopeRecipientChanged extends WebhookEvent
{
}
