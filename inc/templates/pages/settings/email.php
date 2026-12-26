<?php
/**
 * Settings Email Tab
 */

use J7\PowerContract\Admin\Settings;
use J7\PowerContract\Admin\SettingsDTO;
use J7\PowerContract\Email\CustomerEmail;
use J7\PowerContract\Plugin;


$settings_key = Settings::SETTINGS_KEY;
$settings_dto = SettingsDTO::instance();

$emails = $settings_dto->emails;

Plugin::safe_get(
	'typography/title',
	[
		'value' => __('The email recipients to be notified for contract review.', 'power_contract'),
	]
);



echo '<div class="pct-emails">';
foreach ($emails as $index => $email) {
	printf(
	/*html*/'
	<div data-index="%1$s" class="pct-email-row mb-4 flex items-center gap-x-4">
		<sl-input name="%2$s" value="%3$s" placeholder="ex: test@gmail.com" size="small" class="w-[20rem]"></sl-input>
		<sl-icon name="dash-circle" class="cursor-pointer"></sl-icon>
		<sl-icon name="plus-circle" class="cursor-pointer"></sl-icon>
	</div>
	',
	$index,
	SettingsDTO::get_field_name('emails]['), // 為了拚出 power_contract_settings[emails][] 這種格式
	$email,
	);
}
echo '</div>';

echo '<sl-divider class="my-8"></sl-divider>';

Plugin::safe_get(
	'typography/title',
	[
		'value'  => __('Notification emails to customers', 'power_contract'),
		'styles' => [ 'margin-bottom' => '1rem' ],
	]
);

printf(
/*html*/'
<div class="max-w-[48rem] mb-6 text-sm text-gray-600">
	<p>%1$s</p>
	<p>%2$s</p>
</div>
',
esc_html__('The recipient is chosen in this order: the billing email of the order, the email of the logged-in account, then the "user_email" field in the contract template. If none is found, no email is sent.', 'power_contract'),
esc_html__('Available placeholders:', 'power_contract') . ' <code>{contract_name}</code> <code>{contract_id}</code> <code>{status}</code> <code>{site_name}</code>',
);

$customer_emails = [
	CustomerEmail::SIGNED   => __('When the contract is signed', 'power_contract'),
	CustomerEmail::APPROVED => __('When the contract is approved', 'power_contract'),
	CustomerEmail::REJECTED => __('When the contract is rejected', 'power_contract'),
];

foreach ($customer_emails as $customer_email_type => $customer_email_label) {
	printf(
	/*html*/'
	<div class="max-w-[48rem] mb-6 p-4 bg-white rounded-lg border border-solid border-gray-200">
		<sl-checkbox %1$s name="%2$s">%3$s</sl-checkbox>
		<sl-input label="%4$s" name="%5$s" value="%6$s" class="mt-4"></sl-input>
		<sl-textarea label="%7$s" name="%8$s" value="%9$s" class="mt-4" rows="6" resize="auto" help-text="%10$s"></sl-textarea>
	</div>
	',
	CustomerEmail::is_enabled($customer_email_type) ? 'checked' : '',
	esc_attr(SettingsDTO::get_field_name("customer_email_{$customer_email_type}_enabled")),
	esc_html($customer_email_label),
	esc_attr__('Email subject', 'power_contract'),
	esc_attr(SettingsDTO::get_field_name("customer_email_{$customer_email_type}_subject")),
	esc_attr(CustomerEmail::get_subject($customer_email_type)),
	esc_attr__('Email content', 'power_contract'),
	esc_attr(SettingsDTO::get_field_name("customer_email_{$customer_email_type}_body")),
	esc_attr(CustomerEmail::get_body($customer_email_type)),
	esc_attr__('Leave the subject or content blank to use the default text.', 'power_contract'),
	);
}

?>

<script>
(function($) {

	// 移除
	$('.pct-emails').on('click', 'sl-icon[name="dash-circle"]', function(e) {
		e.stopPropagation();
		if (1 === $('.pct-email-row').length) {
			return;
		}
		const index = $(this).closest('.pct-email-row').data('index');
		$(this).closest('.pct-email-row').remove();
		reOrder();
	});

	$('.pct-emails').on('click', 'sl-icon[name="plus-circle"]', function(e) {
		e.stopPropagation();
		const index = $(this).closest('.pct-email-row').data('index');

		// 複製當前的 pct-email-row
		const $newRow = $(this).closest('.pct-email-row').clone();

		// 插入在當前 row 的後面
		$(this).closest('.pct-email-row').after($newRow);

		reOrder();
	});

	function reOrder() {
		$('.pct-email-row').each(function(index) {
			$(this).attr('data-index', index);
		});
	}

})(jQuery)


</script>
