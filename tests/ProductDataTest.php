<?php

namespace WebwinkelKeur\WordPress\Tests;

use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;

class ProductDataTest extends TestCase {
    public function test_simple_product_is_sent_without_variant(): void {
        $product_id = self::createProduct();

        $products = self::productData(self::orderWith($product_id));

        $this->assertCount(1, $products);
        $this->assertSame($product_id, $products[0]['id']);
        $this->assertSame('Test product', $products[0]['name']);
        $this->assertArrayNotHasKey('variant', $products[0]);
    }

    public function test_variation_is_sent_as_variant_of_its_parent(): void {
        $parent_id = self::createVariableProduct();
        $variation_id = self::createVariation($parent_id, 'XL', 'SHIRT-XL');
        update_post_meta($variation_id, self::gtinMetaKey(), '8712345678906');

        $products = self::productData(self::orderWith($variation_id));

        $this->assertCount(1, $products);
        $this->assertSame($parent_id, $products[0]['id']);
        $this->assertSame('Shirt', $products[0]['name']);
        $this->assertSame(get_permalink($parent_id), $products[0]['url']);
        $variant = $products[0]['variant'];
        $this->assertSame($variation_id, $variant['id']);
        $this->assertSame('Shirt - XL', $variant['name']);
        $this->assertStringContainsString('attribute_size=XL', $variant['url']);
        $this->assertSame('SHIRT-XL', $variant['sku']);
        $this->assertSame('8712345678906', $variant['gtin']);
    }

    public function test_two_variations_of_one_product_keep_their_own_variant(): void {
        $parent_id = self::createVariableProduct();
        $xl_id = self::createVariation($parent_id, 'XL', 'SHIRT-XL');
        $xxl_id = self::createVariation($parent_id, '2XL', 'SHIRT-2XL');

        $products = self::productData(self::orderWith($xl_id, $xxl_id));

        $this->assertSame([$parent_id, $parent_id], array_column($products, 'id'));
        $this->assertSame([$xl_id, $xxl_id], array_column(array_column($products, 'variant'), 'id'));
    }

    public function test_separate_variations_setting_sends_variation_as_product(): void {
        update_option(self::plugin()->getOptionName('separate_variations'), true);
        $parent_id = self::createVariableProduct();
        $variation_id = self::createVariation($parent_id, 'XL', 'SHIRT-XL');

        $products = self::productData(self::orderWith($variation_id));

        $this->assertCount(1, $products);
        $this->assertSame($variation_id, $products[0]['id']);
        $this->assertSame('Shirt - XL', $products[0]['name']);
        $this->assertSame('SHIRT-XL', $products[0]['sku']);
        $this->assertArrayNotHasKey('variant', $products[0]);
    }

    public function parentGtinAttributeProvider(): array {
        return [
            'one GTIN' => [['8712345678906'], '8712345678906'],
            'multiple GTINs' => [['8712345678906', '8712345678913'], null],
        ];
    }

    /** @dataProvider parentGtinAttributeProvider */
    public function test_grouped_parent_only_sends_a_single_attribute_gtin(array $gtins, ?string $expected): void {
        $attribute = new WC_Product_Attribute();
        $attribute->set_name('GTIN');
        $attribute->set_options($gtins);
        $attribute->set_variation(true);
        $parent = new WC_Product_Variable();
        $parent->set_name('Shirt');
        $parent->set_attributes([$attribute]);
        $parent_id = $parent->save();

        $variation = new WC_Product_Variation();
        $variation->set_parent_id($parent_id);
        $variation->set_attributes(['gtin' => '8712345678906']);
        $variation->set_regular_price('10');
        $variation_id = $variation->save();
        update_option(self::plugin()->getOptionName('custom_gtin'), 'custom_attributeGTIN');
        $order = self::orderWith($variation_id);

        $products = self::productData($order);
        $this->assertSame($expected, $products[0]['gtin']);
        $this->assertSame('8712345678906', $products[0]['variant']['gtin']);

        update_option(self::plugin()->getOptionName('separate_variations'), true);
        $products = self::productData($order);
        $this->assertSame($variation_id, $products[0]['id']);
        $this->assertSame('8712345678906', $products[0]['gtin']);
    }

    public function wpmlProductPairProvider(): array {
        return [
            'both translated' => [true, true],
            'only parent translated' => [true, false],
            'only variation translated' => [false, true],
        ];
    }

    /** @dataProvider wpmlProductPairProvider */
    public function test_wpml_keeps_the_parent_and_variation_paired(bool $translate_parent, bool $translate_variation): void {
        $parent_id = self::createVariableProduct();
        $variation_id = self::createVariation($parent_id, 'XL', 'SHIRT-XL');
        $translated_parent_id = self::createVariableProduct();
        $translated_variation_id = self::createVariation($translated_parent_id, 'XL', 'SHIRT-XL-FR');
        $order = self::orderWith($variation_id);

        $translations = [];
        if ($translate_parent) {
            $translations[$parent_id] = $translated_parent_id;
        }
        if ($translate_variation) {
            $translations[$variation_id] = $translated_variation_id;
        }
        $translate = static function ($id, $type, $return_original_if_missing, $lang) use ($translations) {
            return $lang === 'fr' ? ($translations[$id] ?? ($return_original_if_missing ? $id : null)) : $id;
        };
        add_filter('wpml_object_id', $translate, 10, 4);
        try {
            $products = self::productData($order, 'fr');
        } finally {
            remove_filter('wpml_object_id', $translate);
        }

        $use_translated_pair = $translate_parent && $translate_variation;
        $this->assertCount(1, $products);
        $this->assertSame($use_translated_pair ? $translated_parent_id : $parent_id, $products[0]['id']);
        $this->assertSame($use_translated_pair ? $translated_variation_id : $variation_id, $products[0]['variant']['id']);
    }

    private static function createVariableProduct(): int {
        $attribute = new WC_Product_Attribute();
        $attribute->set_name('Size');
        $attribute->set_options(['XL', '2XL']);
        $attribute->set_variation(true);
        $attribute->set_visible(true);

        $product = new WC_Product_Variable();
        $product->set_name('Shirt');
        $product->set_attributes([$attribute]);
        return $product->save();
    }

    private static function createVariation(int $parent_id, string $size, string $sku): int {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id($parent_id);
        $variation->set_attributes(['size' => $size]);
        $variation->set_sku($sku);
        $variation->set_regular_price('10');
        return $variation->save();
    }

    private static function orderWith(int ...$product_ids): array {
        $order = wc_create_order();
        foreach ($product_ids as $product_id) {
            $order->add_product(wc_get_product($product_id), 1);
        }
        $order->save();
        return self::callPrivate(self::plugin()->woocommerce, 'get_data', $order, []);
    }

    private static function productData(array $order_arr, ?string $lang = null): array {
        return self::callPrivate(self::plugin()->woocommerce, 'get_product_data', $order_arr, $lang);
    }

    private static function gtinMetaKey(): string {
        return self::callPrivate(self::plugin()->woocommerce, 'getGtinMetaKey');
    }
}
