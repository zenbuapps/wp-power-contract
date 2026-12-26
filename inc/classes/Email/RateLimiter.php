<?php
/**
 * RateLimiter
 * 限制公開簽約表單能觸發的客人通知信數量
 */

declare(strict_types=1);

namespace J7\PowerContract\Email;

if (class_exists('J7\PowerContract\Email\RateLimiter')) {
	return;
}
/**
 * Class RateLimiter
 *
 * 只影響「要不要寄信給客人」，超過上限時合約仍會正常建立。
 */
abstract class RateLimiter {

	/**
	 * 是否還在上限內，是的話計數加一
	 *
	 * @param string $email 收件 email
	 * @param bool   $is_form_email 收件 email 是否來自表單輸入
	 * @return bool
	 */
	public static function allow( string $email, bool $is_form_email ): bool {
		$limits = [
			'recipient' => [
				'limit'  => 5,
				'window' => DAY_IN_SECONDS,
			],
			'ip'        => [
				'limit'  => 20,
				'window' => HOUR_IN_SECONDS,
			],
			'site'      => [
				'limit'  => 100,
				'window' => HOUR_IN_SECONDS,
			],
		];

		/**
		 * 調整客人通知信的頻率上限
		 * recipient 同一信箱（所有來源）、ip 同一 IP（表單來源）、site 全站（表單來源）
		 *
		 * @param array<string, array{limit: int, window: int}> $limits 上限次數與秒數
		 */
		$limits = \apply_filters( 'power_contract_customer_email_rate_limits', $limits );

		$subjects = [ 'recipient' => self::normalize_email( $email ) ];
		if ($is_form_email) {
			$subjects['ip']   = self::get_ip_range();
			$subjects['site'] = 'all';
		}

		if (!self::lock()) {
			return false;
		}

		$counters = [];
		$allowed  = true;
		foreach ($subjects as $bucket => $subject) {
			if (!isset( $limits[ $bucket ]['limit'], $limits[ $bucket ]['window'] )) {
				continue;
			}
			$key     = 'pct_rate_' . \md5( "{$bucket}|{$subject}" );
			$counter = \get_transient( $key );
			if (!\is_array( $counter ) || ( (int) ( $counter['reset'] ?? 0 ) ) <= \time()) {
				$counter = [
					'count' => 0,
					'reset' => \time() + (int) $limits[ $bucket ]['window'],
				];
			}
			if ( (int) $counter['count'] >= (int) $limits[ $bucket ]['limit']) {
				$allowed = false;
				break;
			}
			++$counter['count'];
			$counters[ $key ] = $counter;
		}

		if ($allowed) {
			foreach ($counters as $key => $counter) {
				\set_transient( $key, $counter, \max( 1, $counter['reset'] - \time() ) );
			}
		}

		self::unlock();
		return $allowed;
	}

	/**
	 * 同一個信箱的大小寫與 +tag 變化視為同一個
	 *
	 * @param string $email email
	 * @return string
	 */
	private static function normalize_email( string $email ): string {
		return (string) \preg_replace( '/\+[^@]*@/', '@', \strtolower( $email ) );
	}

	/**
	 * 取得連線 IP。X-Forwarded-For 等標頭可以由送出者自行偽造，所以只用 REMOTE_ADDR
	 *
	 * @return string IPv6 以 /64 為單位
	 */
	private static function get_ip_range(): string {
		$ip     = \sanitize_text_field( \wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$packed = \filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? \inet_pton( $ip ) : false;
		return $packed ? \bin2hex( \substr( $packed, 0, 8 ) ) : $ip;
	}

	/**
	 * 用資料庫鎖避免同時送出的請求一起通過檢查
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		global $wpdb;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// '0' 為等待逾時；null 為資料庫不支援，此時仍以計數把關
		return '0' !== $result;
	}

	/**
	 * 釋放資料庫鎖
	 *
	 * @return void
	 */
	private static function unlock(): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 鎖的名稱，同一台資料庫主機可能有多個網站
	 *
	 * @return string
	 */
	private static function lock_name(): string {
		global $wpdb;
		return 'pct_rate_' . \md5( DB_NAME . $wpdb->prefix );
	}
}
