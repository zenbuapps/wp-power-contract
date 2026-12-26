<?php
/**
 * OrderAccess
 * 判斷目前的瀏覽者能不能使用某張訂單的資料
 */

declare(strict_types=1);

namespace J7\PowerContract\Utils;

if (class_exists('J7\PowerContract\Utils\OrderAccess')) {
	return;
}
/**
 * Class OrderAccess
 *
 * 訂單編號是連號，不能當作身分證明，必須是訂單本人登入、帶有正確的訂單 key，或有管理訂單的權限
 */
abstract class OrderAccess {

	/**
	 * 取得訂單
	 *
	 * @param mixed $order_id 訂單 ID，可直接傳入未驗證的請求參數
	 * @return \WC_Order|null 沒有 WooCommerce、訂單不存在或參數不是單一數值時為 null
	 */
	public static function get_order( mixed $order_id ): ?\WC_Order {
		if (!\is_scalar( $order_id ) || !\absint( $order_id ) || !\function_exists( 'wc_get_order' )) {
			return null;
		}
		$order = \wc_get_order( \absint( $order_id ) );
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * 是否為訂單本人：登入的就是訂單的會員，或帶有正確的訂單 key。訪客訂單只能靠 key
	 *
	 * @param \WC_Order $order 訂單
	 * @param mixed     $order_key 訂單 key，可直接傳入未驗證的請求參數
	 * @return bool
	 */
	public static function is_owner( \WC_Order $order, mixed $order_key ): bool {
		$user_id = \get_current_user_id();
		if ($user_id && $order->get_customer_id() === $user_id) {
			return true;
		}
		$correct_key = $order->get_order_key();
		return '' !== $correct_key && \is_string( $order_key ) && \hash_equals( $correct_key, $order_key );
	}

	/**
	 * 取得目前瀏覽者有權使用的訂單
	 *
	 * @param mixed $order_id 訂單 ID，可直接傳入未驗證的請求參數
	 * @param mixed $order_key 訂單 key，可直接傳入未驗證的請求參數
	 * @return \WC_Order|null 無權使用與訂單不存在都是 null，呼叫端不應區分兩者
	 */
	public static function get_accessible_order( mixed $order_id, mixed $order_key ): ?\WC_Order {
		$order = self::get_order( $order_id );
		if (!$order) {
			return null;
		}
		return self::is_owner( $order, $order_key ) || \current_user_can( 'edit_shop_orders' ) ? $order : null;
	}

	/**
	 * 取得網址參數指定、且目前瀏覽者有權使用的訂單
	 *
	 * @return \WC_Order|null
	 */
	public static function get_order_from_url(): ?\WC_Order {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 只用來比對
		return self::get_accessible_order( $_GET['order_id'] ?? null, \wp_unslash( $_GET['key'] ?? null ) );
	}

	/**
	 * 取得訂單的簽署連結，帶有訂單 key 才能自動填入訂單資料
	 *
	 * @param int|string|\WP_Post $contract_template 合約模板
	 * @param \WC_Order           $order 訂單
	 * @return string
	 */
	public static function get_signing_url( $contract_template, \WC_Order $order ): string {
		return \add_query_arg(
			[
				'redirect' => 'thankyou',
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			],
			(string) \get_permalink( $contract_template )
		);
	}
}
