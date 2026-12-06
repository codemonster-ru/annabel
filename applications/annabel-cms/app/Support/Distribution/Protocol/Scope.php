<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

final readonly class Scope
{
    /**
     * Operator-provisioned scope. The product list is explicit even when empty.
     *
     * @param list<string> $licensedProducts
     */
    public function __construct(
        public string $repositoryId,
        public string $publisherId,
        public string $issuerId,
        public array $licensedProducts,
        public bool $allowReferenceCarriers = false,
    ) {
        Wire::segment($repositoryId);
        Wire::segment($publisherId);
        Wire::segment($issuerId);
        foreach ($licensedProducts as $product) {
            if (!str_starts_with(Wire::product($product), $publisherId . '/')) {
                throw new ProtocolError('document_scope_mismatch');
            }
        }
        Wire::ordered($licensedProducts);
    }

    public function check(Envelope $document): void
    {
        $signed = $document->signed;
        if ($document->type->isDistribution()) {
            if ($signed->publisherId !== $this->publisherId || $signed->repositoryId !== $this->repositoryId) {
                throw new ProtocolError('document_scope_mismatch');
            }

            if ($document->type === DocumentType::Catalogue && !$this->allowReferenceCarriers) {
                foreach ($signed->releases as $release) {
                    if ($release->target->owner?->manifestSchema === 1) {
                        throw new ProtocolError('legacy_carrier_not_allowed');
                    }
                }
            }

            return;
        }

        if ($signed->issuerId !== $this->issuerId || (isset($signed->productId)
            && !in_array($signed->productId, $this->licensedProducts, true))
        ) {
            throw new ProtocolError('document_scope_mismatch');
        }
    }

    /** @return array{repositoryId: string, publisherId: string, issuerId: string, licensedProducts: list<string>, allowReferenceCarriers: bool} */
    public function identity(): array
    {
        return [
            'repositoryId' => $this->repositoryId, 'publisherId' => $this->publisherId, 'issuerId' => $this->issuerId,
            'licensedProducts' => $this->licensedProducts, 'allowReferenceCarriers' => $this->allowReferenceCarriers,
        ];
    }
}
