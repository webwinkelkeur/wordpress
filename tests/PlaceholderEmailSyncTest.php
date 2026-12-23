<?php

namespace WebwinkelKeur\WordPress\Tests;

use ReflectionProperty;
use WC_Order;
use WpOrg\Requests\Requests;

class PlaceholderEmailSyncTest extends TestCase {
    private const PLACEHOLDER = 'review-1@reviews.invalid';

    private $old_transports;

    public function set_up(): void {
        parent::set_up();
        // The plugin is a singleton; forget orders found in earlier tests.
        $p = new ReflectionProperty(self::plugin()->woocommerce, 'orders_by_number');
        $p->setAccessible(true);
        $p->setValue(self::plugin()->woocommerce, []);

        update_option('webwinkelkeur_product_reviews', true);
        update_option('webwinkelkeur_last_synced', '2027-01-10T12:00:00+01:00');
        $this->old_transports = Requests::$transport;
        Requests::$transport[serialize(['ssl' => true])] = FakeTransport::class;
        FakeTransport::$urls = [];
        FakeTransport::$status = 200;
        FakeTransport::$body = '<feed><reviews/></feed>';
    }

    public function tear_down(): void {
        Requests::$transport = $this->old_transports;
        parent::tear_down();
    }

    public function test_update_restores_email_customer_and_verified_owner(): void {
        $product_id = self::createProduct();
        $user_id = self::factory()->user->create(['user_email' => 'account@example.com']);
        $order = self::createPaidOrder($product_id, 'buyer@example.com', $user_id);
        self::syncReview(1, $product_id, 'Jan', 'Good', false, self::PLACEHOLDER);
        $comment_id = $this->syncedReview(1)->comment_ID;
        $this->assertFalse(wc_review_is_from_verified_owner($comment_id));
        self::feed(self::reviewXml(1, $product_id, 'Jan', 'Good', false, '', $order->get_order_number()));

        self::plugin()->woocommerce->syncReviews();

        $comment = $this->syncedReview(1);
        $this->assertSame($comment_id, $comment->comment_ID);
        $this->assertSame('buyer@example.com', $comment->comment_author_email);
        $this->assertSame((string) $user_id, (string) $comment->user_id);
        $this->assertTrue(wc_review_is_from_verified_owner($comment_id));
        $this->assertSame([false], self::requestsWithLastSynced());
    }

    public function test_customer_who_did_not_buy_the_product_is_not_verified(): void {
        $product_id = self::createProduct();
        $order = self::createPaidOrder(self::createProduct(), 'buyer@example.com');
        self::syncReview(1, $product_id, 'Jan', 'Good', false, self::PLACEHOLDER);
        self::feed(self::reviewXml(1, $product_id, 'Jan', 'Good', false, '', $order->get_order_number()));

        self::plugin()->woocommerce->syncReviews();

        $comment = $this->syncedReview(1);
        $this->assertSame('buyer@example.com', $comment->comment_author_email);
        $this->assertFalse(wc_review_is_from_verified_owner($comment->comment_ID));
    }

    public function test_full_sync_happens_once_even_if_a_review_keeps_its_placeholder(): void {
        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, self::PLACEHOLDER);
        self::feed(self::reviewXml(2, self::createProduct(), 'Kim', 'Good', false, ''));

        self::plugin()->woocommerce->syncReviews();
        self::plugin()->woocommerce->syncReviews();

        $this->assertSame(self::PLACEHOLDER, $this->syncedReview(1)->comment_author_email);
        $this->assertSame([false, true], self::requestsWithLastSynced());
    }

    public function test_full_sync_is_retried_after_a_failed_request(): void {
        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, self::PLACEHOLDER);
        FakeTransport::$status = 500;

        self::plugin()->woocommerce->syncReviews();
        self::plugin()->woocommerce->syncReviews();

        $this->assertSame([false, false], self::requestsWithLastSynced());
    }

    public function test_no_full_sync_without_placeholders(): void {
        self::syncReview(1, self::createProduct(), 'Jan', 'Good', false, 'jan@example.com');

        self::plugin()->woocommerce->syncReviews();

        $this->assertSame([true], self::requestsWithLastSynced());
    }

    public function test_placeholder_is_removed_when_the_order_is_unknown(): void {
        $product_id = self::createProduct();
        self::syncReview(1, $product_id, 'Jan', 'Good', false, self::PLACEHOLDER);

        self::syncReview(1, $product_id, 'Jan', 'Good', false, '', 'UNKNOWN-1');

        $this->assertSame('', $this->syncedReview(1)->comment_author_email);
    }

    public function test_verified_owner_is_kept_when_email_and_customer_stay_the_same(): void {
        $product_id = self::createProduct();
        self::syncReview(1, $product_id, 'Jan', 'First version', false, 'jan@example.com');
        $comment_id = $this->syncedReview(1)->comment_ID;
        update_comment_meta($comment_id, 'verified', 1);

        self::syncReview(1, $product_id, 'Jan', 'Second version', false, '');

        $this->assertSame('1', get_comment_meta($comment_id, 'verified', true));
    }

    private static function createPaidOrder(int $product_id, string $email, int $customer_id = 0): WC_Order {
        $order = wc_create_order(['customer_id' => $customer_id]);
        $order->add_product(wc_get_product($product_id));
        $order->set_billing_email($email);
        $order->set_status('completed');
        $order->save();
        return $order;
    }

    private static function feed(\SimpleXMLElement $review): void {
        $review->modified = '2027-01-10T12:00:00+01:00';
        $xml = preg_replace('/^<\?xml.*?\?>/', '', $review->asXML());
        FakeTransport::$body = "<feed><reviews>{$xml}</reviews></feed>";
    }

    /** @return bool[] */
    private static function requestsWithLastSynced(): array {
        return array_map(function ($url) {
            return strpos($url, 'last_synced=') !== false;
        }, FakeTransport::$urls);
    }
}

class FakeTransport {
    public static $urls = [];

    public static $status = 200;

    public static $body = '';

    public function request($url, $headers = [], $data = [], $options = []): string {
        self::$urls[] = $url;
        return 'HTTP/1.1 ' . self::$status . " Status\r\nContent-Type: application/xml\r\n\r\n" . self::$body;
    }

    public static function test($capabilities = []): bool {
        return true;
    }
}
