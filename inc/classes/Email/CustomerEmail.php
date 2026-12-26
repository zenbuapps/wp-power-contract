<?php
/**
 * CustomerEmail
 * 簽約完成、審核通過、審核退回時寄信通知客人
 */

declare(strict_types=1);

namespace J7\PowerContract\Email;

use J7\PowerContract\Admin\SettingsDTO;
use J7\PowerContract\Plugin;
use J7\PowerContract\Resources\Contract\Init as Contract;
use J7\PowerContract\Resources\ContractTemplate\Init as ContractTemplate;
use J7\PowerContract\Utils\OrderAccess;

if (class_exists('J7\PowerContract\Email\CustomerEmail')) {
	return;
}
/**
 * Class CustomerEmail
 *
 * 信件只會出現管理者設定的文字、合約模板名稱、編號與狀態，不會放入客人在表單填寫的任何內容。
 */
final class CustomerEmail {
	use \J7\WpUtils\Traits\SingletonTrait;

	const SIGNED   = 'signed';
	const APPROVED = 'approved';
	const REJECTED = 'rejected';
	const TYPES    = [ self::SIGNED, self::APPROVED, self::REJECTED ];

	/** 已寄過簽約完成信的標記 */
	const SIGNED_SENT_META_KEY = '_pct_signed_email_sent';

	/**
	 * Constructor
	 */
	public function __construct() {
		\add_action( 'power_contract_contract_created', [ __CLASS__, 'on_created' ], 20, 1 );
		\add_action( 'power_contract_contract_approved', [ __CLASS__, 'on_status_changed' ], 10, 3 );
		\add_action( 'power_contract_contract_rejected', [ __CLASS__, 'on_status_changed' ], 10, 3 );
	}

	/**
	 * 簽約完成
	 *
	 * @param int|\WP_Error $contract_id 合約 ID
	 * @return void
	 */
	public static function on_created( $contract_id ): void {
		if (!\is_numeric( $contract_id ) || !$contract_id) {
			return;
		}
		// 第四個參數 unique：已經有標記就不會再新增，確保一份合約只寄一次
		if (self::is_enabled( self::SIGNED ) && \add_post_meta( (int) $contract_id, self::SIGNED_SENT_META_KEY, '1', true )) {
			self::send( self::SIGNED, (int) $contract_id );
		}
	}

	/**
	 * 審核通過或退回
	 *
	 * @param string   $new_status 新狀態
	 * @param string   $old_status 舊狀態
	 * @param \WP_Post $post 合約
	 * @return void
	 */
	public static function on_status_changed( $new_status, $old_status, $post ): void {
		// 重複儲存同一狀態不重寄；直接新增（匯入）或從垃圾桶還原不是審核動作，也不寄
		if (\in_array( $old_status, [ $new_status, 'new', 'trash' ], true )) {
			return;
		}
		if (self::is_enabled( $new_status )) {
			self::send( $new_status, $post->ID );
		}
	}

	/**
	 * 是否啟用
	 *
	 * @param string $type 信件類型
	 * @return bool
	 */
	public static function is_enabled( string $type ): bool {
		return (bool) self::get_setting( $type, 'enabled' );
	}

	/**
	 * 取得主旨樣板，沒有設定時使用預設值
	 *
	 * @param string $type 信件類型
	 * @return string
	 */
	public static function get_subject( string $type ): string {
		$subject = self::get_setting( $type, 'subject' );
		return '' !== \trim( $subject ) ? $subject : self::in_site_locale( fn() => self::get_default_subject( $type ) );
	}

	/**
	 * 取得內文樣板，沒有設定時使用預設值
	 *
	 * @param string $type 信件類型
	 * @return string
	 */
	public static function get_body( string $type ): string {
		$body = self::get_setting( $type, 'body' );
		return '' !== \trim( $body ) ? $body : self::in_site_locale( fn() => self::get_default_body( $type ) );
	}

	/**
	 * 寄出信件
	 *
	 * @param string $type 信件類型
	 * @param int    $contract_id 合約 ID
	 * @return void
	 */
	private static function send( string $type, int $contract_id ): void {
		$to = Recipient::get_email( $contract_id );
		if ('' === $to || Contract::POST_TYPE !== \get_post_type( $contract_id )) {
			return;
		}

		$mail = self::in_site_locale( fn() => self::build( $type, $contract_id ) );

		/**
		 * 調整客人通知信，回傳空陣列則不寄
		 *
		 * @param array{subject: string, message: string, headers: string[]} $mail 信件
		 * @param string $type signed | approved | rejected
		 * @param int    $contract_id 合約 ID
		 */
		$mail = \apply_filters( 'power_contract_customer_email', $mail, $type, $contract_id );
		if (empty( $mail['subject'] ) || empty( $mail['message'] )) {
			return;
		}

		\wp_mail( $to, $mail['subject'], $mail['message'], $mail['headers'] ?? [] );
	}

	/**
	 * 組出信件
	 *
	 * @param string $type 信件類型
	 * @param int    $contract_id 合約 ID
	 * @return array{subject: string, message: string, headers: string[]}
	 */
	private static function build( string $type, int $contract_id ): array {
		// 用合約模板的標題，不用合約本身的標題，因為後者包含客人填寫的姓名
		$template      = \get_post( (int) \get_post_meta( $contract_id, 'contract_template_id', true ) );
		$is_template   = $template instanceof \WP_Post && ContractTemplate::POST_TYPE === $template->post_type;
		$contract_name = $is_template ? \wp_strip_all_tags( $template->post_title ) : '';
		$contract_name = '' !== $contract_name ? $contract_name : \__( 'Contract', 'power_contract' );
		$status        = self::get_status_label( $type );

		$placeholders = [
			'{contract_name}' => $contract_name,
			'{contract_id}'   => (string) $contract_id,
			'{status}'        => $status,
			'{site_name}'     => \wp_specialchars_decode( (string) \get_bloginfo( 'name' ), ENT_QUOTES ),
		];

		$subject = \strtr( self::get_subject( $type ), $placeholders );
		$body    = \strtr( \wp_kses_post( self::get_body( $type ) ), \array_map( 'esc_html', $placeholders ) );

		$message = Plugin::safe_get(
			'emails/customer-notification',
			[
				'type'          => $type,
				'subject'       => $subject,
				'body'          => \wpautop( $body ),
				'contract_name' => $contract_name,
				'contract_id'   => $contract_id,
				'status'        => $status,
				'site_name'     => $placeholders['{site_name}'],
				'button'        => self::get_button( $type, $contract_id, $is_template ? $template : null ),
			],
			false
		);

		return [
			'subject' => \sanitize_text_field( $subject ),
			'message' => (string) $message,
			'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
		];
	}

	/**
	 * 信中的按鈕連結
	 * 不提供合約內容或截圖的連結：訂單頁需要登入且只有本人能看；
	 * 重新簽署頁是空白模板，寄給訂單的帳單 email 時帶有訂單 key，以便自動填入與關聯同一張訂單
	 *
	 * @param string        $type 信件類型
	 * @param int           $contract_id 合約 ID
	 * @param \WP_Post|null $template 合約模板
	 * @return array{url: string, label: string}
	 */
	private static function get_button( string $type, int $contract_id, ?\WP_Post $template ): array {
		// 收件人就是訂單的帳單 email 時，才會用到訂單
		$order_id = 'order' === Recipient::get_source( $contract_id ) ? \get_post_meta( $contract_id, '_order_id', true ) : 0;
		$order    = OrderAccess::get_order( $order_id );

		if (self::REJECTED === $type && $template && 'publish' === $template->post_status) {
			return [
				'url'   => $order ? OrderAccess::get_signing_url( $template, $order ) : (string) \get_permalink( $template ),
				'label' => \__( 'Sign again', 'power_contract' ),
			];
		}

		if ($order && $order->get_customer_id()) {
			return [
				'url'   => $order->get_view_order_url(),
				'label' => \__( 'View order', 'power_contract' ),
			];
		}

		return [
			'url'   => \home_url( '/' ),
			'label' => \__( 'Visit website', 'power_contract' ),
		];
	}

	/**
	 * 狀態文字
	 *
	 * @param string $type 信件類型
	 * @return string
	 */
	private static function get_status_label( string $type ): string {
		return match ($type) {
			self::APPROVED => \__( 'Contract approved', 'power_contract' ),
			self::REJECTED => \__( 'Contract not approved', 'power_contract' ),
			default => \__( 'Waiting for review', 'power_contract' ),
		};
	}

	/**
	 * 預設主旨
	 *
	 * @param string $type 信件類型
	 * @return string
	 */
	private static function get_default_subject( string $type ): string {
		return match ($type) {
			self::APPROVED => \__( '[{site_name}] Your contract "{contract_name}" has been approved', 'power_contract' ),
			self::REJECTED => \__( '[{site_name}] Your contract "{contract_name}" was not approved', 'power_contract' ),
			default => \__( '[{site_name}] We have received your contract "{contract_name}"', 'power_contract' ),
		};
	}

	/**
	 * 預設內文
	 *
	 * @param string $type 信件類型
	 * @return string
	 */
	private static function get_default_body( string $type ): string {
		return match ($type) {
			self::APPROVED => \__( "Hello,\n\nYour contract \"{contract_name}\" has been reviewed and approved. No further action is needed.", 'power_contract' ),
			self::REJECTED => \__( "Hello,\n\nYour contract \"{contract_name}\" was reviewed but could not be approved.\n\nNext step: please check your details and sign the contract again with the button below. If you have any questions, please contact us.", 'power_contract' ),
			default => \__( "Hello,\n\nWe have received your signed contract \"{contract_name}\". It is now waiting for review, and we will email you once the review is complete.", 'power_contract' ),
		};
	}

	/**
	 * 讀取設定值
	 *
	 * @param string $type 信件類型
	 * @param string $field enabled | subject | body
	 * @return string
	 */
	private static function get_setting( string $type, string $field ): string {
		$value = SettingsDTO::instance()->{"customer_email_{$type}_{$field}"} ?? '';
		return \is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 用網站語言執行，避免管理者的個人語言影響客人收到的信
	 *
	 * @template T
	 * @param callable(): T $callback 要執行的內容
	 * @return T
	 */
	private static function in_site_locale( callable $callback ): mixed {
		$switched = \switch_to_locale( \get_locale() );
		try {
			return $callback();
		} finally {
			if ($switched) {
				\restore_previous_locale();
			}
		}
	}
}
