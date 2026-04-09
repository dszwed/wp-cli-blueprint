<?php

if (!defined('WP_CLI') || !WP_CLI) {
	return;
}

require_once __DIR__ . '/commands/Install.php';
require_once __DIR__ . '/commands/BlueprintCommand.php';

WP_CLI::add_command(
	'blueprint',
	Blueprint_Command::class,
	[
		'when' => 'before_wp_load',
	]
);
