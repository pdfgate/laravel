# PDFGate for Laravel

Laravel integration for the [PDFGate](https://pdfgate.com) API, built on the official [PHP SDK](https://github.com/pdfgate/pdfgate-sdk-php).

[![CI](https://github.com/pdfgate/laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/pdfgate/laravel/actions/workflows/ci.yml)
[![Latest Version](https://img.shields.io/packagist/v/pdfgate/laravel.svg)](https://packagist.org/packages/pdfgate/laravel)
[![License](https://img.shields.io/packagist/l/pdfgate/laravel.svg)](LICENSE)

PDFGate lets you generate, process and sign PDFs from your Laravel app:

- HTML or URL to PDF
- Fillable forms and adding form fields
- Create signing envelopes from source documents
- Embedded signing inside your own application
- Flatten, compress, watermark and protect PDFs
- Extract PDF form data
- Receive signed webhook events as Laravel events

📘 API Documentation: https://pdfgate.com/documentation<br>
🔑 Dashboard & API keys: https://dashboard.pdfgate.com

## Requirements

- PHP 8.2 or newer
- Laravel 12 or 13
- `ext-curl` and `ext-json`

## Installation

```bash
composer require pdfgate/laravel
```

The service provider and the `PdfGate` facade are registered automatically.

Add your API key to `.env`. Keys that start with `live_` call the production API and keys that start with `test_` call the sandbox API.

```dotenv
PDFGATE_API_KEY=test_your_api_key
PDFGATE_WEBHOOK_SECRET=your_webhook_secret
```

To change the defaults, publish the config file:

```bash
php artisan vendor:publish --tag=pdfgate-config
```

## Usage

Every method of the SDK's `PdfGateClient` is available on the `PdfGate` facade. See the [API documentation](https://pdfgate.com/documentation) for the full list of endpoints and request options.

### Generate a PDF

```php
use PdfGate\Laravel\Facades\PdfGate;

$document = PdfGate::generatePdf([
    'html' => view('invoices.show', ['invoice' => $invoice])->render(),
    'pageSizeType' => 'a4',
    'preSignedUrlExpiresIn' => 1200,
]);

$document->getId();
$document->getFileUrl();
```

### Send a PDF to the browser

```php
// Download
return PdfGate::download($document->getId(), 'invoice.pdf');

// Show inline in the browser's PDF viewer
return PdfGate::inline($document->getId(), 'invoice.pdf');
```

### Store a PDF on a disk

```php
PdfGate::store($document->getId(), 'invoices/' . $invoice->id . '.pdf', 's3');
```

The third argument is the disk name from `config/filesystems.php`. Leave it out to use the default disk.

### Create and send a signing envelope

```php
$envelope = PdfGate::createEnvelope([
    'requesterName' => 'Acme Inc.',
    'documents' => [
        [
            'sourceDocumentId' => $document->getId(),
            'name' => 'Service Agreement',
            'recipients' => [
                ['email' => 'anna@example.com', 'name' => 'Anna Smith'],
            ],
        ],
    ],
    'metadata' => ['orderId' => $order->id],
]);

PdfGate::sendEnvelope($envelope->getId());
```

### Automatic signing

A recipient can store a reusable signature once, and later envelopes apply it on their behalf with no signing session. Request the enrolment and PDFGate emails the recipient a link where they verify their email, accept the authorization text and type, draw or upload their signature. Once the `recipient.signature.enrolled` webhook arrives, reference the recipient by id with `autoSign`.

```php
$recipient = PdfGate::createRecipient(['email' => 'ceo@example.com', 'name' => 'Jane Doe']);

PdfGate::requestRecipientSignature($recipient->getId());

// Later, once PdfGate::getRecipient($recipient->getId())->getSignature()->getStatus() is "active":
$envelope = PdfGate::createEnvelope([
    'requesterName' => 'Acme Inc.',
    'documents' => [
        [
            'sourceDocumentId' => $document->getId(),
            'name' => 'Employment Agreement',
            'recipients' => [
                ['email' => 'anna@example.com', 'name' => 'Anna Smith', 'role' => 'employee', 'signingOrder' => 1],
                ['recipientId' => $recipient->getId(), 'role' => 'ceo', 'signingOrder' => 2, 'autoSign' => true],
            ],
        ],
    ],
]);

PdfGate::removeRecipientSignature($recipient->getId()); // remove the stored signature or cancel a pending enrolment
PdfGate::deleteRecipient($recipient->getId());          // refused while a signature is active or pending
```

Set `sendSignedCopy` on a recipient to control whether they are emailed the signed document when the document completes. It defaults to true for recipients who sign through the emailed signing link and false for embedded and automatic signing recipients.

### Change an envelope recipient

Replace a recipient who has not signed with another recipient, on an envelope in `created` or `in_progress` status. A recipient who has signed a document cannot be changed on that document. The new recipient is an existing recipient and must be different from the one being replaced, so create a new person with `createRecipient()` first. The new recipient keeps the role, fields and signing order of the previous one.

```php
$newRecipient = PdfGate::createRecipient(['email' => 'maria@example.com', 'name' => 'Maria Jones']);

$envelope = PdfGate::changeEnvelopeRecipient($envelope->getId(), [
    'recipientId' => $recipientId, // the recipient to replace
    'newRecipientId' => $newRecipient->getId(),
    'documentIds' => [$document->getId()], // optional
]);
```

Without `documentIds` the change applies to every document of the envelope that the recipient has not signed. The change applies to all of the documents or to none. An embedded recipient stays embedded, and embed links created before the change stop working, so always create a new link with `createEmbedLink()` and the `recipientId` of the new recipient. Each changed document triggers the `envelope.recipient.changed` webhook event, dispatched as `EnvelopeRecipientChanged` with `sourceDocumentId`, `newRecipientId` and `previousRecipientId` in the payload data.

### Set the email subject and message, and add viewers

The signature request email can carry your own subject and message. Set `requestSubject` and `requestNote` on the envelope for every recipient, or on a recipient for that recipient only. A value on a recipient overrides the envelope's value and the default subject or text.

```php
$envelope = PdfGate::createEnvelope([
    'requesterName' => 'Acme Inc.',
    'requestSubject' => 'Please sign {{documentName}}',
    'requestNote' => "Hi {{recipientName}},\n{{requesterName}} asks you to sign before Friday.",
    'viewers' => [
        ['email' => 'legal@example.com', 'name' => 'Legal Team'],
    ],
    'documents' => [
        [
            'sourceDocumentId' => $document->getId(),
            'name' => 'Service Agreement',
            'recipients' => [
                ['email' => 'anna@example.com', 'name' => 'Anna Smith'],
            ],
        ],
    ],
]);
```

The placeholders `{{documentName}}`, `{{recipientName}}` and `{{requesterName}}` are replaced with the real values when the email is sent. `viewers` are up to 10 people who do not sign. Each viewer gets an email when a document of the envelope is completed, with a link to the signed documents and their audit logs.

### Branding

A branding is a logo and an optional colour. An envelope with a branding shows them in its signing emails, on its signing page and in its audit log, in place of the PDFGate logo and colours.

```php
$branding = PdfGate::createBranding([
    'name' => 'Acme Inc.',
    'logo' => new \CURLFile(storage_path('app/logo.png'), 'image/png', 'logo.png'),
    'primaryColor' => '#0055d4', // optional
]);

$brandings = PdfGate::listBrandings();
$branding = PdfGate::getBranding($branding->getId());
$branding = PdfGate::updateBranding($branding->getId(), ['name' => 'Acme', 'primaryColor' => null]); // null removes the colour
PdfGate::deleteBranding($branding->getId());
```

Pass `'brandingId' => $branding->getId()` to `createEnvelope()` to use it on an envelope. An envelope created without a `brandingId` uses the default branding of the account, and `'brandingId' => null` creates an envelope with no branding.

### Signing templates

A signing template holds one or more documents with their fillable fields and roles, and is sent for signing more than once. You create the template once from stored documents and create an envelope from it for each set of recipients.

```php
$template = PdfGate::createSigningTemplate([
    'name' => 'Employment contract',
    'documents' => [
        ['sourceDocumentId' => $document->getId(), 'name' => 'Contract'],
    ],
]);

$templateDocument = $template->getDocuments()[0];

$envelope = PdfGate::createSigningTemplateEnvelope($template->getId(), [
    'requesterName' => 'Acme Inc.',
    'documents' => [
        [
            'documentId' => $templateDocument->getDocumentId(),
            'recipients' => [
                ['role' => 'employee', 'email' => 'anna@example.com', 'name' => 'Anna Smith'],
                ['role' => 'manager', 'email' => 'john@example.com', 'name' => 'John Doe'],
            ],
        ],
    ],
]);

PdfGate::sendEnvelope($envelope->getId());

$list = PdfGate::listSigningTemplates(['page' => 1, 'limit' => 20]);
$template = PdfGate::getSigningTemplate($template->getId());
$template = PdfGate::updateSigningTemplate($template->getId(), ['name' => 'Employment contract 2026']);
PdfGate::deleteSigningTemplate($template->getId());
```

The source document must be a stored document with fillable fields, and the roles of a template document come from the `role` of its fields. `createSigningTemplateEnvelope()` takes the payload of `createEnvelope()`, with each document named by the `documentId` it has in the template. The request must include every document of the template, and every role needs exactly one recipient. The envelope is created and not sent, and its `getTemplate()` holds the ID of the template and the version it had when the envelope was created.

### Dependency injection

The SDK client is bound as a singleton, so you can inject it instead of using the facade:

```php
use PdfGate\PdfGateClient;

public function __construct(private PdfGateClient $pdfGate)
{
}
```

Inject `PdfGate\Laravel\PdfGateManager` when you also want the `download()`, `inline()` and `store()` helpers.

## Webhooks

The package registers `POST /pdfgate/webhook`. Every request is checked against your webhook secret using the `x-pdfgate-signature` header. Requests with a missing, wrong or expired signature are rejected with a 403 before any event is dispatched.

1. Set `PDFGATE_WEBHOOK_SECRET` in `.env`.
2. In the [dashboard](https://dashboard.pdfgate.com), create a webhook pointing at `https://your-app.example/pdfgate/webhook`.
3. Listen for the events below.

### Events

A verified delivery dispatches `PdfGate\Laravel\Events\WebhookReceived` and, when the event type is known, one typed event:

| Webhook event | Laravel event |
| --- | --- |
| `envelope.sent` | `EnvelopeSent` |
| `envelope.completed` | `EnvelopeCompleted` |
| `envelope.expired` | `EnvelopeExpired` |
| `envelope.voided` | `EnvelopeVoided` |
| `envelope.deleted` | `EnvelopeDeleted` |
| `envelope.recipient.signed` | `EnvelopeRecipientSigned` |
| `envelope.recipient.activated` | `EnvelopeRecipientActivated` |
| `envelope.recipient.changed` | `EnvelopeRecipientChanged` |
| `envelope.document.completed` | `EnvelopeDocumentCompleted` |
| `recipient.signature.enrolled` | `RecipientSignatureEnrolled` |
| `recipient.signature.revoked` | `RecipientSignatureRevoked` |

All event classes live in `PdfGate\Laravel\Events` and carry two properties. `$webhook` is the name of the endpoint that received the delivery, `default` unless you registered more (see below). `$payload` holds:

| Property | Description |
| --- | --- |
| `eventId` | Unique ID of the delivery. Use it to skip duplicates. |
| `type` | Event type, for example `envelope.completed`. |
| `timestamp` | When the event occurred, ISO 8601. |
| `resourceKind`, `resourceId` | The resource the event refers to. |
| `data` | Event data. Its shape depends on the event type, see the [webhook docs](https://pdfgate.com/documentation/webhooks). |
| `toArray()` | The full decoded request body. |

Laravel discovers listeners by their type-hinted event class:

```php
namespace App\Listeners;

use PdfGate\Laravel\Events\EnvelopeCompleted;
use PdfGate\Laravel\Facades\PdfGate;

class ArchiveSignedAgreement
{
    public function handle(EnvelopeCompleted $event): void
    {
        $envelope = $event->payload->data['envelope'];

        foreach ($envelope['documents'] as $document) {
            PdfGate::store($document['signedDocumentId'], 'agreements/' . $document['signedDocumentId'] . '.pdf');
        }
    }
}
```

Deliveries can be retried and arrive out of order. Fetch the current state with `PdfGate::getEnvelope()` before acting on it when ordering matters.

### Your own routes and several webhooks

Each webhook you create in the dashboard has its own signing secret. To use a different path, or to receive more than one webhook, publish the config, turn the automatic route off and declare the endpoints yourself with the `Route::pdfgateWebhook()` macro.

```php
// config/pdfgate.php
'webhook' => [
    'auto_route' => false,
    'secrets' => [
        'default' => env('PDFGATE_WEBHOOK_SECRET'),
        'billing' => env('PDFGATE_BILLING_WEBHOOK_SECRET'),
    ],
],
```

```php
// routes/web.php
Route::pdfgateWebhook('hooks/pdfgate');                   // verified with the "default" secret
Route::pdfgateWebhook('hooks/pdfgate-billing', 'billing'); // verified with the "billing" secret
```

The macro registers the controller with the signature middleware for that name, names the route `pdfgate.webhook.{name}`, and excludes Laravel's CSRF middleware so the route can live inside the `web` group. Events dispatched from the second endpoint have `$event->webhook === 'billing'`.

## Testing your application

Bind a client with a fake transport so your tests never reach the API:

```php
use PdfGate\Http\HttpTransportInterface;
use PdfGate\PdfGateClient;

$this->app->instance(
    PdfGateClient::class,
    PdfGateClient::createWithTransport('test_key', $fakeTransport)
);
```

`$fakeTransport` is any class implementing `HttpTransportInterface`. To test webhook listeners, use `Event::fake()` and dispatch the event class with a `WebhookPayload` built from `WebhookPayload::fromArray()`.

## Contributing

```bash
composer install
composer check
```

`composer check` validates `composer.json`, runs PHPStan and the test suite.

## License

MIT. See [LICENSE](LICENSE).
