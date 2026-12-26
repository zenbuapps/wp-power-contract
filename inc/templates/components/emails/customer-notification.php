<?php
/**
 * 寄給客人的合約通知信
 * 郵件軟體大多不支援外部 CSS，所以使用 table 與 inline style
 */

/**
 * @var array{type: string, subject: string, body: string, contract_name: string, contract_id: int, status: string, site_name: string, button: array{url: string, label: string}} $args
 */

$status_color = match ( $args['type'] ) {
	'approved' => [ '#dcfce7', '#166534' ],
	'rejected' => [ '#fee2e2', '#991b1b' ],
	default    => [ '#fef3c7', '#92400e' ],
};

$rows = [
	__( 'Contract Name', 'power_contract' )   => esc_html( $args['contract_name'] ),
	__( 'Contract Number', 'power_contract' ) => '#' . (int) $args['contract_id'],
	__( 'Status', 'power_contract' )          => sprintf(
		'<span style="display:inline-block;padding:2px 10px;border-radius:999px;background:%1$s;color:%2$s;font-size:13px;">%3$s</span>',
		$status_color[0],
		$status_color[1],
		esc_html( $args['status'] )
	),
];
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $args['subject'] ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f1f5f9;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;">
		<tr>
			<td align="center" style="padding:32px 16px;">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;border-top:4px solid #0284c7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang TC','Microsoft JhengHei',sans-serif;color:#333333;">
					<tr>
						<td style="padding:28px 28px 0;font-size:14px;color:#64748b;"><?php echo esc_html( $args['site_name'] ); ?></td>
					</tr>
					<tr>
						<td style="padding:12px 28px 4px;font-size:16px;line-height:1.75;"><?php echo $args['body']; // 已經過 wp_kses_post ?></td>
					</tr>
					<tr>
						<td style="padding:4px 28px 20px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8fafc;border-radius:8px;font-size:14px;line-height:1.6;">
								<?php foreach ( $rows as $label => $value ) : ?>
								<tr>
									<td width="30%" style="padding:10px 16px;color:#64748b;vertical-align:top;"><?php echo esc_html( $label ); ?></td>
									<td style="padding:10px 16px;vertical-align:top;word-break:break-word;"><?php echo $value; // 上方已 escape ?></td>
								</tr>
								<?php endforeach; ?>
							</table>
						</td>
					</tr>
					<tr>
						<td style="padding:0 28px 32px;">
							<a href="<?php echo esc_url( $args['button']['url'] ); ?>" style="display:inline-block;padding:12px 24px;border-radius:8px;background:#0284c7;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;"><?php echo esc_html( $args['button']['label'] ); ?></a>
						</td>
					</tr>
				</table>
				<p style="max-width:560px;margin:16px auto 0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang TC','Microsoft JhengHei',sans-serif;font-size:12px;line-height:1.6;color:#64748b;"><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'This is an automatic notification from %s.', 'power_contract' ), $args['site_name'] ) ); ?></p>
			</td>
		</tr>
	</table>
</body>
</html>
