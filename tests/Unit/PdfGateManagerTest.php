<?php

declare(strict_types=1);

namespace PdfGate\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Storage;
use PdfGate\Dto\PdfGateBranding;
use PdfGate\Dto\PdfGateDocumentMetadata;
use PdfGate\Dto\PdfGateEnvelope;
use PdfGate\Dto\PdfGateRecipient;
use PdfGate\Dto\PdfGateSigningTemplate;
use PdfGate\Http\HttpResponse;
use PdfGate\Laravel\Facades\PdfGate;
use PdfGate\Laravel\Tests\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PdfGateManagerTest extends TestCase
{
    private const PDF = "%PDF-1.4\n%fake\n";

    public function testFacadeForwardsClientMethods(): void
    {
        $this->transport->queueJson([
            'id' => 'doc_1',
            'status' => 'completed',
            'size' => 123,
            'createdAt' => '2026-10-27T12:00:00.000Z',
        ]);

        $document = PdfGate::generatePdf(['html' => '<h1>Hi</h1>']);

        $this->assertInstanceOf(PdfGateDocumentMetadata::class, $document);
        $this->assertSame('doc_1', $document->getId());
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame('https://api-sandbox.pdfgate.com/v1/generate/pdf', $this->transport->requests[0]->getUrl());
        $this->assertSame(['html' => '<h1>Hi</h1>', 'jsonResponse' => true], $this->transport->requests[0]->getJsonBody());
    }

    public function testFacadeForwardsAutomaticSigningMethods(): void
    {
        $this->transport->queueJson([
            'id' => 'rec_1',
            'email' => 'ceo@example.com',
            'createdAt' => '2026-10-27T12:00:00.000Z',
            'signature' => ['status' => 'pending', 'requestedAt' => '2026-11-01T08:17:47.782Z', 'useCount' => 0],
        ], 201);
        $this->transport->queueJson([
            'id' => 'rec_1',
            'email' => 'ceo@example.com',
            'createdAt' => '2026-10-27T12:00:00.000Z',
            'signature' => ['status' => 'revoked', 'revokedAt' => '2026-11-01T08:30:00.000Z', 'useCount' => 0],
        ]);
        $this->transport->queue(new HttpResponse(204, '', []));

        $pending = PdfGate::requestRecipientSignature('rec_1');
        $revoked = PdfGate::removeRecipientSignature('rec_1');
        PdfGate::deleteRecipient('rec_1');

        $this->assertInstanceOf(PdfGateRecipient::class, $pending);
        $this->assertSame('pending', $pending->getSignature()?->getStatus());
        $this->assertSame('revoked', $revoked->getSignature()?->getStatus());
        $this->assertCount(3, $this->transport->requests);
        $this->assertSame('POST', $this->transport->requests[0]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/recipient/rec_1/signature/request', $this->transport->requests[0]->getUrl());
        $this->assertSame('DELETE', $this->transport->requests[1]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/recipient/rec_1/signature', $this->transport->requests[1]->getUrl());
        $this->assertSame('DELETE', $this->transport->requests[2]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/recipient/rec_1', $this->transport->requests[2]->getUrl());
    }

    public function testFacadeForwardsChangeEnvelopeRecipient(): void
    {
        $this->transport->queueJson([
            'id' => 'env_1',
            'status' => 'in_progress',
            'createdAt' => '2026-12-21T12:00:00.000Z',
            'documents' => [
                [
                    'sourceDocumentId' => 'doc_1',
                    'status' => 'pending',
                    'recipients' => [
                        ['recipientId' => 'rec_2', 'email' => 'maria@example.com', 'status' => 'pending', 'fields' => []],
                    ],
                ],
            ],
        ], 201);
        $this->transport->queueJson([
            'id' => 'env_1',
            'status' => 'in_progress',
            'createdAt' => '2026-12-21T12:00:00.000Z',
            'documents' => [],
        ], 201);

        $envelope = PdfGate::changeEnvelopeRecipient('env_1', [
            'recipientId' => 'rec_1',
            'documentIds' => ['doc_1'],
            'newRecipientId' => 'rec_2',
        ]);
        PdfGate::changeEnvelopeRecipient('env_1', ['recipientId' => 'rec_1', 'newRecipientId' => 'rec_2']);

        $this->assertInstanceOf(PdfGateEnvelope::class, $envelope);
        $this->assertSame('rec_2', $envelope->getDocuments()[0]->getRecipients()[0]->getRecipientId());
        $this->assertCount(2, $this->transport->requests);
        $this->assertSame('POST', $this->transport->requests[0]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/envelope/env_1/change-recipient', $this->transport->requests[0]->getUrl());
        $this->assertSame(
            ['recipientId' => 'rec_1', 'documentIds' => ['doc_1'], 'newRecipientId' => 'rec_2'],
            $this->transport->requests[0]->getJsonBody()
        );
        $this->assertSame(['recipientId' => 'rec_1', 'newRecipientId' => 'rec_2'], $this->transport->requests[1]->getJsonBody());
    }

    public function testFacadeForwardsBrandingMethods(): void
    {
        $branding = [
            'id' => 'brd_1',
            'name' => 'Acme Inc.',
            'isDefault' => false,
            'logoUrl' => 'https://api-sandbox.pdfgate.com/branding/logo/abc.png',
            'logoWidth' => 240,
            'logoHeight' => 60,
            'primaryColor' => '#0055d4',
            'createdAt' => '2026-12-27T12:00:00.000Z',
        ];
        $logoPath = (string) tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($logoPath, 'png');

        $this->transport->queueJson($branding, 201);
        $this->transport->queueJson(['brandings' => [$branding]]);
        $this->transport->queueJson($branding);
        $this->transport->queueJson(array_diff_key($branding, ['primaryColor' => true]));
        $this->transport->queue(new HttpResponse(204, '', []));

        $created = PdfGate::createBranding([
            'name' => 'Acme Inc.',
            'logo' => new \CURLFile($logoPath, 'image/png', 'logo.png'),
            'primaryColor' => '#0055d4',
        ]);
        $list = PdfGate::listBrandings();
        $fetched = PdfGate::getBranding('brd_1');
        $updated = PdfGate::updateBranding('brd_1', ['primaryColor' => null]);
        PdfGate::deleteBranding('brd_1');
        unlink($logoPath);

        $this->assertInstanceOf(PdfGateBranding::class, $created);
        $this->assertSame('brd_1', $created->getId());
        $this->assertCount(1, $list);
        $this->assertSame('#0055d4', $fetched->getPrimaryColor());
        $this->assertNull($updated->getPrimaryColor());
        $this->assertCount(5, $this->transport->requests);
        $this->assertSame('POST', $this->transport->requests[0]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/branding', $this->transport->requests[0]->getUrl());
        $this->assertSame('Acme Inc.', $this->transport->requests[0]->getMultipartBody()['name'] ?? null);
        $this->assertSame('https://api-sandbox.pdfgate.com/brandings', $this->transport->requests[1]->getUrl());
        $this->assertSame('https://api-sandbox.pdfgate.com/branding/brd_1', $this->transport->requests[2]->getUrl());
        $this->assertSame('PATCH', $this->transport->requests[3]->getMethod());
        $this->assertSame(['primaryColor' => null], $this->transport->requests[3]->getJsonBody());
        $this->assertSame('DELETE', $this->transport->requests[4]->getMethod());
    }

    public function testFacadeForwardsSigningTemplateMethods(): void
    {
        $template = [
            'id' => 'tpl_1',
            'name' => 'Employment contract',
            'documents' => [
                [
                    'documentId' => 'doc_1',
                    'name' => 'Contract',
                    'roles' => [
                        [
                            'name' => 'employee',
                            'fields' => [
                                ['name' => 'employee_signature', 'type' => 'signature', 'required' => true, 'page' => 1],
                            ],
                        ],
                    ],
                ],
            ],
            'createdAt' => '2026-12-30T12:00:00.000Z',
        ];
        $envelope = [
            'id' => 'env_1',
            'status' => 'created',
            'createdAt' => '2026-12-30T12:00:00.000Z',
            'template' => ['id' => 'tpl_1', 'version' => 1],
            'documents' => [],
        ];
        $pagination = ['page' => 2, 'limit' => 10, 'totalRecords' => 11, 'totalPages' => 2];

        $this->transport->queueJson($template, 201);
        $this->transport->queueJson(['signingTemplates' => [$template], 'pagination' => $pagination]);
        $this->transport->queueJson($template);
        $this->transport->queueJson(array_merge($template, ['name' => 'Employment contract 2026']));
        $this->transport->queueJson($envelope, 201);
        $this->transport->queue(new HttpResponse(204, '', []));

        $created = PdfGate::createSigningTemplate([
            'name' => 'Employment contract',
            'documents' => [['sourceDocumentId' => 'src_1', 'name' => 'Contract']],
        ]);
        $list = PdfGate::listSigningTemplates(['page' => 2, 'limit' => 10]);
        $fetched = PdfGate::getSigningTemplate('tpl_1');
        $updated = PdfGate::updateSigningTemplate('tpl_1', ['name' => 'Employment contract 2026']);
        $createdEnvelope = PdfGate::createSigningTemplateEnvelope('tpl_1', [
            'requesterName' => 'Acme Inc.',
            'documents' => [
                [
                    'documentId' => 'doc_1',
                    'recipients' => [['role' => 'employee', 'email' => 'anna@example.com', 'name' => 'Anna Smith']],
                ],
            ],
        ]);
        PdfGate::deleteSigningTemplate('tpl_1');

        $this->assertInstanceOf(PdfGateSigningTemplate::class, $created);
        $this->assertSame('tpl_1', $created->getId());
        $this->assertNull($created->getVersion());
        $this->assertSame('employee', $created->getDocuments()[0]->getRoles()[0]->getName());
        $this->assertCount(1, $list->getSigningTemplates());
        $this->assertSame(11, $list->getPagination()->getTotalRecords());
        $this->assertSame('doc_1', $fetched->getDocuments()[0]->getDocumentId());
        $this->assertSame('Employment contract 2026', $updated->getName());
        $this->assertInstanceOf(PdfGateEnvelope::class, $createdEnvelope);
        $this->assertNotNull($createdEnvelope->getTemplate());
        $this->assertSame('tpl_1', $createdEnvelope->getTemplate()->getId());
        $this->assertSame(1, $createdEnvelope->getTemplate()->getVersion());
        $this->assertCount(6, $this->transport->requests);
        $this->assertSame('POST', $this->transport->requests[0]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/signing-template', $this->transport->requests[0]->getUrl());
        $this->assertSame('GET', $this->transport->requests[1]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/signing-templates?page=2&limit=10', $this->transport->requests[1]->getUrl());
        $this->assertSame('https://api-sandbox.pdfgate.com/signing-template/tpl_1', $this->transport->requests[2]->getUrl());
        $this->assertSame('PATCH', $this->transport->requests[3]->getMethod());
        $this->assertSame(['name' => 'Employment contract 2026'], $this->transport->requests[3]->getJsonBody());
        $this->assertSame('POST', $this->transport->requests[4]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/signing-template/tpl_1/envelope', $this->transport->requests[4]->getUrl());
        $this->assertSame('doc_1', $this->transport->requests[4]->getJsonBody()['documents'][0]['documentId'] ?? null);
        $this->assertSame('DELETE', $this->transport->requests[5]->getMethod());
        $this->assertSame('https://api-sandbox.pdfgate.com/signing-template/tpl_1', $this->transport->requests[5]->getUrl());
    }

    public function testFacadeForwardsBrandingRequestTextAndViewersOnAnEnvelope(): void
    {
        $response = [
            'id' => 'env_1',
            'status' => 'created',
            'createdAt' => '2026-12-27T12:00:00.000Z',
            'requestSubject' => 'Please sign {{documentName}}',
            'requestNote' => 'Hi {{recipientName}}',
            'viewers' => [['email' => 'legal@example.com', 'name' => 'Legal Team']],
            'documents' => [],
        ];
        $this->transport->queueJson($response + ['brandingId' => 'brd_1'], 201);
        $this->transport->queueJson($response, 201);

        $request = [
            'requesterName' => 'Acme Inc.',
            'requestSubject' => 'Please sign {{documentName}}',
            'requestNote' => 'Hi {{recipientName}}',
            'viewers' => [['email' => 'legal@example.com', 'name' => 'Legal Team']],
            'documents' => [
                [
                    'sourceDocumentId' => 'doc_1',
                    'name' => 'Service Agreement',
                    'recipients' => [
                        ['email' => 'anna@example.com', 'name' => 'Anna Smith', 'requestSubject' => 'For Anna'],
                    ],
                ],
            ],
        ];

        $branded = PdfGate::createEnvelope($request + ['brandingId' => 'brd_1']);
        $plain = PdfGate::createEnvelope($request + ['brandingId' => null]);

        $this->assertInstanceOf(PdfGateEnvelope::class, $branded);
        $this->assertSame('brd_1', $branded->getBrandingId());
        $this->assertSame('Please sign {{documentName}}', $branded->getRequestSubject());
        $this->assertSame('legal@example.com', $branded->getViewers()[0]->getEmail());
        $this->assertNull($plain->getBrandingId());
        $this->assertSame($request + ['brandingId' => 'brd_1'], $this->transport->requests[0]->getJsonBody());
        $body = $this->transport->requests[1]->getJsonBody() ?? [];
        $this->assertArrayHasKey('brandingId', $body);
        $this->assertNull($body['brandingId']);
    }

    public function testDownloadStreamsPdfAsAttachment(): void
    {
        $this->queuePdf();

        $response = PdfGate::download('doc_1', 'invoice.pdf');

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=invoice.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $this->capture($response));
        $this->assertSame('https://api-sandbox.pdfgate.com/file/doc_1', $this->transport->requests[0]->getUrl());
    }

    public function testInlineStreamsPdfInline(): void
    {
        $this->queuePdf();

        $response = PdfGate::inline('doc_1', 'invoice.pdf');

        $this->assertSame('inline; filename=invoice.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $this->capture($response));
    }

    public function testStoreWritesPdfToDisk(): void
    {
        $disk = Storage::fake('local');
        $this->queuePdf();

        $this->assertTrue(PdfGate::store('doc_1', 'invoices/doc_1.pdf', 'local'));

        $disk->assertExists('invoices/doc_1.pdf');
        $this->assertSame(self::PDF, $disk->get('invoices/doc_1.pdf'));
    }

    private function queuePdf(): void
    {
        $this->transport->queue(new HttpResponse(200, self::PDF, ['content-type' => 'application/pdf']));
    }

    private function capture(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}
