<?php

/**
 * @package "PDF" Addon for Elkarte
 * @author Spuds
 * @copyright (c) 2011-2025 Spuds
 * @license BSD http://opensource.org/licenses/BSD-3-Clause
 *
 * @version 2.0.0
 *
 */

use ElkArte\User;

/**
 * integrate_display_buttons hook, called from \Controller\Display.php
 *
 * - Used to add additional buttons to topic views
 */
function idb_elk2pdf()
{
	global $context, $txt;

	$txt['pdf'] = 'Save as PDF';

	// Replace the print action button with PDF
	if (isset($context['normal_buttons']['print']) && !User::$info->is_guest)
	{
		$context['normal_buttons']['print'] = [
			'test' => 'can_print',
			'text' => 'pdf',
			'lang' => true,
			'custom' => 'rel="nofollow"',
			'class' => 'new_win',
			'url' => getUrl('action', ['action' => 'pdf', 'topic' => $context['current_topic'] . '.0']),
			'submenu' => true
		];
	}
}
