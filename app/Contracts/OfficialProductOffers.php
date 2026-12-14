<?php

namespace App\Contracts;

/** Catalog presentation only. No merchant credentials or entitlement issuer. */
interface OfficialProductOffers
{
    /**
     * Optional purchase_action is aiblue.offer-action.v1 from THIS existing authority.
     * It must reference an independently accepted receipt for the exact subject and mode.
     * Publication, price, annual duration or an empty catalog NEVER imply that acceptance.
     * Consumers admit the read-only projection with OfferActionProjection; its SHA check
     * binds fields but does not authenticate a receipt or grant order/entitlement authority.
     * Missing/unqualified metadata disables only that offer's operational purchase action.
     *
     * @return list<array<string,mixed>>
     */
    public function published(): array;

    /** Authorized operator and verified test destinations only.
     * @return list<array{product_id:string,review_url:string}> */
    public function sandboxOffers(): array;

    /** Current authenticated operator only; payment state is not entitlement/activation.
     * @return list<array<string,mixed>> */
    public function purchases(): array;
}
