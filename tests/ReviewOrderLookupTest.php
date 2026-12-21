<?php

namespace WebwinkelKeur\WordPress\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use ReflectionProperty;
use WC_Order;

class ReviewOrderLookupTest extends TestCase {
    public function set_up(): void {
        parent::set_up();
        // The plugin is a singleton; forget orders found in earlier tests.
        $p = new ReflectionProperty(self::plugin()->woocommerce, 'orders_by_number');
        $p->setAccessible(true);
        $p->setValue(self::plugin()->woocommerce, []);
    }

    public function storageProvider(): array {
        return [
            'HPOS' => [true],
            'posts' => [false],
        ];
    }

    private static function useHpos(bool $hpos): void {
        update_option('woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no');
    }

    private static function createOrder(string $email, int $customer_id = 0): WC_Order {
        $order = wc_create_order(['customer_id' => $customer_id]);
        $order->set_billing_email($email);
        $order->save();
        return $order;
    }

    private static function numberOrders(string $prefix): void {
        add_filter('woocommerce_order_number', function ($number, $order) use ($prefix) {
            return $prefix . $order->get_id();
        }, 10, 2);
    }

    /** @dataProvider storageProvider */
    public function test_email_and_customer_come_from_the_order(bool $hpos): void {
        self::useHpos($hpos);
        $this->assertSame($hpos, OrderUtil::custom_orders_table_usage_is_enabled());
        $user_id = self::factory()->user->create(['user_email' => 'account@example.com']);
        $order = self::createOrder('buyer@example.com', $user_id);

        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, '', $order->get_order_number());

        $comment = $this->syncedReview(1);
        $this->assertSame('buyer@example.com', $comment->comment_author_email);
        $this->assertSame((string) $user_id, (string) $comment->user_id);
    }

    public function test_order_email_is_used_over_the_feed_email(): void {
        $order = self::createOrder('buyer@example.com');

        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, 'feed@example.com', $order->get_order_number());

        $this->assertSame('buyer@example.com', $this->syncedReview(1)->comment_author_email);
    }

    /** @dataProvider storageProvider */
    public function test_order_is_found_by_the_order_number_stored_with_the_invitation(bool $hpos): void {
        self::useHpos($hpos);
        self::numberOrders('INV-');
        $order = self::createOrder('buyer@example.com');
        // The shop has renumbered its orders since the invitation was sent.
        $order->update_meta_data(self::callPrivate(self::plugin()->woocommerce, 'getOrderNumberMetaKey'), 'OLD-' . $order->get_id());
        $order->save();

        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, '', 'OLD-' . $order->get_id());

        $this->assertSame('buyer@example.com', $this->syncedReview(1)->comment_author_email);
    }

    public function test_order_is_found_through_the_order_tracking_filter(): void {
        self::numberOrders('SEQ-');
        $order = self::createOrder('buyer@example.com');
        $order_id = $order->get_id();
        remove_filter('woocommerce_shortcode_order_tracking_order_id', 'wc_sanitize_order_id');
        add_filter('woocommerce_shortcode_order_tracking_order_id', function ($number) use ($order_id) {
            return $number === "SEQ-{$order_id}" ? $order_id : 0;
        });

        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, '', "SEQ-{$order_id}");

        $this->assertSame('buyer@example.com', $this->syncedReview(1)->comment_author_email);
    }

    public function test_order_with_a_different_order_number_is_not_used(): void {
        self::numberOrders('SEQ-');
        $order = self::createOrder('buyer@example.com');

        // The review's order number happens to be this order's ID, but the
        // order's own number is different, so it is a different order.
        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, '', (string) $order->get_id());

        $this->assertSame('', $this->syncedReview(1)->comment_author_email);
    }

    public function test_review_without_order_or_email_gets_no_email(): void {
        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, '', 'UNKNOWN-1');

        $comment = $this->syncedReview(1);
        $this->assertSame('', $comment->comment_author_email);
        $this->assertSame('0', (string) $comment->user_id);
    }

    public function test_review_synced_with_email_is_updated_when_the_feed_has_no_email(): void {
        $product_id = self::createProduct();
        $user_id = self::factory()->user->create(['user_email' => 'old@example.com']);
        self::syncReview(1, $product_id, 'Jan', 'First version', false, 'old@example.com');

        self::syncReview(1, $product_id, 'Jan', 'Second version', false, '');

        $comment = $this->syncedReview(1);
        $this->assertSame('Second version', $comment->comment_content);
        $this->assertSame('old@example.com', $comment->comment_author_email);
        $this->assertSame((string) $user_id, (string) $comment->user_id);
    }

    public function test_deleted_review_synced_with_email_is_removed_when_the_feed_has_no_email(): void {
        $product_id = self::createProduct();
        self::syncReview(1, $product_id, 'Jan', 'To be deleted', false, 'old@example.com');

        self::syncReview(1, $product_id, 'Jan', 'To be deleted', true, '');

        $this->assertCount(0, self::syncedReviews(1));
    }
}
