<?php
/**
 * No "selected" look after a tap on a phone, on every site.
 *
 * Two things cause it: the flash the phone draws on a tap, and a focus outline
 * that stays on what was tapped. People using a keyboard still get their
 * outline, because :focus-visible is left alone. Text can still be selected,
 * and a long press on a link or picture still works.
 *
 * Printed first in the head, so a design plugin's own rules come later and win.
 *
 * @package TM_Site_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Print the tap styles. Inline, because a whole file would be a slower page. */
function tmst_tap_styles() {
	echo '<style id="tmst-tap">'
		. ':where(html,a,button,input,select,textarea,label,summary,[role=button],[tabindex]){-webkit-tap-highlight-color:transparent}'
		. ':where(button,[role=button]){-webkit-user-select:none;user-select:none}'
		. ':focus:not(:focus-visible){outline:0}'
		. "</style>\n";
}
add_action( 'wp_head', 'tmst_tap_styles', 1 );
