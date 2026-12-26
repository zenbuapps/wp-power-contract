<?php
/**
 * Ajax
 */

declare(strict_types=1);

namespace J7\PowerContract\Resources\Contract;

use J7\PowerContract\Plugin;
use J7\PowerContract\Utils\OrderAccess;
use J7\WpUtils\Classes\WP;
use J7\WpUtils\Classes\General;
use J7\PowerContract\Email\Recipient;

if (class_exists('J7\PowerContract\Resources\Contract\Ajax')) {
	return;
}
/**
 * Class Ajax
 */
final class Ajax {
	use \J7\WpUtils\Traits\SingletonTrait;

	/**
	 * Constructor
	 */
	public function __construct() {
		\add_action( 'wp_ajax_create_contract', [ __CLASS__, 'create_contract' ] );
		\add_action( 'wp_ajax_nopriv_create_contract', [ __CLASS__, 'create_contract' ] );
	}

	/**
	 * Create Contract
	 *
	 * @return void
	 */
	public static function create_contract(): void {
		// 驗證 nonce
		if ( !\check_ajax_referer( Plugin::$kebab, 'nonce' ) ) {
			\wp_send_json_error(
				[
					'title'       => 'OOPS! 合約簽屬中發生錯誤!',
					'description' => 'nonce 錯誤或過期，請重新整理頁面',
				]
				);
		}

		// sanitize $_POST
		unset( $_POST['nonce'] );
		unset( $_POST['action'] );
		$post_data               = WP::sanitize_text_field_deep( $_POST, false, [ 'screenshot', 'signature' ] );
		$post_data['client_ip']  = General::get_client_ip();
		// _pct_ 開頭的 meta 只能由伺服器寫入
		$post_data = \array_filter( $post_data, static fn( $key ) => !\str_starts_with( (string) $key, '_pct_' ), ARRAY_FILTER_USE_KEY );
		try {
			WP::include_required_params( $post_data, [ 'contract_template_id' ] );
		} catch ( \Exception $e ) {
			\wp_send_json_error(
				[
					'code'    => 'sign_error',
					'message' => $e->getMessage(),
				]
			);
		}

		// 只有訂單本人或管理者能把合約關聯到訂單。其他情況仍可簽約，編號另外記下來讓管理者自行核對
		$requested_order_id = \absint( \is_scalar( $post_data['_order_id'] ?? '' ) ? ( $post_data['_order_id'] ?? '' ) : '' );
		$order              = OrderAccess::get_accessible_order( $requested_order_id, $post_data['_order_key'] ?? null );
		unset( $post_data['_order_id'], $post_data['_order_key'], $post_data['_unverified_order_id'] );
		if ( $order ) {
			$post_data['_order_id'] = $order->get_id();
		} elseif ( $requested_order_id ) {
			$post_data['_unverified_order_id'] = $requested_order_id;
		}

		$user_id   = \get_current_user_id();
		$user_name = $post_data['user_name'] ?? '未填寫姓名';

		$img_info = WP::upload_single_base64_image( $post_data['screenshot'], 'contract', true );
		unset( $post_data['screenshot'] );

		[
			'data' => $data,
			'meta_data' => $meta_data
		] = WP::separator($post_data, 'post');

		// 這是公開表單，狀態、作者、文章 ID 等欄位由伺服器決定，不接受表單指定
		$data = \array_intersect_key( $data, \array_flip( [ 'post_title', 'post_content', 'post_excerpt' ] ) );

		$contract_template_name      = \get_the_title( $meta_data['contract_template_id'] );
		$meta_data['screenshot_url'] = $img_info['url'];

		$meta_data[ Recipient::META_KEY ] = Recipient::detect_source( $meta_data, $user_id );

		$data['meta_input'] = $meta_data;
		$default_args       = [
			'post_type'   => Init::POST_TYPE,
			'post_status' => 'pending',
			'post_title'  => sprintf(
			/*html*/'%1$s 合約 - %2$s %3$s',
			$contract_template_name,
			$user_name,
			$user_id ? "對應 user_id: #{$user_id}" : ''
			),
			'post_author' => $user_id,
		]; // phpcs:ignore

		$args = \wp_parse_args( $data, $default_args );

		// insert data
		$new_contract_id = \wp_insert_post( $args );

		\do_action( 'power_contract_contract_created', $new_contract_id, $args );

		$order_id     = isset( $args['meta_input']['_order_id'] ) ? (int) $args['meta_input']['_order_id'] : null;
		$redirect     = $args['meta_input']['_redirect'] ?? null;
		$redirect_url = self::get_redirect_url($order_id, $redirect);

		// 訂單未通過驗證時導向通用感謝頁，不論訂單是否存在結果都相同
		if ( ! $order && $requested_order_id && 'thankyou' === $redirect && \function_exists( 'wc_get_endpoint_url' ) ) {
			$redirect_url = \add_query_arg(
				[
					'is_signed' => 'yes',
				],
				\wc_get_endpoint_url( 'order-received', (string) $requested_order_id, \wc_get_checkout_url() )
				);
		}

		\wp_send_json_success(
			[
				'code'         => 'sign_success',
				'message'      => '',
				'redirect_url' => $redirect_url,
			]
			);
	}


	/**
	 * Get redirect url
	 *
	 * @param int|null    $order_id 訂單 ID
	 * @param string|null $redirect redirect
	 * @return string
	 */
	public static function get_redirect_url( ?int $order_id, ?string $redirect ): string {
		if ( ! \function_exists( 'wc_get_order' ) ) {
			return '';
		}

		$order = $order_id ? \wc_get_order( $order_id ) : null;
		if ($order ) {
			$order->update_meta_data( 'is_signed', 'yes' );
			$order->save();
		}

		$redirect_url = match ( $redirect) {
			'checkout' => \add_query_arg(
				[
					'is_signed' => 'yes',
				],
				\wc_get_checkout_url()
				),
			'thankyou' => $order ? \add_query_arg(
				[
					'is_signed' => 'yes',
				],
				$order->get_checkout_order_received_url()
				) : '',
			default => '',
		};

		return $redirect_url;
	}
}
