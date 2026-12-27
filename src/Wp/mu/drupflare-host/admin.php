<?php

function drupflare_admin_register(): void
{
	add_menu_page(
		'Drupflare',
		'Drupflare',
		'manage_options',
		'drupflare-code',
		'drupflare_admin_code',
		'dashicons-cloud',
		81,
	);
	add_submenu_page(
		'drupflare-code',
		'Code',
		'Code',
		'manage_options',
		'drupflare-code',
		'drupflare_admin_code',
	);
	add_submenu_page(
		'drupflare-code',
		'Packages',
		'Packages',
		'manage_options',
		'drupflare-packages',
		'drupflare_admin_packages',
	);
	add_submenu_page(
		'drupflare-code',
		'Mail',
		'Mail',
		'manage_options',
		'drupflare-mail',
		'drupflare_admin_mail',
	);
}

function drupflare_admin_code(): void
{
	drupflare_admin_screen('Code', 'code', 'drupflare-code');
}

function drupflare_admin_packages(): void
{
	drupflare_admin_screen('Packages', 'packages', 'drupflare-packages', [
		'data-cfw-cms' => 'wordpress',
	]);
}

function drupflare_admin_mail(): void
{
	drupflare_admin_screen('Mail', 'mail', 'drupflare-mail');
}

/**
 * @param array<string, string> $extra
 */
function drupflare_admin_screen(string $title, string $panel, string $page, array $extra = []): void
{
	drupflare_admin_enqueue_panel();
	$attributes = $extra + [
		'data-cfw-panel' => $panel,
		'data-cfw-next' => wp_make_link_relative(admin_url('admin.php?page=' . $page)),
		'data-cfw-button' => 'button',
		'data-cfw-primary' => 'button button-primary',
		'data-cfw-danger' => 'button button-link-delete',
		'data-cfw-table' => 'wp-list-table widefat striped',
	];
	$html = '';
	foreach ($attributes as $name => $value) {
		$html .= ' ' . $name . '="' . esc_attr($value) . '"';
	}
	echo '<div class="wrap"><h1>' . esc_html($title) . '</h1><div' . $html . '></div></div>';
}

// the script draws into the mount points on load, so it prints in the footer, after them
function drupflare_admin_enqueue_panel(string $path = __DIR__ . '/owner-panel.js'): void
{
	if (!is_file($path)) {
		return;
	}
	wp_register_script('drupflare-owner-panel', '', [], null, true);
	wp_enqueue_script('drupflare-owner-panel');
	wp_add_inline_script('drupflare-owner-panel', (string) file_get_contents($path));
}
