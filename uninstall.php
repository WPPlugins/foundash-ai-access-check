<?php
/**
 * Removes everything the plugin stored when it is deleted from the Plugins
 * screen: the cached check result, the questions and answers, and the
 * business details used for suggested questions.
 *
 * @package Foundash
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_transient( 'foundash_last_result' );
delete_option( 'foundash_qa_items' );
delete_option( 'foundash_qa_profile' );
