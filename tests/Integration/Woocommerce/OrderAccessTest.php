<?php
/**
 * 訂單資料使用權限整合測試
 * 自動填入、簽署連結、送出簽約時的訂單關聯
 *
 * @group order-access
 */

declare( strict_types=1 );

namespace Tests\Integration\Woocommerce;

use Tests\Integration\TestCase;
use J7\PowerContract\Admin\Settings;
use J7\PowerContract\Admin\SettingsDTO;
use J7\PowerContract\Plugin;
use J7\PowerContract\Resources\Contract\Ajax;
use J7\PowerContract\Resources\Contract\Init as Contract;
use J7\PowerContract\Resources\Contract\Utils as ContractUtils;
use J7\PowerContract\Utils\OrderAccess;
use J7\PowerContract\Woocommerce\FrontEnd\Checkout;
use J7\PowerContract\Woocommerce\FrontEnd\MyAccount;

/**
 * Class OrderAccessTest
 */
class OrderAccessTest extends TestCase {

	private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	private const FILLED = [ '王小明', '100台北市測試路1號', '0988777666', '5000.00' ];

	private const EMPTY = [ '', '', '', '' ];

	/**
	 * 初始化依賴
	 */
	protected function configure_dependencies(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		$_GET  = [];
		$_POST = [];
		update_option( Settings::SETTINGS_KEY, [ 'display_order_info' => 'on' ] );
		$this->reset_settings_instance();
	}

	/**
	 * 清理
	 */
	public function tear_down(): void {
		$_GET  = [];
		$_POST = [];
		delete_option( Settings::SETTINGS_KEY );
		$this->reset_settings_instance();
		parent::tear_down();
	}

	// ========== helper ==========

	private function reset_settings_instance(): void {
		$property = ( new \ReflectionClass( SettingsDTO::class ) )->getProperty( 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	private function require_wc(): void {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( '需要 WooCommerce（PCT_TEST_WC=1）' );
		}
	}

	private function create_order( int $customer_id ): \WC_Order {
		$address = [
			'first_name' => '小明',
			'last_name'  => '王',
			'postcode'   => '100',
			'city'       => '台北市',
			'address_1'  => '測試路1號',
		];
		$order   = wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->set_address( $address + [ 'phone' => '0988777666' ], 'billing' );
		$order->set_address( $address, 'shipping' );
		$order->set_total( '5000' );
		$order->save();
		return $order;
	}

	/**
	 * 以目前用戶與網址參數渲染欄位
	 *
	 * @param array<string, mixed> $query 網址參數
	 * @return string[] 姓名、地址、手機、金額
	 */
	private function render( array $query ): array {
		$_GET = $query;
		return array_map(
			static function ( string $name ): string {
				preg_match( '/value="([^"]*)"/', do_shortcode( "[pct_input name=\"{$name}\"]" ), $matches );
				return html_entity_decode( $matches[1] ?? '(沒有 value)' );
			},
			[ 'user_name', 'user_address', 'user_phone', 'contract_amount' ]
		);
	}

	/**
	 * 走公開的 AJAX 端點簽約
	 *
	 * @param array<string, mixed> $post 表單資料
	 * @return array{contract_id: int, redirect_url: string}
	 */
	private function sign( array $post ): array {
		$_POST             = $post + [
			'action'               => 'create_contract',
			'contract_template_id' => $this->create_contract_template(),
			'screenshot'           => self::PNG,
			'signature'            => self::PNG,
			'_redirect'            => 'thankyou',
		];
		$_REQUEST['nonce'] = wp_create_nonce( Plugin::$kebab );

		$contract_id = 0;
		$capture     = static function ( $id ) use ( &$contract_id ): void {
			$contract_id = $id;
		};
		$throw       = static fn() => static function (): void {
			throw new \WPAjaxDieStopException( 'die' );
		};
		add_action( 'power_contract_contract_created', $capture );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $throw );
		ob_start();
		try {
			Ajax::create_contract();
		} catch ( \WPAjaxDieStopException $e ) {
			unset( $e );
		} finally {
			$response = json_decode( (string) ob_get_clean(), true );
			remove_action( 'power_contract_contract_created', $capture );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $throw );
		}
		$this->assertSame( 'sign_success', $response['data']['code'] ?? null, '一律可以簽約' );
		return [
			'contract_id'  => $contract_id,
			'redirect_url' => $response['data']['redirect_url'],
		];
	}

	// ========== 環境 ==========

	/**
	 * @test
	 * @group smoke
	 */
	public function test_訂單儲存方式與測試設定一致(): void {
		$this->require_wc();
		$this->assertSame(
			(bool) getenv( 'PCT_TEST_HPOS' ),
			\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
		);
	}

	// ========== 自動填入 ==========

	/**
	 * @test
	 * @group security
	 */
	public function test_會員訂單只對本人正確key與管理者自動填入(): void {
		$this->require_wc();
		$owner = $this->factory()->user->create();
		$order = $this->create_order( $owner );
		$id    = [ 'order_id' => (string) $order->get_id() ];
		$key   = $order->get_order_key();
		$other = $this->create_order( 0 )->get_order_key();

		$this->assertSame( self::EMPTY, $this->render( $id ), '訪客換編號' );
		$this->assertSame( self::EMPTY, $this->render( $id + [ 'key' => 'wc_order_wrong' ] ), '錯 key' );
		$this->assertSame( self::EMPTY, $this->render( $id + [ 'key' => '' ] ), '空 key' );
		$this->assertSame( self::EMPTY, $this->render( $id + [ 'key' => [ $key ] ] ), '陣列 key' );
		$this->assertSame( self::EMPTY, $this->render( $id + [ 'key' => $other ] ), '別張訂單的 key' );
		$this->assertSame( self::FILLED, $this->render( $id + [ 'key' => $key ] ), '對 key' );

		wp_set_current_user( $owner );
		$this->assertSame( self::FILLED, $this->render( $id ), '本人登入' );
		wp_set_current_user( $this->factory()->user->create() );
		$this->assertSame( self::EMPTY, $this->render( $id ), '別的會員' );
		foreach ( [ 'administrator', 'shop_manager' ] as $role ) {
			wp_set_current_user( $this->factory()->user->create( [ 'role' => $role ] ) );
			$this->assertSame( self::FILLED, $this->render( $id ), $role );
		}
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_訪客訂單只能靠key或管理者(): void {
		$this->require_wc();
		$order = $this->create_order( 0 );
		$id    = [ 'order_id' => (string) $order->get_id() ];
		$this->assertSame( self::EMPTY, $this->render( $id ), '訪客沒有 key' );
		$this->assertSame( self::FILLED, $this->render( $id + [ 'key' => $order->get_order_key() ] ), '訪客對 key' );
		wp_set_current_user( $this->factory()->user->create() );
		$this->assertSame( self::EMPTY, $this->render( $id ), '會員' );
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( self::FILLED, $this->render( $id ), '管理員' );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_沒有權限與訂單不存在的畫面完全相同(): void {
		$this->require_wc();
		$order     = $this->create_order( $this->factory()->user->create() );
		$shortcode = '[pct_input name="user_name"][pct_input name="other" value="固定文字"]';
		$_GET      = [ 'order_id' => (string) $order->get_id() ];
		$denied    = do_shortcode( $shortcode );
		$_GET      = [ 'order_id' => '99999999' ];
		$this->assertSame( do_shortcode( $shortcode ), $denied );
		$_GET = [];
		$this->assertSame( do_shortcode( $shortcode ), $denied );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_自動填入的值會跳脫引號(): void {
		$this->require_wc();
		$order = $this->create_order( 0 );
		$order->set_billing_last_name( '" onfocus="x' );
		$order->save();
		$_GET = [ 'order_id' => (string) $order->get_id(), 'key' => $order->get_order_key() ];
		$this->assertStringNotContainsString( '" onfocus="x', do_shortcode( '[pct_input name="user_name"]' ) );
	}

	// ========== 簽署連結 ==========

	/**
	 * @test
	 * @group happy
	 */
	public function test_結帳後的簽署連結帶有key且可自動填入(): void {
		$this->require_wc();
		$template_id = $this->create_contract_template();
		update_option(
			Settings::SETTINGS_KEY,
			[
				'display_order_info'              => 'on',
				'display_contract_after_checkout' => 'on',
				'chosen_contract_template'        => (string) $template_id,
			]
		);
		$this->reset_settings_instance();
		$order = $this->create_order( 0 );
		wp_parse_str( (string) wp_parse_url( Checkout::redirect_before_thankyou( 'https://example.org/thanks', $order ), PHP_URL_QUERY ), $query );
		$this->assertSame( 'thankyou', $query['redirect'] );
		$this->assertSame( (string) $order->get_id(), $query['order_id'] );
		$this->assertSame( self::FILLED, $this->render( $query ) );
	}

	// ========== 送出簽約 ==========

	/**
	 * @test
	 * @group security
	 */
	public function test_無法確認訂單歸屬時可簽約但不關聯訂單(): void {
		$this->require_wc();
		$order  = $this->create_order( $this->factory()->user->create() );
		$id     = (string) $order->get_id();
		$result = $this->sign( [ '_order_id' => $id, '_order_key' => 'wc_order_wrong' ] );

		$this->assertSame( [], ContractUtils::get_contracts_by_order_id( $order->get_id() ) );
		$this->assertSame( $id, get_post_meta( $result['contract_id'], '_unverified_order_id', true ) );
		$this->assertSame( '', get_post_meta( $result['contract_id'], '_order_key', true ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( 'is_signed' ), '不會把訂單標成已簽約' );
		$this->assertStringNotContainsString( 'wc_order_', $result['redirect_url'] );

		// 訂單不存在時，回應除了編號以外完全相同
		$missing = $this->sign( [ '_order_id' => '99999999' ] );
		$this->assertSame( $result['redirect_url'], str_replace( '99999999', $id, $missing['redirect_url'] ) );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_名稱相近的欄位不能把合約掛到訂單(): void {
		$this->require_wc();
		$order = $this->create_order( $this->factory()->user->create() );
		$this->sign( [ '_ORDER_ID' => (string) $order->get_id() ] );
		$this->sign( [ '_ördér_id' => (string) $order->get_id() ] );
		$this->assertSame( [], ContractUtils::get_contracts_by_order_id( $order->get_id() ) );
		$this->assertSame( [], ContractUtils::get_contracts_by_order_id( $order->get_id(), [ 'fields' => 'ids' ] ) );
		ob_start();
		MyAccount::display_contract_in_myaccount_order( $order->get_id() );
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_本人或正確key簽約會關聯訂單並導回感謝頁(): void {
		$this->require_wc();
		$owner = $this->factory()->user->create();
		$guest = $this->create_order( 0 );
		$mine  = $this->create_order( $owner );

		$by_key = $this->sign( [ '_order_id' => (string) $guest->get_id(), '_order_key' => $guest->get_order_key() ] );
		wp_set_current_user( $owner );
		$by_login = $this->sign( [ '_order_id' => (string) $mine->get_id() ] );

		foreach ( [ [ $guest, $by_key ], [ $mine, $by_login ] ] as [ $order, $result ] ) {
			$this->assertSame( [ $result['contract_id'] ], ContractUtils::get_contracts_by_order_id( $order->get_id(), [ 'fields' => 'ids' ] ) );
			$this->assertSame( 'yes', wc_get_order( $order->get_id() )->get_meta( 'is_signed' ) );
			$this->assertStringContainsString( $order->get_order_key(), $result['redirect_url'] );
			$this->assertSame( '', get_post_meta( $result['contract_id'], '_order_key', true ), 'key 不存進合約' );
		}
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_表單不能覆寫既有合約或指定狀態作者(): void {
		$existing = $this->create_contract( $this->create_contract_template() );
		$id       = $this->sign( [ 'ID' => (string) $existing, 'post_status' => 'approved', 'post_author' => '1' ] )['contract_id'];
		$this->assertNotSame( $existing, $id );
		$this->assert_contract_status( $id, 'pending' );
		$this->assertSame( '0', get_post_field( 'post_author', $id ) );
	}

	// ========== 沒有 WooCommerce ==========

	/**
	 * @test
	 * @group error
	 */
	public function test_沒有WooCommerce時頁面與簽約都正常(): void {
		if ( function_exists( 'wc_get_order' ) ) {
			$this->markTestSkipped( '只在未載入 WooCommerce 時測試' );
		}
		$this->assertNull( OrderAccess::get_order( '1' ) );
		$this->assertSame( self::EMPTY, $this->render( [ 'order_id' => '1', 'key' => 'x' ] ) );
		foreach ( [ 'thankyou', 'checkout' ] as $redirect ) {
			$this->assertSame( '', $this->sign( [ '_order_id' => '1', '_redirect' => $redirect ] )['redirect_url'] );
		}
		$this->assertNotEmpty( get_posts( [ 'post_type' => Contract::POST_TYPE, 'post_status' => 'pending' ] ) );
	}
}
