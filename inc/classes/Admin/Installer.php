<?php
/**
 * Installer
 * 判斷全新安裝或既有網站，決定客人通知信的預設開關
 */

declare(strict_types=1);

namespace J7\PowerContract\Admin;

use J7\PowerContract\Email\CustomerEmail;
use J7\PowerContract\Resources\Contract\Init as Contract;
use J7\PowerContract\Resources\ContractTemplate\Init as ContractTemplate;

if (class_exists('J7\PowerContract\Admin\Installer')) {
	return;
}
/**
 * Class Installer
 *
 * 設定裡沒有開關的 key 就是「關閉」，所以既有網站升級後不需要寫入任何設定就會維持關閉。
 * 只有在外掛「啟用當下」確認是全新安裝，才會把三封信寫成開啟。
 */
final class Installer {

	/** 安裝標記，值為 'new'（全新安裝）或 'existing'（既有網站） */
	const INSTALL_TYPE_KEY = 'power_contract_install_type';

	/**
	 * 外掛啟用時執行
	 *
	 * @return void
	 */
	public static function on_activate(): void {
		if (false !== \get_option(self::INSTALL_TYPE_KEY)) {
			return;
		}

		if (!self::is_new_install()) {
			\update_option(self::INSTALL_TYPE_KEY, 'existing');
			return;
		}

		$settings = [];
		foreach (CustomerEmail::TYPES as $type) {
			$settings[ "customer_email_{$type}_enabled" ] = 'on';
		}
		\update_option(Settings::SETTINGS_KEY, $settings);
		\update_option(self::INSTALL_TYPE_KEY, 'new');
	}

	/**
	 * 外掛已在運作卻沒有標記，代表是從舊版升級上來的，標記成既有網站
	 * 避免之後停用再啟用時被誤判為全新安裝
	 *
	 * @return void
	 */
	public static function maybe_mark_existing(): void {
		if (false === \get_option(self::INSTALL_TYPE_KEY)) {
			\update_option(self::INSTALL_TYPE_KEY, 'existing');
		}
	}

	/**
	 * 從未存過設定，也沒有任何合約或合約模板，才算全新安裝
	 *
	 * @return bool
	 */
	private static function is_new_install(): bool {
		if (false !== \get_option(Settings::SETTINGS_KEY)) {
			return false;
		}

		global $wpdb;
		// 啟用當下 CPT 尚未註冊，直接查資料表
		$post_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s, %s) LIMIT 1",
				Contract::POST_TYPE,
				ContractTemplate::POST_TYPE
			)
		);

		return null === $post_id;
	}
}
