<?php
/**
 * 客人通知信整合測試
 * 簽約完成、審核通過、審核退回
 *
 * @group email
 */

declare( strict_types=1 );

namespace Tests\Integration\Email;

use Tests\Integration\TestCase;
use J7\PowerContract\Admin\Installer;
use J7\PowerContract\Admin\Settings;
use J7\PowerContract\Admin\SettingsDTO;
use J7\PowerContract\Email\Recipient;
use J7\PowerContract\Plugin;
use J7\PowerContract\Resources\Contract\Ajax;
use J7\PowerContract\Resources\Contract\Init as Contract;

/**
 * Class CustomerEmailTest
 */
class CustomerEmailTest extends TestCase {

	private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/**
	 * 攔截到的信件，不會真的寄出
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = [];

	/**
	 * 初始化依賴
	 */
	protected function configure_dependencies(): void {
		$this->mails = [];
		// 測試環境啟動時 init 已寫入安裝標記，清掉才能測到真正的判斷
		delete_option( Installer::INSTALL_TYPE_KEY );
		add_filter( 'pre_wp_mail', [ $this, 'catch_mail' ], 1, 2 );
		$_POST                  = [];
		$_SERVER['REMOTE_ADDR'] = '203.0.113.1';
		$this->set_settings( self::all_enabled() );
	}

	/**
	 * 清理
	 */
	public function tear_down(): void {
		$_POST = [];
		unset( $_GET['post_id'] );
		delete_option( Installer::INSTALL_TYPE_KEY );
		$this->reset_settings_instance();
		parent::tear_down();
	}

	/**
	 * @param mixed                $result 預設值
	 * @param array<string, mixed> $atts 信件
	 */
	public function catch_mail( $result, array $atts ): bool {
		$this->mails[] = $atts;
		return true;
	}

	// ========== helper ==========

	/** @return array<string, string> */
	private static function all_enabled(): array {
		return [
			'customer_email_signed_enabled'   => 'on',
			'customer_email_approved_enabled' => 'on',
			'customer_email_rejected_enabled' => 'on',
		];
	}

	/** @param array<string, mixed>|null $settings 設定 */
	private function set_settings( ?array $settings ): void {
		null === $settings ? delete_option( Settings::SETTINGS_KEY ) : update_option( Settings::SETTINGS_KEY, $settings );
		$this->reset_settings_instance();
	}

	private function reset_settings_instance(): void {
		$property = ( new \ReflectionClass( SettingsDTO::class ) )->getProperty( 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	/** 含有 email 欄位的合約模板 */
	private function create_email_template(): int {
		return $this->create_contract_template(
			[
				'post_title'   => '租賃合約',
				'post_content' => '[pct_input name="user_name"][pct_input name="user_email" type="email"][pct_signature]',
			]
		);
	}

	/**
	 * 走真正的公開 AJAX 端點簽約
	 *
	 * @param array<string, mixed> $post 表單資料
	 * @return array{contract_id: int, response: array<string, mixed>}
	 */
	private function sign( array $post ): array {
		$_POST = array_merge(
			[
				'action'     => 'create_contract',
				'screenshot' => self::PNG,
				'signature'  => self::PNG,
				'user_name'  => '王小明',
			],
			$post
		);
		$_REQUEST['nonce'] = wp_create_nonce( Plugin::$kebab );

		$before = $this->contract_ids();
		$throw  = static fn() => static function (): void {
			throw new \WPAjaxDieStopException( 'die' );
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $throw );
		ob_start();
		try {
			Ajax::create_contract();
		} catch ( \WPAjaxDieStopException $e ) {
			unset( $e );
		} finally {
			$output = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $throw );
		}

		$new = array_values( array_diff( $this->contract_ids(), $before ) );
		return [
			'contract_id' => $new[0] ?? 0,
			'response'    => (array) json_decode( $output, true ),
		];
	}

	/** @return int[] */
	private function contract_ids(): array {
		return get_posts(
			[
				'post_type'   => Contract::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			]
		);
	}

	/**
	 * 只取寄給客人的信（排除既有的管理員通知信）
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function customer_mails(): array {
		return array_values( array_filter( $this->mails, static fn( $mail ) => ! is_array( $mail['to'] ) ) );
	}

	private function set_status( int $contract_id, string $status ): void {
		wp_update_post(
			[
				'ID'          => $contract_id,
				'post_status' => $status,
			]
		);
	}

	private function require_wc(): void {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( '需要 WooCommerce（PCT_TEST_WC=1）' );
		}
	}

	// ========== 三個時機 ==========

	/**
	 * @test
	 * @group happy
	 */
	public function test_三個時機各寄一封且重複儲存不重寄(): void {
		$id = $this->sign( [
			'contract_template_id' => $this->create_email_template(),
			'user_email'           => 'wang@example.com',
		] )['contract_id'];
		$this->assertCount( 1, $this->customer_mails(), '簽約完成寄一封' );
		do_action( 'power_contract_contract_created', $id, [] );
		$this->assertCount( 1, $this->customer_mails(), '重複觸發 hook 不重寄' );

		$this->set_status( $id, 'approved' );
		$this->set_status( $id, 'approved' );
		wp_update_post( [ 'ID' => $id, 'post_title' => '改標題' ] );
		$this->assertCount( 2, $this->customer_mails(), '審核通過寄一封' );

		$this->set_status( $id, 'rejected' );
		$this->set_status( $id, 'rejected' );
		$mails = $this->customer_mails();
		$this->assertCount( 3, $mails, '審核退回寄一封' );

		$this->assertSame( [ 'wang@example.com' ], array_values( array_unique( array_column( $mails, 'to' ) ) ) );
		$this->assertStringContainsString( 'received your contract', $mails[0]['subject'] );
		$this->assertStringContainsString( 'has been approved', $mails[1]['subject'] );
		$this->assertStringContainsString( 'was not approved', $mails[2]['subject'] );
		$this->assertStringContainsString( 'Next step', $mails[2]['message'] );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_批次審核每份合約各寄一封(): void {
		$template_id = $this->create_email_template();
		$ids         = [];
		foreach ( [ 'a@example.com', 'b@example.com' ] as $email ) {
			$ids[] = $this->sign( [ 'contract_template_id' => $template_id, 'user_email' => $email ] )['contract_id'];
		}
		$this->mails = [];

		Contract::instance()->handle_bulk_actions( '', 'change-to-approved', $ids );
		Contract::instance()->handle_bulk_actions( '', 'change-to-approved', $ids );
		$this->assertSame( [ 'a@example.com', 'b@example.com' ], array_column( $this->customer_mails(), 'to' ) );

		Contract::instance()->handle_bulk_actions( '', 'change-to-rejected', $ids );
		$this->assertCount( 4, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_匯入與垃圾桶還原不寄信(): void {
		$user_id = $this->factory()->user->create();
		$id      = $this->create_contract( $this->create_contract_template(), [ 'post_status' => 'approved', 'post_author' => $user_id ] );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		wp_trash_post( $id );
		wp_untrash_post( $id );
		$this->assert_contract_status( $id, 'approved' );
		$this->assertCount( 0, $this->mails );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_每封信可分別開關(): void {
		$this->set_settings( [ 'customer_email_rejected_enabled' => 'on' ] );
		$id = $this->sign( [
			'contract_template_id' => $this->create_email_template(),
			'user_email'           => 'wang@example.com',
		] )['contract_id'];
		$this->set_status( $id, 'approved' );
		$this->assertCount( 0, $this->customer_mails() );
		$this->set_status( $id, 'rejected' );
		$this->assertCount( 1, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_可自訂主旨與內文並替換變數(): void {
		$this->set_settings(
			self::all_enabled() + [
				'customer_email_signed_subject' => '{contract_name} #{contract_id}',
				'customer_email_signed_body'    => "第一段 <strong>{status}</strong>\n\n<script>alert(1)</script>",
			]
		);
		$id   = $this->sign( [
			'contract_template_id' => $this->create_email_template(),
			'user_email'           => 'wang@example.com',
		] )['contract_id'];
		$mail = $this->customer_mails()[0];
		$this->assertSame( "租賃合約 #{$id}", $mail['subject'] );
		$this->assertStringContainsString( '<strong>Waiting for review</strong>', $mail['message'] );
		$this->assertStringNotContainsString( '<script', $mail['message'] );
	}

	// ========== 安全 ==========

	/**
	 * @test
	 * @group security
	 */
	public function test_信件不含使用者輸入與敏感資料(): void {
		$id   = $this->sign( [
			'contract_template_id' => $this->create_email_template(),
			'user_email'           => 'wang@example.com',
			'user_name'            => 'EVIL-NAME https://spam.example',
			'user_identity'        => 'A123456789',
			'user_phone'           => '0912345678',
			'post_title'           => 'EVIL-TITLE',
		] )['contract_id'];
		$this->set_status( $id, 'approved' );
		$this->set_status( $id, 'rejected' );

		$screenshot_url = get_post_meta( $id, 'screenshot_url', true );
		$this->assertNotEmpty( $screenshot_url );
		$this->assertCount( 3, $this->customer_mails() );
		foreach ( $this->customer_mails() as $mail ) {
			$content = $mail['subject'] . $mail['message'];
			foreach ( [ 'EVIL', 'spam.example', 'A123456789', '0912345678', 'data:image', $screenshot_url, 'wp-admin' ] as $forbidden ) {
				$this->assertStringNotContainsString( $forbidden, $content );
			}
			$this->assertSame( [], $mail['attachments'] );
		}
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_同一信箱超過上限後不再寄信但合約照常建立(): void {
		$template_id = $this->create_email_template();
		for ( $i = 0; $i < 8; $i++ ) {
			$result = $this->sign( [
				'contract_template_id' => $template_id,
				// 大小寫與 +tag 不能繞過上限
				'user_email'           => $i % 2 ? "Victim+{$i}@example.com" : 'victim@example.com',
			] );
			$this->assertSame( 'sign_success', $result['response']['data']['code'] );
		}
		$this->assertCount( 5, $this->customer_mails() );

		// 被擋下的合約，之後批次退回也不會再寄
		$this->mails = [];
		$this->assertSame( 'throttled', get_post_meta( $result['contract_id'], Recipient::META_KEY, true ) );
		$this->set_status( $result['contract_id'], 'rejected' );
		$this->assertCount( 0, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_同一IP對不同信箱大量簽約會被限制且無法偽造標頭繞過(): void {
		$template_id = $this->create_email_template();
		for ( $i = 0; $i < 23; $i++ ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = "198.51.100.{$i}";
			$this->sign( [ 'contract_template_id' => $template_id, 'user_email' => "u{$i}@example.com" ] );
		}
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		$this->assertCount( 20, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_全站表單來源有總量上限(): void {
		add_filter(
			'power_contract_customer_email_rate_limits',
			static function ( array $limits ): array {
				$limits['site']['limit'] = 3;
				return $limits;
			}
		);
		$template_id = $this->create_email_template();
		for ( $i = 0; $i < 5; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = "203.0.113.{$i}";
			$this->sign( [ 'contract_template_id' => $template_id, 'user_email' => "u{$i}@example.com" ] );
		}
		$this->assertCount( 3, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group security
	 * @dataProvider provide_unusable_emails
	 * @param mixed $email 表單 email
	 */
	public function test_無效或缺少email時不寄也不出錯( $email ): void {
		$result = $this->sign( [ 'contract_template_id' => $this->create_email_template(), 'user_email' => $email ] );
		$this->assertSame( 'sign_success', $result['response']['data']['code'] );
		$this->set_status( $result['contract_id'], 'approved' );
		$this->assertCount( 0, $this->customer_mails() );
	}

	/** @return array<string, array<mixed>> */
	public function provide_unusable_emails(): array {
		return [
			'空白'   => [ '' ],
			'多個信箱' => [ 'a@example.com,b@example.com' ],
			'標頭注入' => [ "a@example.com\r\nBcc: b@example.com" ],
			'陣列'   => [ [ 'a@example.com' ] ],
		];
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_模板沒有email欄位時不接受表單自行帶入(): void {
		$this->sign( [ 'contract_template_id' => $this->create_contract_template(), 'user_email' => 'victim@example.com' ] );
		// 非合約模板的文章
		$this->sign( [ 'contract_template_id' => $this->factory()->post->create(), 'user_email' => 'victim@example.com' ] );
		$this->assertCount( 0, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_公開表單不能指定狀態作者文章ID或收件來源(): void {
		$victim_id   = $this->factory()->user->create( [ 'user_email' => 'victim@example.com' ] );
		$template_id = $this->create_email_template();
		$existing_id = $this->create_contract( $template_id );

		$id = $this->sign( [
			'contract_template_id' => $template_id,
			'ID'                   => (string) $existing_id,
			'post_status'          => 'approved',
			'post_type'            => 'post',
			'post_author'          => (string) $victim_id,
			Recipient::META_KEY    => "account:{$victim_id}",
		] )['contract_id'];

		$this->assertGreaterThan( $existing_id, $id, '建立新的合約而不是覆寫' );
		$this->assert_contract_status( $id, 'pending' );
		$this->assertSame( '0', get_post_field( 'post_author', $id ) );
		$this->assertSame( 'none', get_post_meta( $id, Recipient::META_KEY, true ) );
		$this->assertCount( 0, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_一般會員不能審核合約(): void {
		$user_id = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		$id      = $this->create_contract( $this->create_contract_template(), [ 'post_author' => $user_id ] );
		wp_set_current_user( $user_id );
		$_GET['post_id'] = (string) $id;
		try {
			Contract::handle_approve_contract();
			$this->fail( '應該被拒絕' );
		} catch ( \WPDieException $e ) {
			$this->assert_contract_status( $id, 'pending' );
			$this->assertCount( 0, $this->mails );
		}
	}

	// ========== 收件人 ==========

	/**
	 * @test
	 * @group happy
	 */
	public function test_登入帳號優先於表單欄位(): void {
		wp_set_current_user( $this->factory()->user->create( [ 'user_email' => 'member@example.com' ] ) );
		$this->sign( [ 'contract_template_id' => $this->create_email_template(), 'user_email' => 'typed@example.com' ] );
		$this->assertSame( [ 'member@example.com' ], array_column( $this->customer_mails(), 'to' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_升級前簽的合約以作者email通知(): void {
		$user_id = $this->factory()->user->create( [ 'user_email' => 'old@example.com' ] );
		$id      = $this->create_contract( $this->create_contract_template(), [ 'post_author' => $user_id ] );
		$this->mails = [];
		$this->set_status( $id, 'approved' );
		$this->assertSame( [ 'old@example.com' ], array_column( $this->customer_mails(), 'to' ) );
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_沒有WooCommerce時帶訂單參數也不出錯(): void {
		if ( function_exists( 'wc_get_order' ) ) {
			$this->markTestSkipped( '只在未載入 WooCommerce 時測試' );
		}
		foreach ( [ 'checkout', 'thankyou' ] as $redirect ) {
			$result = $this->sign( [
				'contract_template_id' => $this->create_email_template(),
				'user_email'           => 'wang@example.com',
				'_order_id'            => '1',
				'_redirect'            => $redirect,
			] );
			$this->assertSame( 'sign_success', $result['response']['data']['code'] );
			$this->assertSame( '', $result['response']['data']['redirect_url'] );
		}
		$this->assertCount( 2, $this->customer_mails() );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_帶正確訂單key時寄到訂單帳單email且key不留存(): void {
		$this->require_wc();
		$order = wc_create_order();
		$order->set_billing_email( 'billing@example.com' );
		$order->save();
		$result = $this->sign( [
			'contract_template_id' => $this->create_email_template(),
			'user_email'           => 'typed@example.com',
			'_order_id'            => (string) $order->get_id(),
			'_order_key'           => $order->get_order_key(),
			'_redirect'            => 'thankyou',
		] );
		$this->assertStringContainsString( $order->get_order_key(), $result['response']['data']['redirect_url'] );
		$this->assertSame( [ 'billing@example.com' ], array_column( $this->customer_mails(), 'to' ) );
		$this->assertSame( '', get_post_meta( $result['contract_id'], '_order_key', true ) );
		$this->assertStringNotContainsString( 'billing@example.com', (string) wp_json_encode( $result['response'] ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_訂單的登入客人寄到帳單email並附訂單頁連結(): void {
		$this->require_wc();
		$user_id = $this->factory()->user->create( [ 'user_email' => 'member@example.com' ] );
		$order   = wc_create_order( [ 'customer_id' => $user_id ] );
		$order->set_billing_email( 'billing@example.com' );
		$order->save();
		wp_set_current_user( $user_id );
		$this->sign( [ 'contract_template_id' => $this->create_email_template(), '_order_id' => (string) $order->get_id() ] );
		$mail = $this->customer_mails()[0];
		$this->assertSame( 'billing@example.com', $mail['to'] );
		$this->assertStringContainsString( esc_url( $order->get_view_order_url() ), $mail['message'] );
		$this->assertStringNotContainsString( $order->get_order_key(), $mail['message'] );

		// 退回信的重新簽署連結帶有訂單 key，重簽後仍會關聯同一張訂單
		$this->set_status( $this->contract_ids()[0], 'rejected' );
		$rejected = $this->customer_mails()[1]['message'];
		$this->assertStringContainsString( 'order_id=' . $order->get_id(), $rejected );
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $rejected );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_猜別人的訂單編號不會寄信給訂單主人(): void {
		$this->require_wc();
		$order = wc_create_order();
		$order->set_billing_email( 'victim@example.com' );
		$order->save();
		$result = $this->sign( [
			'contract_template_id' => $this->create_contract_template(),
			'_order_id'            => (string) $order->get_id(),
			'_order_key'           => 'wc_order_wrong',
			'_redirect'            => 'thankyou',
		] );
		$this->assertStringNotContainsString( $order->get_order_key(), (string) wp_json_encode( $result['response'] ), '不洩漏訂單 key' );
		$this->assertStringContainsString( 'is_signed=yes', $result['response']['data']['redirect_url'] );
		$this->set_status( $result['contract_id'], 'rejected' );
		$this->assertCount( 0, $this->customer_mails() );
	}

	// ========== 安裝與升級 ==========

	/**
	 * @test
	 * @group happy
	 */
	public function test_全新安裝啟用後三封預設開啟(): void {
		$this->set_settings( null );
		Installer::on_activate();
		$this->assertSame( self::all_enabled(), get_option( Settings::SETTINGS_KEY ) );
		$this->assertSame( 'new', get_option( Installer::INSTALL_TYPE_KEY ) );

		// 店家關閉後，停用再啟用不會被打開
		update_option( Settings::SETTINGS_KEY, [] );
		Installer::on_activate();
		$this->assertSame( [], get_option( Settings::SETTINGS_KEY ) );
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provide_existing_sites
	 * @param string $scenario 情境
	 */
	public function test_既有網站升級後三封預設關閉( string $scenario ): void {
		$old_settings = 'has_settings' === $scenario ? [ 'emails' => [ 'boss@example.com' ] ] : null;
		$this->set_settings( $old_settings );
		if ( 'has_contract' === $scenario ) {
			$this->create_contract( 0 );
		}
		if ( 'running' === $scenario ) {
			// 從未存過設定也沒有合約，但外掛已在運作：升級後第一次載入
			Installer::maybe_mark_existing();
		}
		Installer::on_activate();
		$this->reset_settings_instance();
		$this->assertSame( $old_settings ?? false, get_option( Settings::SETTINGS_KEY ), '不改動既有設定' );

		$user_id     = $this->factory()->user->create();
		$this->mails = [];
		wp_set_current_user( $user_id );
		$id = $this->sign( [ 'contract_template_id' => $this->create_email_template() ] )['contract_id'];
		$this->set_status( $id, 'approved' );
		$this->set_status( $id, 'rejected' );
		$this->assertCount( 0, $this->customer_mails() );
		$this->assertCount( 1, $this->mails, '既有的管理員通知信不受影響' );
	}

	/** @return array<string, array<string>> */
	public function provide_existing_sites(): array {
		return [
			'存過設定'      => [ 'has_settings' ],
			'只有合約'      => [ 'has_contract' ],
			'已啟用但沒有資料' => [ 'running' ],
		];
	}
}
