<?php

namespace App\Contracts;

/** Read-only Installation Billing summary within the active tenant. */
interface MerchantBillingTotals
{
    /**
     * @return array{livemode:bool,as_of:string,invoices:list<array{currency:string,count:string,amount:string}>,prepaid:list<array{currency:string,count:string,amount:string}>,pending_grants:string,received:list<array{currency:string,amount:string,invoiceShareBasisPoints:int|null}>}
     */
    public function totals(string $workspace): array;
}
