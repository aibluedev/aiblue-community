<?php

namespace Tests\Feature\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Platform\Commerce\CommunityCommerceProtocol as Protocol;
use App\Platform\Modules\CommunityExtensionOffers;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommunityBrlOffersTest extends TestCase
{
    public function test_native_brl_offer_is_bound_to_sku_and_approved_amount(): void
    {
        $offer = ['product_id' => 'official.skills', 'amount' => 34900, 'currency' => 'BRL', 'cadence' => 'one_time'];
        $core = [...$offer, 'product_id' => 'core.basic', 'amount' => 499000, 'cadence' => 'annual'];
        $this->assertFalse(Protocol::offerCurrency([...$offer, 'currency' => 'USD'], 'live', time()));
        $this->assertTrue(Protocol::matchesPublishedTerms([...$core, 'months' => 12]));
        $this->assertFalse(Protocol::matchesPublishedTerms([...$core, 'months' => null]));
        $this->assertFalse(Protocol::matchesPublishedTerms([...$offer, 'currency' => 'USD']));
        foreach (['sandbox', 'live'] as $mode) {
            $this->assertTrue(Protocol::offerCurrency($offer, $mode, time()));
            $this->assertTrue(Protocol::offerCurrency($core, $mode, time()));
            foreach ([['amount' => 349], ['product_id' => 'unknown'], ['product_id' => 'official.billing'],
                ['price_reference' => null], ['currency' => 'EUR'], ['cadence' => 'annual']] as $invalid) {
                $this->assertFalse(Protocol::offerCurrency([...$offer, ...$invalid], $mode, time()));
            }
            $this->assertFalse(Protocol::offerCurrency([...$core, 'cadence' => 'one_time'], $mode, time()));
        }
    }

    public function test_live_community_only_accepts_fixed_one_time_billing_price(): void
    {
        $offer = ['product_id' => 'official.billing', 'amount' => 59500, 'currency' => 'BRL',
            'cadence' => 'one_time', 'price_reference' => ['fixed' => true, 'currency' => 'USD', 'amount' => 11900]];
        $this->assertTrue(Protocol::offerCurrency($offer, 'live', time()));
        foreach ([['amount' => 595], ['cadence' => 'annual'], ['product_id' => 'core.basic']] as $change) {
            $this->assertFalse(Protocol::offerCurrency([...$offer, ...$change], 'live', time()));
        }
    }

    public function test_catalog_projects_only_sandbox_billing_reference_and_rejects_replay(): void
    {
        $installation = (string) Str::uuid();
        $keys = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($keys));
        $reference = ['currency' => 'USD', 'amount' => 11900, 'valid_until' => time() + 3600, 'synthetic' => true];
        $offer = ['offer_id' => (string) Str::uuid(), 'product_id' => 'official.billing', 'amount' => 59500,
            'currency' => 'BRL', 'cadence' => 'one_time', 'expires_at' => time() + 300, 'price_reference' => $reference];
        $authority = $this->mock(CommunityCommerceAuthority::class);
        $authority->shouldReceive('verifiedDeliveryKey')->with($installation)->twice()->andReturn($public);
        $authority->shouldReceive('catalog')->once()->andReturn(['mode' => 'sandbox', 'offers' => [
            [...$offer, 'internal_rate' => 'do-not-project'],
            [...$offer, 'product_id' => 'core.basic'],
            [...$offer, 'price_reference' => [...$reference, 'amount' => 11901]],
            [...$offer, 'price_reference' => [...$reference, 'valid_until' => time() - 1]],
        ]]);
        $at = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $headers = ['X-AiBlue-Time' => $at, 'X-AiBlue-Nonce' => $nonce, 'X-AiBlue-Signature' => base64_encode(
            sodium_crypto_sign_detached(Protocol::catalogMessage($installation, $at, $nonce), sodium_crypto_sign_secretkey($keys))
        )];
        $path = Protocol::CATALOG.'?installation='.$installation;
        $this->getJson($path, $headers)->assertOk()->assertExactJson([
            'schema' => 'aiblue.community-offers.v1', 'installation' => $installation, 'mode' => 'sandbox', 'offers' => [$offer],
        ]);
        $this->getJson($path, $headers)->assertForbidden();
        $this->assertFalse(Protocol::offerCurrency($offer, 'live', time()));
    }

    public function test_community_preserves_brl_total_and_reference_without_rewriting_usd_or_accepting_foreign_scope(): void
    {
        $installation = (string) Str::uuid();
        $keys = sodium_crypto_sign_keypair();
        $path = tempnam(sys_get_temp_dir(), 'community-brl-');
        chmod($path, 0600);
        file_put_contents($path, base64_encode(sodium_crypto_sign_secretkey($keys)));
        try {
            config(['ai.installation_id' => $installation, 'official_modules.commerce_origin' => 'https://store.example.test',
                'official_modules.commerce_catalog_mode' => 'sandbox', 'official_modules.delivery_key_file' => $path]);
            $offer = ['offer_id' => (string) Str::uuid(), 'product_id' => 'official.billing', 'amount' => 59500,
                'currency' => 'BRL', 'cadence' => 'one_time', 'expires_at' => time() + 300,
                'price_reference' => ['currency' => 'USD', 'amount' => 11900, 'valid_until' => time() + 3600, 'synthetic' => true]];
            $usd = [...$offer, 'product_id' => 'official.skills', 'currency' => 'USD', 'amount' => 6900];
            unset($usd['price_reference']);
            $body = ['schema' => 'aiblue.community-offers.v1', 'installation' => $installation,
                'mode' => 'sandbox', 'offers' => [$offer, $usd, [...$offer, 'product_id' => 'core.basic'],
                    [...$usd, 'product_id' => 'core.basic'], [...$usd, 'product_id' => 'core.plus', 'cadence' => 'annual']]];
            Http::preventStrayRequests();
            Http::fakeSequence()->push($body)->push([...$body, 'installation' => (string) Str::uuid()])->push([...$body, 'mode' => 'live']);
            $consumer = app(CommunityExtensionOffers::class);
            $result = $consumer->available();
            $this->assertSame('BRL', $result['official.billing']['currency']);
            $this->assertSame(59500, $result['official.billing']['amount']);
            $this->assertSame($offer['price_reference'], $result['official.billing']['price_reference']);
            $this->assertSame('USD', $result['official.skills']['currency']);
            $this->assertArrayNotHasKey('price_reference', $result['official.skills']);
            $this->assertArrayNotHasKey('core.basic', $result);
            $this->assertSame(12, $result['core.plus']['months']);
            $this->assertStringEndsWith('?installation='.$installation, $result['core.plus']['url']);
            $this->assertNull($consumer->available());
            $this->assertNull($consumer->available());
            Http::assertSentCount(3);
        } finally {
            unlink($path);
        }
    }
}
