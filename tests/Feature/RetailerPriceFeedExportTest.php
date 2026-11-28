<?php

namespace Tests\Feature;

use App\Services\PcppPriceService;
use PHPUnit\Framework\TestCase;

class RetailerPriceFeedExportTest extends TestCase
{
    public function test_requested_pcpp_retailers_are_recognised_as_trusted_merchants(): void
    {
        foreach (['Scan', 'scancouk', 'Box.co.uk', 'CCL', 'cclonline', 'morethanpc', 'Overclockers.co.uk'] as $merchant) {
            $this->assertTrue(PcppPriceService::isTrustedMerchant($merchant), $merchant);
        }

        $this->assertFalse(PcppPriceService::isTrustedMerchant('CCL Marketplace'));
    }

    public function test_ccl_pxf_affiliate_link_is_unwrapped_to_the_retailer_host(): void
    {
        $html = '<table><tr>'
            .'<td class="td__logo"><a href="https://ccl.pxf.io/c/79301/1991091/24481?prodsku=BX8071512400F&amp;u=https%3A%2F%2Fwww.cclonline.com%2Fproducts%2Fcpu%2F&amp;intsrc=1" data-merchant-tag="cclonline">CCL</a></td>'
            .'<td class="td__availability td__availability--inStock">In stock</td>'
            .'<td class="td__finalPrice"><a href="https://ccl.pxf.io/c/79301/1991091/24481?prodsku=BX8071512400F&amp;u=https%3A%2F%2Fwww.cclonline.com%2Fproducts%2Fcpu%2F&amp;intsrc=1">£129.99</a></td>'
            .'</tr></table>';

        $offers = (new PcppPriceService())->extractRows($html);

        $this->assertCount(1, $offers);
        $this->assertSame('www.cclonline.com', parse_url($offers[0]['merchant_url'], PHP_URL_HOST));
        $this->assertTrue(PcppPriceService::isTrustedMerchant($offers[0]['merchant']));
    }
}
