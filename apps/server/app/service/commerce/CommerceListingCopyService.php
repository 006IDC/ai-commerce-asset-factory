<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\CommerceListingCopyTransportInterface;
use app\service\PromptTemplateService;
use DomainException;
use Throwable;

final class CommerceListingCopyService
{
    public function __construct(
        private readonly CommerceDossierRepository $dossiers,
        private readonly CommerceListingCopyGuard $guard,
        private readonly CommerceListingCopyTransportInterface $transport,
        private readonly PromptTemplateService $prompts,
    ) {
    }

    /** @return array{configured:bool,model:string} */
    public function configuration(): array
    {
        return [
            'configured' => $this->transport->configured(),
            'model' => $this->transport->model(),
        ];
    }

    public function generate(int $merchantId, int $dossierId, int $merchantUserId): array
    {
        $dossier = $this->dossiers->dossier($merchantId, $dossierId);
        $this->assertDraft($dossier);
        $sourceHash = $this->guard->sourceHash($dossier);
        $prompt = $this->prompts->systemPrompt('listing_copy', [
            '{dossier_json}' => CanonicalPayload::json([
                'title' => (string) $dossier['title'],
                'category_ref' => (string) $dossier['category_ref'],
                'skus' => (array) $dossier['skus'],
                'facts' => (array) $dossier['facts'],
                'qualification_status' => (string) $dossier['qualification_status'],
                'qualifications' => (array) $dossier['qualifications'],
                'fulfillment' => (array) $dossier['fulfillment'],
            ]),
            '{allowed_source_paths}' => CanonicalPayload::json($this->guard->allowedSourcePaths($dossier)),
        ]);
        $callKey = implode(':', [
            'commerce-listing-copy',
            $merchantId,
            $dossierId,
            $sourceHash,
            ((int) ($dossier['copy_version'] ?? 0)) + 1,
        ]);

        try {
            $generated = $this->transport->generate($prompt, $merchantId, $callKey);
            $normalized = $this->guard->parse($generated['content'], $dossier);

            return $this->dossiers->storeCopyDraft(
                $merchantId,
                $dossierId,
                $merchantUserId,
                $normalized['copy'],
                $normalized['provenance'],
                [
                    'source_hash' => $sourceHash,
                    'model' => (string) $generated['model'],
                    'prompt_code' => 'builtin.system.listing_copy',
                    'prompt_hash' => hash('sha256', $prompt),
                    'request_id' => (string) $generated['request_id'],
                    'generated_at' => date('Y-m-d H:i:s'),
                ]
            );
        } catch (Throwable $exception) {
            $this->dossiers->storeCopyFailure($merchantId, $dossierId, $exception->getMessage());
            throw $exception;
        }
    }

    public function saveManual(int $merchantId, int $dossierId, int $merchantUserId, array $copy): array
    {
        $dossier = $this->dossiers->dossier($merchantId, $dossierId);
        $this->assertDraft($dossier);
        $normalized = $this->guard->manual($copy, $dossier);

        return $this->dossiers->storeCopyDraft(
            $merchantId,
            $dossierId,
            $merchantUserId,
            $normalized['copy'],
            $normalized['provenance'],
            [
                'source_hash' => $this->guard->sourceHash($dossier),
                'model' => 'merchant',
                'prompt_code' => 'manual',
                'prompt_hash' => null,
                'request_id' => null,
                'generated_at' => null,
            ]
        );
    }

    private function assertDraft(array $dossier): void
    {
        if ((string) ($dossier['status'] ?? '') !== 'draft') {
            throw new DomainException('只有尚未提交最终确认的商品资料可以编辑上架文案。');
        }
    }
}
