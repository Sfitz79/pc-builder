<?php

namespace Tests\Feature;

use Tests\TestCase;

class PrebuiltCatalogueRedirectTest extends TestCase
{
    public function test_prebuilts_url_redirects_to_the_shopify_catalogue(): void
    {
        $this->get('/prebuilts')
            ->assertRedirect('https://pctechguyonline.myshopify.com/collections/all');
    }

    public function test_catalogue_url_redirects_to_the_shopify_catalogue(): void
    {
        $this->get('/catalogue')
            ->assertRedirect('https://pctechguyonline.myshopify.com/collections/all');
    }
}
