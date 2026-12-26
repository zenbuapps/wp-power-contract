<?php
/**
 * Utils
 */

declare(strict_types=1);

namespace J7\PowerContract\Resources\Contract;

if (class_exists('J7\PowerContract\Resources\Contract\Utils')) {
	return;
}
/**
 * Class Utils
 */
abstract class Utils {

	/**
	 * 取得訂單的合約
	 *
	 * @param int                       $order_id 訂單 ID
	 * @param array<string, mixed>|null $args 額外參數
	 * @return \WP_Post[]|int[]
	 */
	public static function get_contracts_by_order_id( int $order_id, ?array $args = null ) {
		$default_args = [
			'post_type'      => Init::POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'meta_key'       => '_order_id',
			'meta_value'     => $order_id,
		];

		$args = \wp_parse_args( $args, $default_args );

		$contracts = \get_posts( $args );

		return self::filter_by_order_id( $contracts, $order_id );
	}

	/**
	 * 只留下確實關聯到訂單的合約
	 * 資料庫比對 meta_key 時不分大小寫與重音，名稱相近的表單欄位也會被查出來，所以要再精確比對一次
	 *
	 * @template T of \WP_Post|int
	 * @param array<T> $contracts 合約
	 * @param int      $order_id 訂單 ID
	 * @return array<T>
	 */
	public static function filter_by_order_id( array $contracts, int $order_id ): array {
		return \array_values(
			\array_filter(
				$contracts,
				static function ( $contract ) use ( $order_id ): bool {
					$contract_id = (int) ( \is_object( $contract ) ? $contract->ID : $contract );
					return (string) $order_id === (string) \get_post_meta( $contract_id, '_order_id', true );
				}
			)
		);
	}
}
