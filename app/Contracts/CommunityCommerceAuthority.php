<?php

namespace App\Contracts;

/**
 * Implemented by the first-party store using its verified destination and
 * offer records. Standalone Community leaves this contract unbound.
 */
interface CommunityCommerceAuthority
{
    /** The canonical base64 Ed25519 key of a currently verified installation. */
    public function verifiedDeliveryKey(string $installation): ?string;

    /**
     * Scope the projection to the still-verified destination and current key.
     * Null means the destination is no longer eligible.
     * Optional purchase_action follows the SAME existing authority/accepted-receipt
     * contract as OfficialProductOffers. It is additive to catalog v1; legacy offers
     * remain readable but do not thereby become qualified purchase actions.
     *
     * @return array{mode:'sandbox'|'live',offers:list<array{offer_id:string,product_id:string,amount:int,currency:string,cadence:string,expires_at:int,checkout_url?:string,price_reference?:array{currency:'USD',amount:11900,fixed?:true,valid_until?:int,synthetic?:bool},purchase_action?:array<string,mixed>}>}|null
     */
    public function catalog(string $installation, string $deliveryKey): ?array;

    /**
     * Idempotently stage the identity for first-party verification. A proof
     * made by the proposed key alone cannot verify the origin or beneficiary.
     * Never replace an existing key, origin or beneficiary through this method.
     *
     * @return array{status:'pending'|'verified',enrollment_id:string,pairing_available?:bool}
     */
    public function stageEnrollment(string $installation, string $origin, string $deliveryKey): array;
}
