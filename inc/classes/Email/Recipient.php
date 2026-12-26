<?php
/**
 * Recipient
 * 決定合約通知信要寄給哪一位客人
 */

declare(strict_types=1);

namespace J7\PowerContract\Email;

use J7\PowerContract\Resources\ContractTemplate\Init as ContractTemplate;

if (class_exists('J7\PowerContract\Email\Recipient')) {
	return;
}
/**
 * Class Recipient
 *
 * 優先順序（越能證明身分的越前面）：
 * 1. order   關聯訂單的帳單 email，簽署者必須能證明訂單是自己的（訂單的登入客人，或帶有正確的 order key）
 * 2. account 簽署當下登入帳號的 email
 * 3. form    合約模板裡 [pct_input name="user_email"] 欄位填寫的 email
 * 都沒有就不寄。
 *
 * 來源在簽署當下由伺服器決定並存進 meta，審核時只照來源取 email，不會再相信表單送來的其他資料。
 */
abstract class Recipient {

	/**
	 * 收件來源的 meta key，值為 order | account:{user_id} | form | none | throttled
	 */
	const META_KEY = '_pct_recipient';

	/** 合約模板裡 email 欄位的名稱 */
	const FORM_FIELD = 'user_email';

	/**
	 * 簽署當下決定收件來源
	 *
	 * @param array<string, mixed> $meta_data 已過濾的表單資料
	 * @param int                  $user_id 目前登入的用戶 ID，訪客為 0
	 * @param string               $order_key 表單帶來的訂單 key
	 * @return string 要存進 meta 的收件來源
	 */
	public static function detect_source( array $meta_data, int $user_id, string $order_key ): string {
		$template_id = self::to_int( $meta_data['contract_template_id'] ?? 0 );
		$template    = $template_id ? \get_post( $template_id ) : null;

		// 不是已發布的合約模板，不是正常的簽署流程
		if (!$template instanceof \WP_Post || ContractTemplate::POST_TYPE !== $template->post_type || 'publish' !== $template->post_status) {
			return 'none';
		}

		$source = 'none';
		if (self::owns_order( self::to_int( $meta_data['_order_id'] ?? 0 ), $user_id, $order_key )) {
			$source = 'order';
		} elseif ($user_id) {
			$source = "account:{$user_id}";
		} elseif (self::template_has_email_field( $template )) {
			$source = 'form';
		}

		$email = self::get_email_by_source(
			$source,
			self::to_int( $meta_data['_order_id'] ?? 0 ),
			$meta_data[ self::FORM_FIELD ] ?? ''
		);
		if ('' === $email) {
			return 'none';
		}

		return RateLimiter::allow( $email, 'form' === $source ) ? $source : 'throttled';
	}

	/**
	 * 取得合約的收件來源
	 *
	 * @param int $contract_id 合約 ID
	 * @return string
	 */
	public static function get_source( int $contract_id ): string {
		$source = \get_post_meta( $contract_id, self::META_KEY, true );
		if (\is_string( $source ) && '' !== $source) {
			return $source;
		}

		// 這個版本以前簽的合約沒有記錄來源，用相同的優先順序推算。只會在管理者審核時用到
		$order_id = self::to_int( \get_post_meta( $contract_id, '_order_id', true ) );
		if ('' !== self::get_email_by_source( 'order', $order_id, '' )) {
			return 'order';
		}
		$author_id = (int) \get_post_field( 'post_author', $contract_id );
		if ($author_id) {
			return "account:{$author_id}";
		}
		return 'form';
	}

	/**
	 * 取得合約的收件 email
	 *
	 * @param int $contract_id 合約 ID
	 * @return string 找不到或格式不正確時回傳空字串
	 */
	public static function get_email( int $contract_id ): string {
		return self::get_email_by_source(
			self::get_source( $contract_id ),
			self::to_int( \get_post_meta( $contract_id, '_order_id', true ) ),
			\get_post_meta( $contract_id, self::FORM_FIELD, true )
		);
	}

	/**
	 * 依來源取得 email
	 *
	 * @param string $source 收件來源
	 * @param int    $order_id 訂單 ID
	 * @param mixed  $form_email 表單填寫的 email
	 * @return string 找不到或格式不正確時回傳空字串
	 */
	private static function get_email_by_source( string $source, int $order_id, mixed $form_email ): string {
		$email = '';
		if ('order' === $source) {
			$order = self::get_order( $order_id );
			$email = $order ? $order->get_billing_email() : '';
		} elseif (\str_starts_with( $source, 'account:' )) {
			$user  = \get_userdata( (int) \substr( $source, 8 ) );
			$email = $user ? $user->user_email : '';
		} elseif ('form' === $source) {
			$email = \is_string( $form_email ) ? \trim( $form_email ) : '';
		}

		// is_email 不接受逗號與換行，不會變成一次寄給多人
		return (string) \is_email( $email );
	}

	/**
	 * 取得訂單，沒有 WooCommerce 時回傳 null
	 *
	 * @param int $order_id 訂單 ID
	 * @return \WC_Order|null
	 */
	public static function get_order( int $order_id ): ?\WC_Order {
		if (!$order_id || !\function_exists( 'wc_get_order' )) {
			return null;
		}
		$order = \wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * 簽署者是否能證明訂單是自己的，避免隨便填一個訂單編號就寄信給別人
	 *
	 * @param int    $order_id 訂單 ID
	 * @param int    $user_id 目前登入的用戶 ID
	 * @param string $order_key 訂單 key
	 * @return bool
	 */
	public static function owns_order( int $order_id, int $user_id, string $order_key ): bool {
		$order = self::get_order( $order_id );
		if (!$order) {
			return false;
		}
		if ($user_id && $order->get_customer_id() === $user_id) {
			return true;
		}
		return '' !== $order_key && \hash_equals( $order->get_order_key(), $order_key );
	}

	/**
	 * 合約模板是否真的有 email 欄位，沒有放這個欄位的網站不接受表單自行帶入 email
	 *
	 * @param \WP_Post $template 合約模板
	 * @return bool
	 */
	private static function template_has_email_field( \WP_Post $template ): bool {
		return 1 === \preg_match( '/\[pct_input\b[^\]]*\bname\s*=\s*["\']?' . self::FORM_FIELD . '\b/', $template->post_content );
	}

	/**
	 * 轉成正整數，陣列等非純值一律為 0
	 *
	 * @param mixed $value 值
	 * @return int
	 */
	private static function to_int( mixed $value ): int {
		return \is_scalar( $value ) ? \absint( $value ) : 0;
	}
}
