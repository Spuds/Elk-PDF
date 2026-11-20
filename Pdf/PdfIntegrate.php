<?php

/**
 * @package "PDF" Addon for Elkarte
 * @author Spuds
 * @copyright (c) 2011-2026 Spuds
 * @license BSD http://opensource.org/licenses/BSD-3-Clause
 *
 * @version 2.0.0
 *
 */

use ElkArte\User;

/**
 * integrate_display_buttons hook, called from \Controller\Display.php.
 *
 * - Replaces the print topic button with PDF.
 * - Adds the icon CSS for per-message PDF buttons.
 */
function idb_elk2pdf_display_buttons()
{
	global $context, $txt;

	static $applied = false;

	if ($applied || !isset($context['normal_buttons']['print']) || User::$info->is_guest)
	{
		return;
	}

	$applied = true;
	$txt['pdf'] = 'Create PDF';

	// Replace the print action button with PDF
	$context['normal_buttons']['print'] = [
		'test' => 'can_print',
		'text' => 'pdf',
		'lang' => true,
		'custom' => 'rel="nofollow"',
		'class' => 'new_win',
		'url' => getUrl('action', ['action' => 'pdf', 'topic' => $context['current_topic'] . '.0']),
		'submenu' => true,
	];

	// Add icon for the PDF_message drop button.
	theme()->css->addCSSRules("
		.i-pdf::before {	
			content: url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' xml:space='preserve' viewBox='0 0 256 256'%3E%3Cg style='stroke:none;stroke-width:0;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:none;fill-rule:nonzero;opacity:1'%3E%3Cpath d='M78.806 62.716v-42.22a4.52 4.52 0 0 0-1.332-3.216L61.526 1.332A4.52 4.52 0 0 0 58.31 0H15.742a4.553 4.553 0 0 0-4.548 4.548v58.168c22.92 2.66 45.471 2.754 67.612 0' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23dcdfe1;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3Cpath d='M11.194 62.716v22.736A4.553 4.553 0 0 0 15.742 90h58.517a4.553 4.553 0 0 0 4.548-4.548V62.716z' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23ea5440;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3Cpath d='m60.27 18.41 18.54 18.47-.08-17.15z' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23c4cbd2;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3Cpath d='M77.474 17.28 61.526 1.332A4.5 4.5 0 0 0 59.073.074v15.382a4.28 4.28 0 0 0 4.277 4.277h15.382a4.5 4.5 0 0 0-1.258-2.453' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23abb2b8;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3Cpath d='M33.092 68.321h-4.374c-.69 0-1.25.56-1.25 1.25v13.632a1.25 1.25 0 0 0 2.5 0v-4.291h3.124a4.093 4.093 0 0 0 4.088-4.088v-2.415a4.093 4.093 0 0 0-4.088-4.088m1.588 6.503a1.59 1.59 0 0 1-1.588 1.588h-3.124v-5.591h3.124a1.59 1.59 0 0 1 1.588 1.588zm10.671 9.629H41.27c-.69 0-1.25-.56-1.25-1.25V69.571c0-.69.56-1.25 1.25-1.25h4.082a4.384 4.384 0 0 1 4.38 4.38v7.371a4.386 4.386 0 0 1-4.381 4.381m-2.831-2.5h2.832c1.037 0 1.88-.844 1.88-1.881v-7.371c0-1.036-.844-1.88-1.88-1.88H42.52zm18.762-13.632H54.07c-.69 0-1.25.56-1.25 1.25v13.632a1.25 1.25 0 0 0 2.5 0v-5.566h3.473a1.25 1.25 0 0 0 0-2.5H55.32v-4.315h5.962a1.25 1.25 0 0 0 0-2.501' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23fff;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3Cpath d='M60.137 40.012a1 1 0 0 0-.924-.617h-4.805V27.616a1 1 0 0 0-1-1H40.592a1 1 0 0 0-1 1v11.778h-4.805a1.002 1.002 0 0 0-.707 1.707l12.213 12.213a.997.997 0 0 0 1.414 0L59.92 41.102a1 1 0 0 0 .217-1.09' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23c4cbd2;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3Cpath d='M58.137 38.012a1 1 0 0 0-.924-.617h-4.805V25.616a1 1 0 0 0-1-1H38.592a1 1 0 0 0-1 1v11.778h-4.805a1.002 1.002 0 0 0-.707 1.707l12.213 12.213a.997.997 0 0 0 1.414 0L57.92 39.102a1 1 0 0 0 .217-1.09' style='stroke:none;stroke-width:1;stroke-dasharray:none;stroke-linecap:butt;stroke-linejoin:miter;stroke-miterlimit:10;fill:%23ea5440;fill-rule:nonzero;opacity:1' transform='translate(1.407 1.407)scale(2.81)'/%3E%3C/g%3E%3C/svg%3E\");
		}
	");
}

/**
 * integrate_prepare_display_context hook, called from \MessagesCallback\DisplayRenderer.
 *
 * @param array $output
 */
function idb_elk2pdf_prepare_display_context(&$output)
{
	global $context, $txt;

	if (empty($output['id']) || User::$info->is_guest)
	{
		return;
	}

	$txt['pdf_message'] = 'PDF (message)';

	// Add an individual message.
	$output['postbuttons']['pdf_message'] = [
		'text' => 'pdf_message',
		'submenu' => true,
		'icon' => 'i-pdf',
		'url' => getUrl('action', ['action' => 'pdf', 'topic' => $context['current_topic'], 'msg' => $output['id'], '{session_data}']),
	];
}
