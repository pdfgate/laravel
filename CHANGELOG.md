# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Automatic signing: the facade forwards `requestRecipientSignature()`, `removeRecipientSignature()` and `deleteRecipient()`, and envelope recipients accept `autoSign` and `sendSignedCopy` (PHP SDK 1.4).
- `RecipientSignatureEnrolled` and `RecipientSignatureRevoked` events for the `recipient.signature.enrolled` and `recipient.signature.revoked` webhook event types.
- Change an envelope recipient: the facade forwards `changeEnvelopeRecipient()` to replace an envelope recipient who has not signed with another recipient (PHP SDK 1.5).
- `EnvelopeRecipientChanged` event for the `envelope.recipient.changed` webhook event type.
- Branding: the facade forwards `createBranding()`, `listBrandings()`, `getBranding()`, `updateBranding()` and `deleteBranding()`, and an envelope accepts `brandingId` (PHP SDK 1.6).
- Email subject and message: an envelope and an envelope recipient accept `requestSubject` and `requestNote` for the signature request email.
- Viewers: an envelope accepts `viewers`, people who do not sign and receive the signed documents by email.
- Signing templates: the facade forwards `createSigningTemplate()`, `listSigningTemplates()`, `getSigningTemplate()`, `updateSigningTemplate()`, `deleteSigningTemplate()` and `createSigningTemplateEnvelope()`, and an envelope created from a signing template has `getTemplate()` (PHP SDK 1.7).

### Changed

- Requires `pdfgate/pdfgate-sdk-php` 1.4 or later.
- Requires `pdfgate/pdfgate-sdk-php` 1.5 or later.
- Requires `pdfgate/pdfgate-sdk-php` 1.6 or later.
- Requires `pdfgate/pdfgate-sdk-php` 1.7 or later.

## [1.0.0] - 2026-10-28

### Added

- Service provider that binds `PdfGateClient` and `PdfGateManager` as singletons from `PDFGATE_API_KEY`.
- `PdfGate` facade exposing every SDK client method plus `download()`, `inline()` and `store()` helpers.
- Publishable `config/pdfgate.php`.
- Signed webhook endpoint at `POST /pdfgate/webhook`, registered automatically unless `pdfgate.webhook.auto_route` is false.
- `Route::pdfgateWebhook($uri, $name)` macro to declare webhook endpoints in the application's routes, each verified with its own secret from `pdfgate.webhook.secrets`.
- `WebhookReceived` event plus typed events for every envelope webhook event type, each carrying the payload and the receiving webhook's name.
