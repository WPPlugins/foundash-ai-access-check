<?php
/**
 * Questions and answers.
 *
 * The site owner writes the questions customers ask, with short direct
 * answers. Approved ones appear wherever the [foundash_qa] shortcode is placed,
 * together with FAQPage structured data built from exactly the same text, so
 * what people read and what search engines and AI assistants read never
 * disagree. Nothing reaches the public site until the owner approves it, and
 * nothing is sent anywhere: no AI service, no account.
 *
 * @package Foundash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'FOUNDASH_QA_OPTION', 'foundash_qa_items' );
define( 'FOUNDASH_QA_PROFILE', 'foundash_qa_profile' );
define( 'FOUNDASH_QA_MAX_Q', 200 );
define( 'FOUNDASH_QA_MAX_A', 1200 );

/**
 * All saved items, in display order. Each is an array with id, q, a and
 * status ('draft' or 'approved').
 */
function foundash_qa_items() {
	$items = get_option( FOUNDASH_QA_OPTION, array() );
	if ( ! is_array( $items ) ) {
		return array();
	}
	$clean = array();
	foreach ( $items as $item ) {
		if ( is_array( $item ) && ! empty( $item['id'] ) ) {
			$clean[] = array(
				'id'     => (string) $item['id'],
				'q'      => isset( $item['q'] ) ? (string) $item['q'] : '',
				'a'      => isset( $item['a'] ) ? (string) $item['a'] : '',
				'status' => ( isset( $item['status'] ) && 'approved' === $item['status'] ) ? 'approved' : 'draft',
			);
		}
	}
	return $clean;
}

function foundash_qa_save_items( $items ) {
	update_option( FOUNDASH_QA_OPTION, array_values( $items ), false );
}

/**
 * Approved items with both a question and an answer: the only ones that are
 * ever shown on the public site.
 */
function foundash_qa_approved() {
	$out = array();
	foreach ( foundash_qa_items() as $item ) {
		if ( 'approved' === $item['status'] && '' !== trim( $item['q'] ) && '' !== trim( $item['a'] ) ) {
			$out[] = $item;
		}
	}
	return $out;
}

function foundash_qa_profile() {
	$profile = get_option( FOUNDASH_QA_PROFILE, array() );
	return wp_parse_args(
		is_array( $profile ) ? $profile : array(),
		array(
			'service' => '',
			'town'    => '',
		)
	);
}

function foundash_qa_new_id() {
	return substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
}

/**
 * Questions customers of most local businesses ask. {service} and {town} are
 * filled from what the owner says they do and where. A template that needs a
 * value the owner has not given is not offered.
 */
function foundash_qa_templates() {
	return array(
		/* translators: {service} and {town} are filled in from the owner's details. */
		__( 'How much does {service} cost in {town}?', 'foundash-ai-access-check' ),
		/* translators: {service} is filled in from the owner's details. */
		__( 'Do you offer emergency {service}?', 'foundash-ai-access-check' ),
		/* translators: {town} is filled in from the owner's details. */
		__( 'Which areas near {town} do you serve?', 'foundash-ai-access-check' ),
		__( 'How soon can I get an appointment?', 'foundash-ai-access-check' ),
		__( 'Are you licensed and insured?', 'foundash-ai-access-check' ),
		__( 'Do you give free estimates?', 'foundash-ai-access-check' ),
		__( 'What are your hours?', 'foundash-ai-access-check' ),
		__( 'How do I book?', 'foundash-ai-access-check' ),
		__( 'Which payment methods do you accept?', 'foundash-ai-access-check' ),
		__( 'How long have you been in business?', 'foundash-ai-access-check' ),
	);
}

/**
 * Suggested questions not already on the owner's list.
 */
function foundash_qa_suggestions() {
	$profile  = foundash_qa_profile();
	$existing = array();
	foreach ( foundash_qa_items() as $item ) {
		$existing[ strtolower( trim( $item['q'] ) ) ] = true;
	}
	$out = array();
	foreach ( foundash_qa_templates() as $template ) {
		if ( false !== strpos( $template, '{service}' ) && '' === $profile['service'] ) {
			continue;
		}
		if ( false !== strpos( $template, '{town}' ) && '' === $profile['town'] ) {
			continue;
		}
		$q = str_replace( array( '{service}', '{town}' ), array( $profile['service'], $profile['town'] ), $template );
		if ( ! isset( $existing[ strtolower( $q ) ] ) ) {
			$out[] = $q;
		}
	}
	return $out;
}

function foundash_qa_word_count( $text ) {
	$text = trim( $text );
	return '' === $text ? 0 : count( preg_split( '/\s+/u', $text ) );
}

/**
 * Plain checks on one item, no AI involved. Returns a list of short notes.
 */
function foundash_qa_checks( $item, $all ) {
	$notes = array();
	$q     = trim( $item['q'] );
	$a     = trim( $item['a'] );

	if ( '' === $q ) {
		$notes[] = __( 'Write the question.', 'foundash-ai-access-check' );
	} elseif ( '?' !== substr( $q, -1 ) ) {
		$notes[] = __( 'Write it as a question, the way a customer would ask it.', 'foundash-ai-access-check' );
	}

	if ( '' === $a ) {
		$notes[] = __( 'Needs an answer before it can be approved.', 'foundash-ai-access-check' );
	} else {
		$words = foundash_qa_word_count( $a );
		if ( $words > 80 ) {
			$notes[] = sprintf(
				/* translators: %d: number of words in the answer */
				__( 'This answer is %d words. Shorter answers are easier to quote; try to keep it under 60.', 'foundash-ai-access-check' ),
				$words
			);
		}
		$sentences = preg_split( '/(?<=[.!?])\s+/u', $a, 2 );
		if ( foundash_qa_word_count( $sentences[0] ) > 30 ) {
			$notes[] = __( 'Put the direct answer in the first sentence, then the details.', 'foundash-ai-access-check' );
		}
	}

	if ( '' !== $q ) {
		$same = 0;
		foreach ( $all as $other ) {
			if ( strtolower( trim( $other['q'] ) ) === strtolower( $q ) ) {
				++$same;
			}
		}
		if ( $same > 1 ) {
			$notes[] = __( 'Another question on your list says the same thing.', 'foundash-ai-access-check' );
		}
	}

	return $notes;
}

/**
 * Handles the forms on the Questions tab. Returns a message to show, or ''.
 */
function foundash_qa_handle_post() {
	if ( empty( $_POST['foundash_qa_nonce'] ) ) {
		return '';
	}
	check_admin_referer( 'foundash_qa_action', 'foundash_qa_nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		return '';
	}

	// Your details, used to fill in suggested questions.
	if ( isset( $_POST['foundash_qa_profile'] ) ) {
		update_option(
			FOUNDASH_QA_PROFILE,
			array(
				'service' => isset( $_POST['service'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['service'] ) ), 0, 60 ) : '',
				'town'    => isset( $_POST['town'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['town'] ) ), 0, 60 ) : '',
			),
			false
		);
		return __( 'Saved. Suggested questions now use your details.', 'foundash-ai-access-check' );
	}

	$items = foundash_qa_items();

	// Save every edited question and answer first, so a button press never
	// throws away typing.
	$posted = isset( $_POST['qa'] ) && is_array( $_POST['qa'] ) ? wp_unslash( $_POST['qa'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below.
	foreach ( $items as $i => $item ) {
		if ( isset( $posted[ $item['id'] ] ) && is_array( $posted[ $item['id'] ] ) ) {
			$row = $posted[ $item['id'] ];
			if ( isset( $row['q'] ) ) {
				$items[ $i ]['q'] = substr( sanitize_text_field( $row['q'] ), 0, FOUNDASH_QA_MAX_Q );
			}
			if ( isset( $row['a'] ) ) {
				$items[ $i ]['a'] = substr( sanitize_textarea_field( $row['a'] ), 0, FOUNDASH_QA_MAX_A );
			}
		}
	}

	// Add a suggested question, or a blank one.
	if ( isset( $_POST['foundash_qa_add'] ) ) {
		$q       = isset( $_POST['suggested'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['suggested'] ) ), 0, FOUNDASH_QA_MAX_Q ) : '';
		$items[] = array(
			'id'     => foundash_qa_new_id(),
			'q'      => $q,
			'a'      => '',
			'status' => 'draft',
		);
		foundash_qa_save_items( $items );
		return '' === $q
			? __( 'Added a blank question at the bottom of your list.', 'foundash-ai-access-check' )
			: __( 'Added to your list as a draft. Write the answer, then approve it.', 'foundash-ai-access-check' );
	}

	$message = __( 'Saved.', 'foundash-ai-access-check' );
	$do      = isset( $_POST['foundash_qa_do'] ) ? sanitize_text_field( wp_unslash( $_POST['foundash_qa_do'] ) ) : '';
	if ( false !== strpos( $do, ':' ) ) {
		list( $verb, $id ) = explode( ':', $do, 2 );
		$index             = null;
		foreach ( $items as $i => $item ) {
			if ( $item['id'] === $id ) {
				$index = $i;
				break;
			}
		}
		if ( null !== $index ) {
			switch ( $verb ) {
				case 'approve':
					if ( '' === trim( $items[ $index ]['q'] ) || '' === trim( $items[ $index ]['a'] ) ) {
						$message = __( 'Not approved: it needs both a question and an answer.', 'foundash-ai-access-check' );
					} else {
						$items[ $index ]['status'] = 'approved';
						$message                   = __( 'Approved. It now appears wherever the shortcode is.', 'foundash-ai-access-check' );
					}
					break;
				case 'draft':
					$items[ $index ]['status'] = 'draft';
					$message                   = __( 'Moved back to draft. It no longer appears on your site.', 'foundash-ai-access-check' );
					break;
				case 'delete':
					array_splice( $items, $index, 1 );
					$message = __( 'Deleted.', 'foundash-ai-access-check' );
					break;
				case 'up':
					if ( $index > 0 ) {
						$tmp                   = $items[ $index - 1 ];
						$items[ $index - 1 ]   = $items[ $index ];
						$items[ $index ]       = $tmp;
					}
					break;
				case 'down':
					if ( $index < count( $items ) - 1 ) {
						$tmp                 = $items[ $index + 1 ];
						$items[ $index + 1 ] = $items[ $index ];
						$items[ $index ]     = $tmp;
					}
					break;
			}
		}
	}

	foundash_qa_save_items( $items );
	return $message;
}

/**
 * The visible questions and answers, as plain HTML a theme can style.
 */
function foundash_qa_html( $items, $heading = '' ) {
	$html = '<div class="foundash-qa">';
	if ( '' !== $heading ) {
		$html .= '<h2>' . esc_html( $heading ) . '</h2>';
	}
	foreach ( $items as $item ) {
		$html .= '<div class="foundash-qa-item"><h3>' . esc_html( $item['q'] ) . '</h3>' . wpautop( esc_html( $item['a'] ) ) . '</div>';
	}
	return $html . '</div>';
}

/**
 * FAQPage structured data built from exactly the text shown on the page.
 * wp_json_encode escapes forward slashes, so an answer cannot close the
 * script tag early.
 */
function foundash_qa_schema( $items ) {
	$entities = array();
	foreach ( $items as $item ) {
		$entities[] = array(
			'@type'          => 'Question',
			'name'           => $item['q'],
			'acceptedAnswer' => array(
				'@type' => 'Answer',
				'text'  => $item['a'],
			),
		);
	}
	return array(
		'@context'   => 'https://schema.org',
		'@type'      => 'FAQPage',
		'mainEntity' => $entities,
	);
}

add_shortcode( 'foundash_qa', 'foundash_qa_shortcode' );

/**
 * [foundash_qa] or [foundash_qa heading="Questions"]. Shows approved items
 * only. If it is used twice on one page, the FAQ code is printed once.
 */
function foundash_qa_shortcode( $atts ) {
	static $schema_printed = false;
	$atts  = shortcode_atts( array( 'heading' => '' ), $atts, 'foundash_qa' );
	$items = foundash_qa_approved();
	if ( empty( $items ) ) {
		return '';
	}
	$out = foundash_qa_html( $items, sanitize_text_field( $atts['heading'] ) );
	if ( ! $schema_printed ) {
		$out           .= '<script type="application/ld+json">' . wp_json_encode( foundash_qa_schema( $items ) ) . '</script>';
		$schema_printed = true;
	}
	return $out;
}

/**
 * Tabs across the top of the plugin's screen.
 */
function foundash_tabs( $current ) {
	$tabs = array(
		'check' => __( 'Crawler check', 'foundash-ai-access-check' ),
		'qa'    => __( 'Questions & answers', 'foundash-ai-access-check' ),
	);
	echo '<nav class="nav-tab-wrapper" style="margin-bottom:1em;">';
	foreach ( $tabs as $key => $label ) {
		$url = add_query_arg(
			array(
				'page' => FOUNDASH_SLUG,
				'tab'  => $key,
			),
			admin_url( 'tools.php' )
		);
		printf(
			'<a href="%s" class="nav-tab%s">%s</a>',
			esc_url( $url ),
			$current === $key ? ' nav-tab-active' : '',
			esc_html( $label )
		);
	}
	echo '</nav>';
}

/**
 * The Questions & answers tab.
 */
function foundash_qa_render_page() {
	$message = foundash_qa_handle_post();
	$profile = foundash_qa_profile();
	$items   = foundash_qa_items();
	$ready   = foundash_qa_approved();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Foundash AI Crawler Check', 'foundash-ai-access-check' ); ?></h1>
		<?php foundash_tabs( 'qa' ); ?>

		<?php if ( '' !== $message ) : ?>
			<div class="notice notice-success inline" style="max-width:44em;margin:1em 0;"><p><?php echo esc_html( $message ); ?></p></div>
		<?php endif; ?>

		<p style="max-width:44em;">
			<?php esc_html_e( 'When someone asks an AI assistant about a business like yours, it looks for pages that answer the question plainly. Write the questions your customers ask, with short, direct answers. Approved answers appear wherever you put the shortcode, with FAQ code that search engines and AI assistants can read. Nothing appears on your site until you approve it, and nothing is sent anywhere.', 'foundash-ai-access-check' ); ?>
		</p>

		<h2><?php esc_html_e( 'Your business', 'foundash-ai-access-check' ); ?></h2>
		<form method="post" style="max-width:44em;">
			<?php wp_nonce_field( 'foundash_qa_action', 'foundash_qa_nonce' ); ?>
			<p>
				<label for="foundash-qa-service"><?php esc_html_e( 'What do you do?', 'foundash-ai-access-check' ); ?></label><br>
				<input type="text" id="foundash-qa-service" name="service" class="regular-text" value="<?php echo esc_attr( $profile['service'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. plumbing', 'foundash-ai-access-check' ); ?>">
			</p>
			<p>
				<label for="foundash-qa-town"><?php esc_html_e( 'Which town are you in?', 'foundash-ai-access-check' ); ?></label><br>
				<input type="text" id="foundash-qa-town" name="town" class="regular-text" value="<?php echo esc_attr( $profile['town'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Reston', 'foundash-ai-access-check' ); ?>">
			</p>
			<p><button type="submit" name="foundash_qa_profile" value="1" class="button"><?php esc_html_e( 'Save', 'foundash-ai-access-check' ); ?></button></p>
		</form>

		<?php $suggestions = foundash_qa_suggestions(); ?>
		<?php if ( $suggestions ) : ?>
			<h2><?php esc_html_e( 'Questions customers often ask', 'foundash-ai-access-check' ); ?></h2>
			<p style="max-width:44em;color:#50575e;"><?php esc_html_e( 'Add the ones that fit, then change the wording to match how your customers really ask.', 'foundash-ai-access-check' ); ?></p>
			<table class="widefat striped" style="max-width:44em;">
				<tbody>
				<?php foreach ( $suggestions as $suggestion ) : ?>
					<tr>
						<td><?php echo esc_html( $suggestion ); ?></td>
						<td style="width:6em;text-align:right;">
							<form method="post" style="margin:0;">
								<?php wp_nonce_field( 'foundash_qa_action', 'foundash_qa_nonce' ); ?>
								<input type="hidden" name="suggested" value="<?php echo esc_attr( $suggestion ); ?>">
								<button type="submit" name="foundash_qa_add" value="1" class="button button-small"><?php esc_html_e( 'Add', 'foundash-ai-access-check' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h2 style="margin-top:2em;"><?php esc_html_e( 'Your questions', 'foundash-ai-access-check' ); ?></h2>
		<form method="post" style="max-width:44em;">
			<?php wp_nonce_field( 'foundash_qa_action', 'foundash_qa_nonce' ); ?>
			<?php if ( empty( $items ) ) : ?>
				<p style="color:#50575e;"><?php esc_html_e( 'None yet. Add a suggested question above, or start with a blank one.', 'foundash-ai-access-check' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $items as $n => $item ) : ?>
				<?php
				$notes    = foundash_qa_checks( $item, $items );
				$approved = 'approved' === $item['status'];
				$qid      = 'foundash-q-' . $item['id'];
				$aid      = 'foundash-a-' . $item['id'];
				?>
				<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid <?php echo $approved ? '#1d7a3c' : '#c3c4c7'; ?>;padding:12px 14px;margin:0 0 12px;">
					<p style="margin:0 0 6px;font-size:12px;color:<?php echo $approved ? '#1d7a3c' : '#50575e'; ?>;font-weight:600;">
						<?php echo $approved ? esc_html__( 'Approved: shown on your site', 'foundash-ai-access-check' ) : esc_html__( 'Draft: not shown on your site', 'foundash-ai-access-check' ); ?>
					</p>
					<label for="<?php echo esc_attr( $qid ); ?>" class="screen-reader-text"><?php esc_html_e( 'Question', 'foundash-ai-access-check' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $qid ); ?>" name="qa[<?php echo esc_attr( $item['id'] ); ?>][q]" value="<?php echo esc_attr( $item['q'] ); ?>" class="large-text" style="font-weight:600;" placeholder="<?php esc_attr_e( 'The question, as a customer would ask it', 'foundash-ai-access-check' ); ?>" maxlength="<?php echo (int) FOUNDASH_QA_MAX_Q; ?>">
					<label for="<?php echo esc_attr( $aid ); ?>" class="screen-reader-text"><?php esc_html_e( 'Answer', 'foundash-ai-access-check' ); ?></label>
					<textarea id="<?php echo esc_attr( $aid ); ?>" name="qa[<?php echo esc_attr( $item['id'] ); ?>][a]" rows="3" class="large-text" style="margin-top:6px;" placeholder="<?php esc_attr_e( 'Answer it directly in the first sentence, then add details.', 'foundash-ai-access-check' ); ?>" maxlength="<?php echo (int) FOUNDASH_QA_MAX_A; ?>"><?php echo esc_textarea( $item['a'] ); ?></textarea>
					<?php if ( $notes ) : ?>
						<ul style="margin:6px 0 0 1.2em;list-style:disc;color:#8a6100;">
							<?php foreach ( $notes as $note ) : ?>
								<li style="margin:0;"><?php echo esc_html( $note ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<p style="margin:8px 0 0;">
						<?php if ( $approved ) : ?>
							<button type="submit" name="foundash_qa_do" value="<?php echo esc_attr( 'draft:' . $item['id'] ); ?>" class="button button-small"><?php esc_html_e( 'Move to draft', 'foundash-ai-access-check' ); ?></button>
						<?php else : ?>
							<button type="submit" name="foundash_qa_do" value="<?php echo esc_attr( 'approve:' . $item['id'] ); ?>" class="button button-small button-primary"><?php esc_html_e( 'Approve', 'foundash-ai-access-check' ); ?></button>
						<?php endif; ?>
						<?php if ( $n > 0 ) : ?>
							<button type="submit" name="foundash_qa_do" value="<?php echo esc_attr( 'up:' . $item['id'] ); ?>" class="button button-small"><?php esc_html_e( 'Move up', 'foundash-ai-access-check' ); ?></button>
						<?php endif; ?>
						<?php if ( $n < count( $items ) - 1 ) : ?>
							<button type="submit" name="foundash_qa_do" value="<?php echo esc_attr( 'down:' . $item['id'] ); ?>" class="button button-small"><?php esc_html_e( 'Move down', 'foundash-ai-access-check' ); ?></button>
						<?php endif; ?>
						<button type="submit" name="foundash_qa_do" value="<?php echo esc_attr( 'delete:' . $item['id'] ); ?>" class="button button-small button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'Delete this question?', 'foundash-ai-access-check' ) ); ?>');"><?php esc_html_e( 'Delete', 'foundash-ai-access-check' ); ?></button>
					</p>
				</div>
			<?php endforeach; ?>
			<p>
				<?php if ( $items ) : ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'foundash-ai-access-check' ); ?></button>
				<?php endif; ?>
				<button type="submit" name="foundash_qa_add" value="1" class="button"><?php esc_html_e( 'Add a blank question', 'foundash-ai-access-check' ); ?></button>
			</p>
		</form>

		<h2 style="margin-top:2em;"><?php esc_html_e( 'Put them on your site', 'foundash-ai-access-check' ); ?></h2>
		<p style="max-width:44em;">
			<?php esc_html_e( 'Add a Shortcode block to the page where you want them, such as your homepage or a FAQ page, and type:', 'foundash-ai-access-check' ); ?>
			<code>[foundash_qa]</code>
		</p>
		<p style="max-width:44em;color:#50575e;">
			<?php esc_html_e( 'To add a heading above them:', 'foundash-ai-access-check' ); ?>
			<code>[foundash_qa heading="Questions"]</code>
			<?php esc_html_e( 'If your SEO plugin already adds FAQ code to the same page, use one or the other, not both.', 'foundash-ai-access-check' ); ?>
		</p>

		<?php if ( $ready ) : ?>
			<h2 style="margin-top:2em;">
				<?php
				printf(
					/* translators: %d: number of approved questions */
					esc_html( _n( 'Preview: %d approved question', 'Preview: %d approved questions', count( $ready ), 'foundash-ai-access-check' ) ),
					count( $ready )
				);
				?>
			</h2>
			<div style="max-width:44em;background:#fff;border:1px solid #dcdcde;padding:4px 18px 10px;">
				<?php echo foundash_qa_html( $ready ); // phpcs:ignore WordPress.Security.EscapingOutput.OutputNotEscaped -- built from escaped parts in foundash_qa_html(). ?>
			</div>
			<details style="max-width:44em;margin-top:10px;">
				<summary><?php esc_html_e( 'See the FAQ code it adds', 'foundash-ai-access-check' ); ?></summary>
				<pre style="white-space:pre-wrap;background:#f6f7f7;padding:10px;overflow:auto;"><?php echo esc_html( wp_json_encode( foundash_qa_schema( $ready ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre>
			</details>
		<?php endif; ?>
	</div>
	<?php
}
