<?php

declare(strict_types=1);

namespace PdfGate\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Event;
use PdfGate\Exception\InvalidConfigurationException;
use PdfGate\Laravel\Events\EnvelopeCompleted;
use PdfGate\Laravel\Events\EnvelopeRecipientChanged;
use PdfGate\Laravel\Events\EnvelopeRecipientSigned;
use PdfGate\Laravel\Events\RecipientSignatureEnrolled;
use PdfGate\Laravel\Events\RecipientSignatureRevoked;
use PdfGate\Laravel\Events\WebhookReceived;
use PdfGate\Laravel\Tests\TestCase;

final class WebhookTest extends TestCase
{
    public function testValidDeliveryDispatchesGenericAndTypedEvents(): void
    {
        Event::fake();
        $body = (string) json_encode($this->webhookBody());


        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body)
            ->assertNoContent();

        Event::assertDispatched(WebhookReceived::class, static function (WebhookReceived $event): bool {
            return $event->payload->eventId === 'evt_1'
                && $event->payload->type === 'envelope.completed'
                && $event->payload->resourceKind === 'envelope'
                && $event->payload->resourceId === 'env_1'
                && $event->payload->data === ['envelope' => ['id' => 'env_1']];
        });
        Event::assertDispatched(EnvelopeCompleted::class, static function (EnvelopeCompleted $event): bool {
            return $event->payload->eventId === 'evt_1' && $event->webhook === 'default';
        });
        Event::assertNotDispatched(EnvelopeRecipientSigned::class);
    }

    public function testRecipientSignatureEventsDispatchTypedEvents(): void
    {
        Event::fake();
        $data = ['recipientId' => 'rec_1', 'enrolledAt' => '2026-11-01T08:21:32.140Z', 'adoptionMethod' => 'type_signature'];
        $body = (string) json_encode($this->webhookBody('recipient.signature.enrolled', $data));

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body)
            ->assertNoContent();

        Event::assertDispatched(RecipientSignatureEnrolled::class, static function (RecipientSignatureEnrolled $event) use ($data): bool {
            return $event->payload->type === 'recipient.signature.enrolled' && $event->payload->data === $data;
        });
        Event::assertNotDispatched(RecipientSignatureRevoked::class);

        $body = (string) json_encode($this->webhookBody('recipient.signature.revoked', ['recipientId' => 'rec_1']));

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body)
            ->assertNoContent();

        Event::assertDispatched(RecipientSignatureRevoked::class);
    }

    public function testEnvelopeRecipientChangedDispatchesTypedEvent(): void
    {
        Event::fake();
        $data = ['sourceDocumentId' => 'doc_1', 'newRecipientId' => 'rec_2', 'previousRecipientId' => 'rec_1'];
        $body = (string) json_encode($this->webhookBody('envelope.recipient.changed', $data));

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body)
            ->assertNoContent();

        Event::assertDispatched(EnvelopeRecipientChanged::class, static function (EnvelopeRecipientChanged $event) use ($data): bool {
            return $event->payload->type === 'envelope.recipient.changed'
                && $event->payload->resourceKind === 'envelope'
                && $event->payload->resourceId === 'env_1'
                && $event->payload->data === $data;
        });
        Event::assertNotDispatched(EnvelopeRecipientSigned::class);
    }

    public function testUnknownEventTypeDispatchesOnlyGenericEvent(): void
    {
        Event::fake();
        $body = (string) json_encode($this->webhookBody('envelope.future'));

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body)
            ->assertNoContent();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(EnvelopeCompleted::class);
    }

    public function testMissingSignatureIsRejected(): void
    {
        Event::fake();
        $body = (string) json_encode($this->webhookBody());

        $this->call('POST', '/pdfgate/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function testWrongSecretIsRejected(): void
    {
        Event::fake();
        $body = (string) json_encode($this->webhookBody());

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body, 'other')), $body)
            ->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function testExpiredTimestampIsRejected(): void
    {
        $body = (string) json_encode($this->webhookBody());

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body, null, time() - 600)), $body)
            ->assertForbidden();
    }

    public function testTamperedBodyIsRejected(): void
    {
        $body = (string) json_encode($this->webhookBody());
        $tampered = (string) json_encode($this->webhookBody('envelope.voided'));

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $tampered)
            ->assertForbidden();
    }

    public function testSignedButMalformedBodyIsBadRequest(): void
    {
        Event::fake();
        $body = (string) json_encode(['event' => 'envelope.completed']);

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body)
            ->assertBadRequest();

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature('not json')), 'not json')
            ->assertBadRequest();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function testMissingSecretThrows(): void
    {
        $this->withoutExceptionHandling();
        $this->app['config']->set('pdfgate.webhook.secrets.default', null);
        $body = (string) json_encode($this->webhookBody());

        $this->expectException(InvalidConfigurationException::class);

        $this->call('POST', '/pdfgate/webhook', [], [], [], $this->headers($this->signature($body)), $body);
    }

    /**
     * @return array<string,string>
     */
    private function headers(string $signature): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PDFGATE_SIGNATURE' => $signature,
        ];
    }
}
