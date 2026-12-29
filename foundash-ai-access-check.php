<?php
/**
 * Plugin Name:       Foundash AI Crawler Check: AEO, GEO and AI Bot Access
 * Plugin URI:        https://getfoundash.com/
 * Description:       Checks whether ChatGPT, Claude, Perplexity and Google's AI can read your website, and helps you publish the questions your customers ask, with FAQ code.
 * Version:           1.1.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Patrick
 * Author URI:        https://getfoundash.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       foundash-ai-access-check
 *
 * Why this exists: AI assistants increasingly recommend local businesses, and a
 * site can be completely unreadable to them without the owner ever knowing.
 * Cloudflare, security plugins and robots.txt rules all block AI crawlers by
 * default in some configurations. This tells you, in about ten seconds.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'FOUNDASH_VERSION', '1.1.2' );
define( 'FOUNDASH_SLUG', 'foundash-ai-access-check' );

require_once __DIR__ . '/includes/qa.php';

/**
 * Per-request timeout, kept short so one unresponsive request cannot stall the
 * admin page on its own. The run also aborts early if the site is down.
 */
define( 'FOUNDASH_TIMEOUT', 8 );

/**
 * Total wall-clock budget for one run. A full run makes eight requests, which
 * at the per-request timeout is 64 seconds in the worst case, and shared
 * hosting commonly kills PHP at 30. Left alone that is a white screen with no
 * result at all, so the run gives up at the budget and says which checks it
 * never reached.
 */
define( 'FOUNDASH_BUDGET', 20 );

/**
 * Has this run used up its budget? Takes the microtime the run started at.
 */
function foundash_out_of_time( $started ) {
	return ( microtime( true ) - $started ) > FOUNDASH_BUDGET;
}

/**
 * The crawlers that decide whether an AI assistant can describe your business.
 *
 * 'ua' is the real user agent each one sends, because firewalls match on the
 * whole string, not just the product token. Google-Extended has no 'ua' on
 * purpose: it is a robots.txt token only. Google crawls with Googlebot and
 * then consults Google-Extended to decide whether the page may feed Gemini
 * and AI Overviews, so there is no such user agent to be refused. Sending one
 * and reporting the result would be inventing a finding.
 */
function foundash_crawlers() {
	return array(
		// SEARCH-TIME agents. These fetch your page at the moment someone asks
		// an assistant about your business. Refusing one of these is what makes
		// you unreadable when it actually counts.
		'OAI-SearchBot'    => array(
			'label' => 'ChatGPT search',
			'kind'  => 'search',
			'ua'    => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36; compatible; OAI-SearchBot/1.4; +https://openai.com/searchbot',
		),
		'ChatGPT-User'     => array(
			'label' => 'ChatGPT, fetching for a user',
			'kind'  => 'search',
			'ua'    => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot',
		),
		'Perplexity-User'  => array(
			'label' => 'Perplexity, fetching for a user',
			'kind'  => 'search',
			'ua'    => null,
			'note'  => 'Checked in robots.txt. Not requested, to keep the run inside its time budget.',
		),
		'Claude-SearchBot' => array(
			'label' => 'Claude search',
			'kind'  => 'search',
			'ua'    => null,
			'note'  => 'Checked in robots.txt. Not requested, to keep the run inside its time budget.',
		),

		// TRAINING crawlers. These collect pages to train on. Refusing them is a
		// legitimate, common and increasingly deliberate choice, and on its own
		// it does not stop an assistant recommending you. Measured 2026-08-29
		// across 293 local business sites: of the 15 refusing an AI crawler in
		// robots.txt, 14 refused only these and deliberately allowed the
		// search-time agents above.
		'GPTBot'           => array(
			'label' => 'OpenAI, collecting training data',
			'kind'  => 'training',
			'ua'    => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.4; +https://openai.com/gptbot',
		),
		'ClaudeBot'        => array(
			'label' => 'Anthropic, collecting training data',
			'kind'  => 'training',
			'ua'    => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
		),
		'PerplexityBot'    => array(
			'label' => 'Perplexity, indexing',
			'kind'  => 'training',
			'ua'    => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)',
		),
		'Google-Extended'  => array(
			'label' => 'Google AI / Gemini',
			'kind'  => 'training',
			'ua'    => null,
			'note'  => 'robots.txt only; Google reads the page as Googlebot',
		),
	);
}

/**
 * Crawler names of one kind, 'search' or 'training'.
 */
function foundash_crawlers_of( $kind ) {
	$out = array();
	foreach ( foundash_crawlers() as $bot => $meta ) {
		if ( $kind === $meta['kind'] ) {
			$out[] = $bot;
		}
	}
	return $out;
}

/**
 * Is this crawler refused, either at the server or in robots.txt?
 */
function foundash_is_blocked( $r, $bot ) {
	if ( ! empty( $r['robots'][ $bot ] ) ) {
		return true;
	}
	return isset( $r['crawlers'][ $bot ] ) && foundash_is_refusal( $r['crawlers'][ $bot ] );
}

/**
 * Blocked crawlers of one kind.
 */
function foundash_blocked_of( $r, $kind ) {
	$out = array();
	foreach ( foundash_crawlers_of( $kind ) as $bot ) {
		if ( foundash_is_blocked( $r, $bot ) ) {
			$out[] = $bot;
		}
	}
	return $out;
}

/**
 * A refusal is a deliberate "go away". A 400 is a malformed request and a 5xx
 * is the server falling over; treating either as a block produces false alarms.
 */
function foundash_is_refusal( $code ) {
	return in_array( (int) $code, array( 401, 403, 429 ), true );
}

/**
 * Fetch a URL as a given user agent. Returns array( code, body, error, robots
 * header ). The code and body are null if the request never completed, in which case the
 * error says why: on most hosts the reason a site cannot reach itself is a
 * loopback or DNS problem, and repeating it back is more use to an owner than
 * a bare "could not check".
 */
function foundash_fetch_as( $url, $user_agent ) {
	$args = array(
		'timeout'     => FOUNDASH_TIMEOUT,
		'redirection' => 3,
		'sslverify'   => true,
		'headers'     => array( 'Cache-Control' => 'no-cache' ),
	);
	if ( null !== $user_agent ) {
		$args['user-agent'] = $user_agent;
	}

	$response = wp_remote_get( $url, $args );

	if ( is_wp_error( $response ) ) {
		return array( null, null, $response->get_error_message(), '' );
	}
	return array(
		(int) wp_remote_retrieve_response_code( $response ),
		wp_remote_retrieve_body( $response ),
		null,
		wp_remote_retrieve_header( $response, 'x-robots-tag' ),
	);
}

/**
 * Build a URL at the domain root.
 *
 * robots.txt and llms.txt are only ever read at the root. If WordPress is
 * installed in a subdirectory, home_url( '/robots.txt' ) points at a file no
 * crawler will ever request, the 404 reads as "nothing is blocked", and the
 * real file at the root goes unchecked. A silent false negative is the one
 * failure this plugin cannot afford, so the root is built by hand.
 */
function foundash_root_url( $path ) {
	$parts = wp_parse_url( home_url( '/' ) );

	if ( empty( $parts['host'] ) ) {
		return home_url( $path );
	}

	$scheme = empty( $parts['scheme'] ) ? 'https' : $parts['scheme'];
	$port   = empty( $parts['port'] ) ? '' : ':' . $parts['port'];

	return $scheme . '://' . $parts['host'] . $port . $path;
}

/**
 * Parse robots.txt into groups, then work out which of our crawlers are told
 * to stay away from the whole site.
 *
 * Three things this has to get right, because getting them wrong invents
 * blocks that aren't there:
 *
 * 1. Comments are stripped with explode, not strtok. strtok skips leading
 *    delimiters, so "#Disallow: /" comes back as a live directive.
 * 2. A blank line ends a group; a comment-only line does not.
 * 3. A crawler with its own group ignores the "*" group entirely. So
 *    "User-agent: * / Disallow: /" plus "User-agent: GPTBot / Disallow:"
 *    means GPTBot is allowed, not blocked.
 *
 * Returns bot => the matched directive, so any claim can be checked by hand.
 */
function foundash_robots_blocks() {
	list( $code, $body ) = foundash_fetch_as( foundash_root_url( '/robots.txt' ), null );

	// A 4xx means there are no rules (Google's documented handling). A 5xx, a
	// 429 or no response means the file could not be read at all, which is a
	// different answer and must not be reported as "nothing is blocked".
	if ( null === $code || null === $body || 429 === $code || $code >= 500 ) {
		return null;
	}

	if ( 200 !== $code ) {
		return array();
	}

	$groups   = array(); // lowercased agent => array( 'allow' => [], 'disallow' => [] )
	$agents   = array(); // agents in the group currently being read
	$in_rules = false;   // have we seen a rule since the last User-agent line?

	foreach ( preg_split( '/\R/', $body ) as $raw ) {
		$parts = explode( '#', $raw, 2 );
		$line  = trim( $parts[0] );

		if ( '' === $line ) {
			if ( '' === trim( $raw ) ) {
				$agents   = array();
				$in_rules = false;
			}
			continue;
		}

		if ( false === strpos( $line, ':' ) ) {
			continue;
		}

		list( $field, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
		$field                 = strtolower( $field );

		if ( 'user-agent' === $field ) {
			if ( $in_rules ) {
				$agents   = array();
				$in_rules = false;
			}
			$key = strtolower( $value );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'allow'    => array(),
					'disallow' => array(),
				);
			}
			$agents[] = $key;
			continue;
		}

		if ( 'allow' !== $field && 'disallow' !== $field ) {
			continue;
		}

		$in_rules = true;
		foreach ( $agents as $key ) {
			$groups[ $key ][ $field ][] = $value;
		}
	}

	$blocked = array();
	foreach ( array_keys( foundash_crawlers() ) as $bot ) {
		$key = strtolower( $bot );

		if ( isset( $groups[ $key ] ) ) {
			$rules = $groups[ $key ];
			$label = $bot;
		} elseif ( isset( $groups['*'] ) ) {
			$rules = $groups['*'];
			$label = '*';
		} else {
			continue;
		}

		// "Disallow: /" and "Disallow: /*" both lock the site. An Allow in the
		// same group unlocks it again if it is at least as long, because the
		// longer rule wins and a tie goes to Allow (RFC 9309). So don't report
		// one without checking the other.
		$whole = array( '/*', '/' );
		$lock  = (string) current( array_intersect( $whole, $rules['disallow'] ) );
		$open  = (string) current( array_intersect( $whole, $rules['allow'] ) );
		if ( '' !== $lock && strlen( $open ) < strlen( $lock ) ) {
			$blocked[ $bot ] = "User-agent: {$label} / Disallow: {$lock}";
		}
	}

	return $blocked;
}

/**
 * Collect every @type in one decoded JSON-LD block.
 *
 * A type is not always a bare string. "@type": ["LocalBusiness", "HVACBusiness"]
 * is common and a string-only pattern misses it completely, which would report
 * a site with good markup as having none. Types also sit at any depth, inside
 * @graph or a nested address or offer, so this walks the whole structure.
 */
function foundash_collect_types( $node, &$types ) {
	if ( ! is_array( $node ) ) {
		return;
	}
	foreach ( $node as $key => $value ) {
		if ( '@type' === $key ) {
			foreach ( (array) $value as $type ) {
				if ( is_string( $type ) && '' !== $type ) {
					$types[ $type ] = true;
				}
			}
			continue;
		}
		if ( is_array( $value ) ) {
			foundash_collect_types( $value, $types );
		}
	}
}

/**
 * Pull the structured data types out of a page we have already downloaded.
 * Takes the body rather than fetching, so the front page is only requested
 * once per run.
 */
function foundash_schema_types( $body ) {
	if ( null === $body ) {
		return null;
	}

	if ( ! preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $body, $m ) ) {
		return array();
	}

	$types = array();
	foreach ( $m[1] as $json ) {
		$data = json_decode( trim( $json ), true );
		if ( is_array( $data ) ) {
			foundash_collect_types( $data, $types );
			continue;
		}
		// Invalid JSON still means the owner intended to publish schema, so read
		// what we can off the raw text rather than reporting none at all.
		if ( preg_match_all( '/"@type"\s*:\s*"([^"]+)"/', $json, $t ) ) {
			foreach ( $t[1] as $type ) {
				$types[ $type ] = true;
			}
		}
	}

	$types = array_keys( $types );
	sort( $types );
	return $types;
}

/**
 * Is the front page telling engines not to list it?
 *
 * This needs its own check rather than being inferred from the WordPress
 * setting. Since WordPress 5.3 the "Discourage search engines" switch no
 * longer writes "Disallow: /" into robots.txt, which is what most write-ups
 * still say; it emits this tag instead. SEO plugins emit it for their own
 * reasons too. A crawler can still read a noindex page, so this is not a
 * block, but it is an explicit instruction to leave the page out.
 *
 * The same instruction can also come as a header, "X-Robots-Tag: noindex",
 * which nobody finds by looking at the page source. Returns 'tag', 'header' or
 * an empty string, so the screen can say where to look.
 */
function foundash_noindex( $body, $header = '' ) {
	if ( null !== $body && preg_match_all( '#<meta[^>]+>#i', $body, $m ) ) {
		foreach ( $m[0] as $tag ) {
			if ( ! preg_match( '/name\s*=\s*["\']?(?:robots|googlebot)["\']?/i', $tag ) ) {
				continue;
			}
			if ( preg_match( '/content\s*=\s*(["\'])(.*?)\1/is', $tag, $c ) && foundash_says_noindex( $c[2] ) ) {
				return 'tag';
			}
		}
	}

	// A server can send the header more than once, and a line can be meant for
	// one crawler only: "X-Robots-Tag: somebot: noindex". Like the tag above,
	// only lines for everybody or for Googlebot count.
	foreach ( (array) $header as $line ) {
		$mine = '';
		$bot  = '';
		foreach ( explode( ',', (string) $line ) as $part ) {
			if ( preg_match( '/^\s*([a-z0-9_-]+)\s*:\s*(.*)$/is', $part, $p ) && ! preg_match( '/^(?:max-|unavailable_after)/i', $p[1] ) ) {
				$bot  = strtolower( $p[1] );
				$part = $p[2];
			}
			if ( '' === $bot || 'googlebot' === $bot ) {
				$mine .= ',' . $part;
			}
		}
		if ( foundash_says_noindex( $mine ) ) {
			return 'header';
		}
	}
	return '';
}

/**
 * Does a list of robots directives say noindex? "none" is short for "noindex,
 * nofollow". Pairs like "max-image-preview:none" go first, their "none" means
 * something else.
 */
function foundash_says_noindex( $directives ) {
	$directives = preg_replace( '/[a-z_-]+\s*:[^,]*/i', '', (string) $directives );
	return (bool) preg_match( '/(?:^|[\s,])(?:noindex|none)(?:$|[\s,])/i', $directives );
}

/**
 * The shape every result has, so a cache written by an older version can never
 * cause an undefined-index warning on an upgrade.
 */
function foundash_blank_result() {
	return array(
		'version'   => FOUNDASH_VERSION,
		'time'      => time(),
		'browser'   => null,
		'googlebot' => null,
		'crawlers'  => array(),
		'robots'    => array(),
		'robots_unread' => false,
		'schema'    => null,
		'llms_txt'  => false,
		'noindex'   => '',
		'partial'   => false,
		'error'     => null,
	);
}

/**
 * Run every check. Cached briefly so repeated page loads don't hammer the site.
 */
function foundash_run_check( $force = false ) {
	if ( ! $force ) {
		$cached = get_transient( 'foundash_last_result' );
		if ( is_array( $cached ) && isset( $cached['version'] ) && FOUNDASH_VERSION === $cached['version'] ) {
			return array_merge( foundash_blank_result(), $cached );
		}
	}

	$started = microtime( true );
	$skipped = false;
	$result  = foundash_blank_result();

	list( $result['browser'], $home_body, $result['error'], $home_robots ) = foundash_fetch_as(
		home_url( '/' ),
		'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36'
	);

	// If an ordinary browser can't get the front page, nothing downstream means
	// anything, and eight more timeouts would just stall the admin screen.
	if ( null === $result['browser'] || $result['browser'] >= 400 ) {
		set_transient( 'foundash_last_result', $result, MINUTE_IN_SECONDS * 5 );
		return $result;
	}

	$result['schema']  = foundash_schema_types( $home_body );
	$result['noindex'] = foundash_noindex( $home_body, $home_robots );

	if ( foundash_out_of_time( $started ) ) {
		$skipped                 = true;
		$result['robots_unread'] = true;
	} else {
		$robots = foundash_robots_blocks();
		if ( null === $robots ) {
			$result['robots_unread'] = true;
		} else {
			$result['robots'] = $robots;
		}
	}

	if ( foundash_out_of_time( $started ) ) {
		$skipped = true;
	} else {
		list( $result['googlebot'] ) = foundash_fetch_as(
			home_url( '/' ),
			'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
		);
	}

	foreach ( foundash_crawlers() as $bot => $meta ) {
		if ( null === $meta['ua'] ) {
			continue; // robots.txt token, nothing to request.
		}
		if ( foundash_out_of_time( $started ) ) {
			$skipped = true;
			break;
		}
		list( $code )               = foundash_fetch_as( home_url( '/' ), $meta['ua'] );
		$result['crawlers'][ $bot ] = $code;
	}

	if ( foundash_out_of_time( $started ) ) {
		$skipped = true;
	} else {
		$llms = wp_remote_head( foundash_root_url( '/llms.txt' ), array( 'timeout' => FOUNDASH_TIMEOUT ) );
		if ( ! is_wp_error( $llms ) && 200 === (int) wp_remote_retrieve_response_code( $llms ) ) {
			$result['llms_txt'] = true;
		}
	}

	$result['partial'] = $skipped;

	// A run that gave up early is worth keeping for a few minutes so a reload
	// doesn't repeat the same stall, but it should not sit there for an hour.
	set_transient( 'foundash_last_result', $result, $skipped ? MINUTE_IN_SECONDS * 5 : HOUR_IN_SECONDS );
	return $result;
}

/**
 * Turn the raw result into one honest sentence.
 *
 * Order matters. A block that was found is true whether or not the run
 * finished, so those verdicts come first. "Nothing is blocking you" is only
 * true if every check actually ran, so the partial guard sits above it.
 */
function foundash_verdict( $r ) {
	if ( null === $r['browser'] || $r['browser'] >= 400 ) {
		if ( ! empty( $r['error'] ) ) {
			return array(
				'unknown',
				sprintf(
					/* translators: %s: the error your server returned when it called itself */
					__( 'We could not reach your site to test it. Your server said: %s', 'foundash-ai-access-check' ),
					$r['error']
				),
			);
		}
		if ( null !== $r['browser'] ) {
			return array(
				'unknown',
				sprintf(
					/* translators: %d: an HTTP status code */
					__( 'We could not reach your site to test it. Your front page answered HTTP %d.', 'foundash-ai-access-check' ),
					(int) $r['browser']
				),
			);
		}
		return array( 'unknown', __( 'We could not reach your site to test it.', 'foundash-ai-access-check' ) );
	}

	$refused = array();
	foreach ( $r['crawlers'] as $bot => $code ) {
		if ( foundash_is_refusal( $code ) ) {
			$refused[] = $bot;
		}
	}

	// The distinction this whole screen turns on. A search-time agent fetches
	// your page when a customer actually asks an assistant about you; refusing
	// one costs you the recommendation. A training crawler collects pages to
	// train on; refusing one is a choice a lot of businesses now make on
	// purpose, and it does not stop anyone recommending you. Reporting them as
	// the same thing tells a business it is invisible when it is not.
	$search_blocked = foundash_blocked_of( $r, 'search' );

	// If Googlebot is refused too, this is a broken bot rule, not an AI policy,
	// and it is costing them Google far more than it costs them ChatGPT.
	if ( $refused && foundash_is_refusal( $r['googlebot'] ) ) {
		return array( 'bad', __( 'Your site is refusing search and AI crawlers, including Google. This is almost certainly a misconfigured security or bot rule, and it will be hurting your Google ranking too.', 'foundash-ai-access-check' ) );
	}

	if ( $search_blocked ) {
		return array( 'bad', __( 'When someone asks an assistant about your business, it cannot read your page. The agents that fetch a page on a user\'s behalf are being turned away, so you cannot be described or recommended.', 'foundash-ai-access-check' ) );
	}
	if ( 'header' === $r['noindex'] ) {
		return array( 'warn', __( 'AI crawlers can read your front page, but your server sends a header with it, X-Robots-Tag: noindex, telling search and AI engines to leave it out of their results. That is the first thing to fix. Look in your SEO plugin and your .htaccess file, or ask your host where it comes from.', 'foundash-ai-access-check' ) );
	}
	if ( ! empty( $r['noindex'] ) ) {
		return array( 'warn', __( 'AI crawlers can read your front page, but it carries a noindex tag telling search and AI engines to leave it out of their results. That is the first thing to fix.', 'foundash-ai-access-check' ) );
	}
	if ( ! empty( $r['partial'] ) ) {
		return array( 'unknown', __( 'The check ran out of time before it finished, so this is not a full answer. Nothing that did run found a block. Run it again for the rest.', 'foundash-ai-access-check' ) );
	}
	if ( ! empty( $r['robots_unread'] ) ) {
		return array( 'unknown', __( 'We could not read your robots.txt file, so we cannot confirm that AI crawlers are allowed. Nothing here found a block, but the answer is incomplete. Check that robots.txt loads, then run the check again.', 'foundash-ai-access-check' ) );
	}
	if ( null === $r['schema'] ) {
		return array( 'warn', __( 'AI assistants can reach your site, but we could not read your front page well enough to check it for structured data.', 'foundash-ai-access-check' ) );
	}
	if ( empty( $r['schema'] ) ) {
		return array( 'warn', __( 'AI can reach your site, but there is no structured data on your front page, so it has to guess what your business does.', 'foundash-ai-access-check' ) );
	}

	return array( 'good', __( 'AI assistants can read your site and there is structured data for them to use.', 'foundash-ai-access-check' ) );
}

/**
 * WordPress has its own switch for this: Settings > Reading > "Discourage
 * search engines from indexing this site". Since WordPress 5.3 it no longer
 * touches robots.txt, so it cannot be found by reading that file; it sets the
 * noindex tag instead. Reading the option directly names the cause and the
 * exact screen that fixes it, which is faster than any amount of inference.
 */
function foundash_discouraged() {
	return ! get_option( 'blog_public' );
}

/**
 * Turn that setting off.
 *
 * This is the one thing on this screen the plugin can put right itself. The
 * cause is a single WordPress option, the change is reversible from the same
 * screen it came from, and sending someone to go and find Settings > Reading is
 * asking them to do work we can do for them.
 *
 * Returns true only when the setting was on and is now off, so the caller can
 * tell "fixed it" apart from "there was nothing to fix".
 */
function foundash_allow_indexing() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	if ( ! foundash_discouraged() ) {
		return false;
	}

	update_option( 'blog_public', 1 );
	delete_transient( 'foundash_last_result' );

	return true;
}

/* -------------------------------------------------------------------------
 * Admin screen
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', 'foundash_admin_menu' );
function foundash_admin_menu() {
	add_management_page(
		__( 'Foundash AI Crawler Check', 'foundash-ai-access-check' ),
		__( 'AI Access', 'foundash-ai-access-check' ),
		'manage_options',
		FOUNDASH_SLUG,
		'foundash_render_page'
	);
}

function foundash_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'foundash-ai-access-check' ) );
	}

	$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'check'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to show.
	if ( 'qa' === $tab ) {
		foundash_qa_render_page();
		return;
	}

	$force = false;
	if ( isset( $_POST['foundash_recheck'] ) && check_admin_referer( 'foundash_recheck_action', 'foundash_nonce' ) ) {
		$force = true;
	}

	$just_allowed = false;
	if ( isset( $_POST['foundash_allow_indexing'] ) && check_admin_referer( 'foundash_allow_indexing_action', 'foundash_allow_nonce' ) ) {
		$just_allowed = foundash_allow_indexing();
		$force        = true;
	}

	$r = foundash_run_check( $force );

	list( $state, $sentence ) = foundash_verdict( $r );

	$colours = array(
		'good'    => '#1d7a3c',
		'warn'    => '#8a6100',
		'bad'     => '#a3231b',
		'unknown' => '#6e6e73',
	);
	$colour = isset( $colours[ $state ] ) ? $colours[ $state ] : '#6e6e73';
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Foundash AI Crawler Check', 'foundash-ai-access-check' ); ?></h1>
		<?php foundash_tabs( 'check' ); ?>

		<p style="max-width:38em;">
			<?php esc_html_e( 'When someone asks ChatGPT or Google for a business like yours, the assistant has to read your website first. This checks whether it can.', 'foundash-ai-access-check' ); ?>
		</p>

		<p style="font-size:16px;font-weight:600;color:<?php echo esc_attr( $colour ); ?>;max-width:38em;">
			<?php echo esc_html( $sentence ); ?>
		</p>

		<?php
		$training_blocked = foundash_blocked_of( $r, 'training' );
		$search_blocked   = foundash_blocked_of( $r, 'search' );
		?>
		<?php if ( $training_blocked && ! $search_blocked ) : ?>
			<div class="notice notice-info inline" style="max-width:44em;margin:1em 0;">
				<p>
					<?php
					printf(
						/* translators: %s: comma separated list of crawler names */
						esc_html__( 'You are refusing %s, which collect pages to train models on. That is a deliberate choice a lot of sites now make, and it is not costing you recommendations: the agents that fetch your page when a customer actually asks an assistant about you are being served normally. Nothing here needs fixing unless you did not mean to do it.', 'foundash-ai-access-check' ),
						esc_html( implode( ', ', $training_blocked ) )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<?php if ( $just_allowed ) : ?>
			<div class="notice notice-success inline" style="max-width:44em;margin:1em 0;">
				<p><?php esc_html_e( 'Done. Assistants and search engines are allowed to list your pages again. You can put it back at any time under Settings > Reading.', 'foundash-ai-access-check' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( foundash_discouraged() ) : ?>
			<div class="notice notice-warning inline" style="max-width:44em;margin:1em 0;">
				<p>
					<?php esc_html_e( 'WordPress is currently set to discourage search engines. Since WordPress 5.3 that does not change robots.txt; it puts a noindex tag on your pages, so engines read them and are told not to list them.', 'foundash-ai-access-check' ); ?>
				</p>
				<form method="post" style="margin:0 0 0.5em;">
					<?php wp_nonce_field( 'foundash_allow_indexing_action', 'foundash_allow_nonce' ); ?>
					<button type="submit" name="foundash_allow_indexing" class="button button-primary">
						<?php esc_html_e( 'Allow assistants to list this site', 'foundash-ai-access-check' ); ?>
					</button>
					<a href="<?php echo esc_url( admin_url( 'options-reading.php' ) ); ?>" style="margin-left:1em;"><?php esc_html_e( 'Or change it yourself under Settings > Reading', 'foundash-ai-access-check' ); ?></a>
				</form>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $r['partial'] ) ) : ?>
			<div class="notice notice-warning inline" style="max-width:44em;margin:1em 0;">
				<p><?php esc_html_e( 'This run stopped before every check finished, so some rows below say "Could not test" rather than giving an answer we cannot stand behind. That usually means your site is slow to answer requests from itself. Run it again.', 'foundash-ai-access-check' ); ?></p>
			</div>
		<?php endif; ?>

		<table class="widefat striped" style="max-width:44em;margin-top:1em;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Assistant', 'foundash-ai-access-check' ); ?></th>
					<th><?php esc_html_e( 'What it is for', 'foundash-ai-access-check' ); ?></th>
					<th><?php esc_html_e( 'Can it read your site?', 'foundash-ai-access-check' ); ?></th>
					<th><?php esc_html_e( 'Detail', 'foundash-ai-access-check' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( foundash_crawlers() as $bot => $meta ) : ?>
				<?php
				$code    = isset( $r['crawlers'][ $bot ] ) ? $r['crawlers'][ $bot ] : null;
				$refused = foundash_is_refusal( $code );
				$robots  = isset( $r['robots'][ $bot ] ) ? $r['robots'][ $bot ] : '';

				if ( $robots ) {
					$status = __( 'Told to stay out', 'foundash-ai-access-check' );
				} elseif ( $refused ) {
					$status = __( 'Blocked', 'foundash-ai-access-check' );
				} elseif ( null === $meta['ua'] && ! empty( $r['robots_unread'] ) ) {
					$status = __( 'Could not test', 'foundash-ai-access-check' );
				} elseif ( null === $meta['ua'] ) {
					$status = __( 'Allowed', 'foundash-ai-access-check' );
				} elseif ( null === $code ) {
					$status = __( 'Could not test', 'foundash-ai-access-check' );
				} else {
					$status = __( 'Yes', 'foundash-ai-access-check' );
				}

				if ( null === $meta['ua'] ) {
					if ( ! empty( $r['robots_unread'] ) ) {
						$detail = __( 'robots.txt could not be read', 'foundash-ai-access-check' );
					} else {
						$detail = isset( $meta['note'] ) ? $meta['note'] : __( 'robots.txt only', 'foundash-ai-access-check' );
					}
				} elseif ( null === $code ) {
					$detail = '';
				} else {
					$detail = sprintf( 'HTTP %d', $code );
				}
				if ( $robots ) {
					$detail = $detail ? $detail . ' · ' . $robots : $robots;
				}
				?>
				<tr>
					<td><strong><?php echo esc_html( $meta['label'] ); ?></strong><br>
						<span style="color:#6e6e73;font-size:12px;"><?php echo esc_html( $bot ); ?></span></td>
					<td style="color:#6e6e73;">
						<?php
						echo 'search' === $meta['kind']
							? esc_html__( 'Reading your page when a customer asks', 'foundash-ai-access-check' )
							: esc_html__( 'Collecting pages to train on', 'foundash-ai-access-check' );
						?>
					</td>
					<td><?php echo esc_html( $status ); ?></td>
					<td style="color:#6e6e73;"><?php echo esc_html( $detail ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2 style="margin-top:2em;"><?php esc_html_e( 'What AI finds once it gets in', 'foundash-ai-access-check' ); ?></h2>
		<table class="widefat striped" style="max-width:44em;">
			<tbody>
				<tr>
					<td><?php esc_html_e( 'Structured data on your front page', 'foundash-ai-access-check' ); ?></td>
					<td>
						<?php
						if ( null === $r['schema'] ) {
							esc_html_e( 'Could not check', 'foundash-ai-access-check' );
						} elseif ( empty( $r['schema'] ) ) {
							esc_html_e( 'None found. AI has to guess what you do.', 'foundash-ai-access-check' );
						} else {
							echo esc_html( implode( ', ', $r['schema'] ) );
						}
						?>
					</td>
				</tr>
				<tr>
					<td><?php esc_html_e( 'noindex on your front page', 'foundash-ai-access-check' ); ?></td>
					<td>
						<?php
						if ( 'header' === $r['noindex'] ) {
							esc_html_e( 'Present, in the X-Robots-Tag header your server sends. Engines are told not to list this page.', 'foundash-ai-access-check' );
						} elseif ( $r['noindex'] ) {
							esc_html_e( 'Present. Engines are told not to list this page.', 'foundash-ai-access-check' );
						} else {
							esc_html_e( 'Not present', 'foundash-ai-access-check' );
						}
						?>
					</td>
				</tr>
				<tr>
					<td>llms.txt</td>
					<td><?php echo $r['llms_txt'] ? esc_html__( 'Present', 'foundash-ai-access-check' ) : esc_html__( 'Not present (optional, but some assistants look for it)', 'foundash-ai-access-check' ); ?></td>
				</tr>
				<tr>
					<td><?php esc_html_e( 'Googlebot (control)', 'foundash-ai-access-check' ); ?></td>
					<td>
						<?php
						echo esc_html(
							null === $r['googlebot']
								? __( 'Could not test', 'foundash-ai-access-check' )
								: sprintf( 'HTTP %d', $r['googlebot'] )
						);
						?>
					</td>
				</tr>
			</tbody>
		</table>

		<form method="post" style="margin-top:1.5em;">
			<?php wp_nonce_field( 'foundash_recheck_action', 'foundash_nonce' ); ?>
			<button type="submit" name="foundash_recheck" class="button button-primary">
				<?php esc_html_e( 'Run the check again', 'foundash-ai-access-check' ); ?>
			</button>
			<span style="color:#6e6e73;margin-left:1em;">
				<?php
				$age = max( 0, time() - (int) $r['time'] );
				if ( $age < MINUTE_IN_SECONDS ) {
					esc_html_e( 'Checked just now.', 'foundash-ai-access-check' );
				} else {
					printf(
						/* translators: %s: human-readable time difference */
						esc_html__( 'Last checked %s ago.', 'foundash-ai-access-check' ),
						esc_html( human_time_diff( $r['time'], time() ) )
					);
				}
				?>
			</span>
		</form>

		<p style="margin-top:2em;max-width:38em;">
			<?php esc_html_e( 'This checks whether AI can read your site. It cannot tell you whether ChatGPT names your business when a customer asks.', 'foundash-ai-access-check' ); ?>
			<a href="<?php echo esc_url( 'https://getfoundash.com/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Foundash checks that by hand, and the first check is free.', 'foundash-ai-access-check' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'foundash-ai-access-check' ); ?></span></a>
		</p>

		<p style="color:#6e6e73;max-width:38em;font-size:13px;">
			<?php esc_html_e( 'These requests come from your own server. If your site sits behind a CDN or firewall that your server bypasses when it calls itself, a block at that edge will not show up here. Checking from outside is the only way to be certain.', 'foundash-ai-access-check' ); ?>
		</p>

		<p style="color:#6e6e73;max-width:38em;font-size:13px;">
			<?php esc_html_e( 'This plugin only reads your own site. It sends no data anywhere and requires no account.', 'foundash-ai-access-check' ); ?>
		</p>
	</div>
	<?php
}

/**
 * Clean up after ourselves.
 */
register_deactivation_hook( __FILE__, 'foundash_deactivate' );
function foundash_deactivate() {
	delete_transient( 'foundash_last_result' );
}
