<?php
/**
 * Plugin Name: Solid Frames Cache
 * Description: Leert nach Aenderungen erst Varnish, dann Cloudflare (MU-Plugin, SOL-196).
 * Version: 0.1.0
 * Author: Solid Frames
 *
 * Konfiguration in wp-config.php (NIE ins Repo, das Repo ist oeffentlich):
 *
 *   define( 'SF_CF_ZONE_ID', '<32 Zeichen>' );
 *   define( 'SF_CF_API_TOKEN', '<Token>' );   // nur Berechtigung "Zone > Cache Purge"
 *
 * Optional:
 *
 *   define( 'SF_CACHE_DISABLE', true );       // Plugin komplett aus
 *   define( 'SF_CACHE_LOG', true );           // auch Erfolge ins error_log schreiben
 *   define( 'SF_VARNISH_SETTINGS', '/home/<benutzer>/.varnish-cache/settings.json' );
 *
 * Ohne Cloudflare-Konstanten wird nur Varnish geleert. Varnish-Server und Tag-Praefix
 * kommen aus derselben Datei, die auch das Plugin "CLP Varnish Cache" liest.
 *
 * Ablauf: Hooks sammeln nur, was zu leeren ist. Am Ende des Requests (shutdown) wird
 * einmal geleert:
 *   1. Varnish: ganze Site (Host + Tag-Praefix), lokal und billig.
 *   2. Cloudflare: geaenderte URLs sofort (Limit 800 URLs/s), danach alle HTML-Seiten
 *      ueber das Cache-Tag "sf-html" (Limit 5/min fuer das ganze Konto, deshalb hoechstens
 *      einmal pro Minute und Site, sonst per WP-Cron nachgeholt). Bei Theme-, Plugin-
 *      und Core-Updates und Bricks-Styles wird bei Cloudflare alles geleert (CSS/JS).
 * Fehler werden protokolliert, der Request laeuft immer weiter.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direkten Dateizugriff blockieren
}

if ( defined( 'SF_CACHE_DISABLE' ) && SF_CACHE_DISABLE ) {
	return;
}

/**
 * Sammelt Purge-Auftraege eines Requests und fuehrt sie am Ende aus.
 */
final class SF_Cache {

	const VERSION     = '0.1.0';
	const HTML_TAG    = 'sf-html';
	const CRON_HOOK   = 'sf_cache_cf_deferred';
	const OPT_CF_LAST = 'sf_cache_cf_last_site_purge';
	const OPT_LOG     = 'sf_cache_log';
	const CF_INTERVAL = 60;  // Sekunden zwischen zwei Site-Purges bei Cloudflare
	const MAX_URLS    = 300; // darueber nur noch Site-Purge

	/** @var array<string,bool> */
	private static $urls = [];
	/** @var bool Varnish komplett + Cloudflare HTML-Tag */
	private static $site = false;
	/** @var bool Varnish komplett + Cloudflare alles */
	private static $everything = false;
	/** @var string[] */
	private static $reasons = [];
	/** @var bool */
	private static $registered = false;

	// -------------------------------------------------------------------------
	// Auftraege sammeln
	// -------------------------------------------------------------------------

	/**
	 * Einzelne URLs bei Cloudflare leeren (Varnish wird dafuer nicht angefasst).
	 *
	 * @param string[] $urls   Absolute URLs.
	 * @param string   $reason Grund fuers Protokoll.
	 */
	public static function queue_urls( array $urls, $reason ) {
		foreach ( $urls as $url ) {
			if ( is_string( $url ) && '' !== $url ) {
				self::$urls[ $url ] = true;
			}
		}
		self::note( $reason );
	}

	/**
	 * Ganze Site: Varnish komplett, Cloudflare alle HTML-Seiten.
	 *
	 * @param string $reason Grund fuers Protokoll.
	 */
	public static function queue_site( $reason ) {
		self::$site = true;
		self::note( $reason );
	}

	/**
	 * Alles: Varnish komplett, Cloudflare alles (auch CSS, JS, Bilder).
	 *
	 * @param string $reason Grund fuers Protokoll.
	 */
	public static function queue_everything( $reason ) {
		self::$everything = true;
		self::note( $reason );
	}

	private static function note( $reason ) {
		self::$reasons[ (string) $reason ] = true;
		if ( ! self::$registered ) {
			self::$registered = true;
			add_action( 'shutdown', [ __CLASS__, 'flush' ], 100 );
		}
	}

	// -------------------------------------------------------------------------
	// Ausfuehren
	// -------------------------------------------------------------------------

	/**
	 * Fuehrt alle gesammelten Auftraege aus. Laeuft auf "shutdown", WP-CLI ruft es direkt.
	 *
	 * @param bool $force Cloudflare-Drosselung ignorieren (WP-CLI --force).
	 * @return string[] Ergebniszeilen.
	 */
	public static function flush( $force = false ) {
		$force = ( true === $force );
		$lines = [];
		if ( ! self::$site && ! self::$everything && empty( self::$urls ) ) {
			return $lines;
		}

		$reasons = implode( ', ', array_keys( self::$reasons ) );
		$queued  = self::$urls;
		$urls    = array_keys( self::$urls );
		$site    = self::$site;
		$all     = self::$everything;

		self::$urls       = [];
		self::$site       = false;
		self::$everything = false;
		self::$reasons    = [];

		// 1. Varnish (immer zuerst, sonst holt Cloudflare die alte Seite aus Varnish).
		if ( $site || $all ) {
			$lines[] = self::varnish_purge_site();
		} elseif ( ! empty( $urls ) ) {
			$lines[] = self::varnish_purge_urls( $urls );
		}

		// 2. Cloudflare.
		if ( ! self::cf_configured() ) {
			$lines[] = 'Cloudflare: nicht konfiguriert (SF_CF_ZONE_ID/SF_CF_API_TOKEN fehlen), uebersprungen';
		} else {
			if ( ! $all && ! empty( $urls ) ) {
				$urls = self::filter_urls( $urls );
				if ( count( $urls ) > self::MAX_URLS ) {
					$site    = true;
					$lines[] = 'Cloudflare: ' . count( $urls ) . ' URLs, stattdessen Site-Purge';
				} elseif ( ! empty( $urls ) ) {
					$lines[] = self::cf_purge_files( $urls );
				}
			}
			if ( $all ) {
				$lines[] = self::cf_site_purge( 'everything', $force );
			} elseif ( $site ) {
				$lines[] = self::cf_site_purge( 'tag', $force );
			}
		}

		$listed = array_slice( array_keys( $queued ), 0, 10 );
		$more   = count( $queued ) - count( $listed );
		$detail = empty( $listed ) ? '' : ' | URLs: ' . implode( ' ', $listed ) . ( $more > 0 ? ' (+' . $more . ')' : '' );
		self::log( '[' . $reasons . '] ' . implode( ' | ', $lines ) . $detail, false );
		return $lines;
	}

	/**
	 * Cloudflare-Site-Purge mit Drosselung (Konto-Limit 5/min fuer Tag/Host/alles).
	 *
	 * @param string $mode  'tag' oder 'everything'.
	 * @param bool   $force Drosselung ignorieren.
	 */
	private static function cf_site_purge( $mode, $force ) {
		$last = (int) get_option( self::OPT_CF_LAST, 0 );
		$wait = $last + self::CF_INTERVAL - time();
		if ( ! $force && $wait > 0 ) {
			self::schedule( $mode, $wait );
			return 'Cloudflare ' . $mode . ': gedrosselt, in ' . $wait . ' s per Cron';
		}
		update_option( self::OPT_CF_LAST, time(), false );

		$body = ( 'everything' === $mode ) ? [ 'purge_everything' => true ] : [ 'tags' => [ self::HTML_TAG ] ];
		$res  = self::cf_request( $body );
		if ( 429 === $res['code'] ) {
			self::schedule( $mode, self::CF_INTERVAL );
			return 'Cloudflare ' . $mode . ': Limit erreicht (429), in ' . self::CF_INTERVAL . ' s per Cron';
		}
		return 'Cloudflare ' . $mode . ': ' . $res['msg'];
	}

	private static function schedule( $mode, $delay ) {
		// "everything" schliesst "tag" ein; beide getrennt zu planen schadet nicht.
		if ( ! wp_next_scheduled( self::CRON_HOOK, [ $mode ] ) ) {
			wp_schedule_single_event( time() + max( 1, (int) $delay ), self::CRON_HOOK, [ $mode ] );
		}
	}

	/**
	 * WP-Cron: nachgeholter Cloudflare-Site-Purge.
	 *
	 * @param string $mode 'tag' oder 'everything'.
	 */
	public static function cron( $mode ) {
		$mode = ( 'everything' === $mode ) ? 'everything' : 'tag';
		if ( self::cf_configured() ) {
			self::log( '[cron] ' . self::cf_site_purge( $mode, false ), false );
		}
	}

	// -------------------------------------------------------------------------
	// Varnish
	// -------------------------------------------------------------------------

	/**
	 * Einstellungen des CloudPanel-Varnish (dieselbe Datei wie beim Plugin "CLP Varnish Cache").
	 *
	 * @return array{enabled:bool,server:string,prefix:string,file:string}
	 */
	public static function varnish_settings() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$file = defined( 'SF_VARNISH_SETTINGS' ) ? (string) SF_VARNISH_SETTINGS : '';
		if ( '' === $file ) {
			$home = (string) getenv( 'HOME' );
			if ( '' === $home && function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
				$pw   = posix_getpwuid( posix_geteuid() );
				$home = isset( $pw['dir'] ) ? (string) $pw['dir'] : '';
			}
			$file = ( '' !== $home ) ? rtrim( $home, '/' ) . '/.varnish-cache/settings.json' : '';
		}
		$data = [];
		if ( '' !== $file && is_readable( $file ) ) {
			$json = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- lokale Datei
			$data = is_string( $json ) ? json_decode( $json, true ) : [];
			$data = is_array( $data ) ? $data : [];
		}
		$server = isset( $data['server'] ) ? (string) $data['server'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9.\-\[\]:]+$/', $server ) ) {
			$server = '';
		}
		$cache = [
			'enabled' => ! empty( $data['enabled'] ) && '' !== $server,
			'server'  => $server,
			'prefix'  => isset( $data['cacheTagPrefix'] ) ? (string) $data['cacheTagPrefix'] : '',
			'file'    => $file,
		];
		return $cache;
	}

	private static function varnish_purge_site() {
		$s = self::varnish_settings();
		if ( ! $s['enabled'] ) {
			return 'Varnish: aus oder nicht gefunden (' . ( '' !== $s['file'] ? $s['file'] : 'kein HOME' ) . ')';
		}
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$parts = [];
		// Wie "CLP Varnish Cache": einmal nach Host, einmal nach Tag-Praefix.
		if ( '' !== $host ) {
			$parts[] = 'Host ' . self::varnish_request( [ 'Host' => $host ] );
		}
		if ( '' !== $s['prefix'] ) {
			$parts[] = 'Tag ' . self::varnish_request( [ 'X-Cache-Tags' => $s['prefix'] ] );
		}
		return 'Varnish: ' . implode( ', ', $parts );
	}

	private static function varnish_purge_urls( array $urls ) {
		if ( ! self::varnish_settings()['enabled'] ) {
			return 'Varnish: aus oder nicht gefunden';
		}
		$ok   = 0;
		$urls = array_slice( self::filter_urls( $urls ), 0, 50 );
		foreach ( $urls as $url ) {
			$p    = wp_parse_url( $url );
			$path = ( isset( $p['path'] ) ? $p['path'] : '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
			if ( 'ok' === self::varnish_request( [ 'Host' => $p['host'] ], $path ) ) {
				++$ok;
			}
		}
		return 'Varnish URLs: ' . $ok . '/' . count( $urls ) . ' ok';
	}

	private static function varnish_request( array $headers, $path = '/' ) {
		$res  = wp_remote_request(
			'http://' . self::varnish_settings()['server'] . $path,
			[
				'method'      => 'PURGE',
				'headers'     => $headers,
				'timeout'     => 3,
				'redirection' => 0,
			]
		);
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$err = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code;
			self::log( 'Varnish-Purge fehlgeschlagen: ' . $err, true );
			return 'FEHLER (' . $err . ')';
		}
		return 'ok';
	}

	// -------------------------------------------------------------------------
	// Cloudflare
	// -------------------------------------------------------------------------

	public static function cf_configured() {
		return defined( 'SF_CF_ZONE_ID' ) && defined( 'SF_CF_API_TOKEN' )
			&& preg_match( '/^[a-f0-9]{32}$/', (string) SF_CF_ZONE_ID )
			&& '' !== (string) SF_CF_API_TOKEN;
	}

	private static function cf_purge_files( array $urls ) {
		$ok = 0;
		foreach ( array_chunk( $urls, 30 ) as $chunk ) {
			$res = self::cf_request( [ 'files' => array_values( $chunk ) ] );
			if ( $res['ok'] ) {
				$ok += count( $chunk );
			}
		}
		return 'Cloudflare URLs: ' . $ok . '/' . count( $urls ) . ' ok';
	}

	/**
	 * @return array{ok:bool,code:int,msg:string}
	 */
	private static function cf_request( array $body ) {
		$res = wp_remote_post(
			'https://api.cloudflare.com/client/v4/zones/' . SF_CF_ZONE_ID . '/purge_cache',
			[
				'timeout' => 8,
				'headers' => [
					'Authorization' => 'Bearer ' . SF_CF_API_TOKEN,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		if ( is_wp_error( $res ) ) {
			self::log( 'Cloudflare-Purge fehlgeschlagen: ' . $res->get_error_message(), true );
			return [
				'ok'   => false,
				'code' => 0,
				'msg'  => 'FEHLER (' . $res->get_error_message() . ')',
			];
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$ok   = ( 200 === $code && is_array( $data ) && ! empty( $data['success'] ) );
		if ( $ok ) {
			return [
				'ok'   => true,
				'code' => $code,
				'msg'  => 'ok',
			];
		}
		$err = 'HTTP ' . $code;
		if ( is_array( $data ) && ! empty( $data['errors'][0]['message'] ) ) {
			$err .= ' ' . (int) $data['errors'][0]['code'] . ' ' . sanitize_text_field( $data['errors'][0]['message'] );
		}
		self::log( 'Cloudflare-Purge fehlgeschlagen: ' . $err, true );
		return [
			'ok'   => false,
			'code' => $code,
			'msg'  => 'FEHLER (' . $err . ')',
		];
	}

	/**
	 * Nur URLs dieser Site, nur https (Always Use HTTPS), ohne Fragment, ohne Duplikate.
	 */
	private static function filter_urls( array $urls ) {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out  = [];
		foreach ( $urls as $url ) {
			$p = wp_parse_url( $url );
			if ( empty( $p['host'] ) || strtolower( $p['host'] ) !== $host ) {
				continue;
			}
			$clean = 'https://' . $p['host'] . ( isset( $p['path'] ) ? $p['path'] : '/' )
				. ( isset( $p['query'] ) ? '?' . $p['query'] : '' );

			$out[ $clean ] = true;
		}
		return array_keys( $out );
	}

	// -------------------------------------------------------------------------
	// Protokoll
	// -------------------------------------------------------------------------

	/**
	 * @param string $msg   Nachricht.
	 * @param bool   $error Fehler werden immer ins error_log geschrieben, Erfolge nur mit SF_CACHE_LOG.
	 */
	public static function log( $msg, $error ) {
		if ( $error || ( defined( 'SF_CACHE_LOG' ) && SF_CACHE_LOG ) ) {
			error_log( '[sf-cache] ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- bewusstes Betriebsprotokoll
		}
		if ( ! $error ) {
			$log = get_option( self::OPT_LOG, [] );
			$log = is_array( $log ) ? $log : [];
			array_unshift( $log, gmdate( 'Y-m-d H:i:s' ) . ' UTC ' . $msg );
			update_option( self::OPT_LOG, array_slice( $log, 0, 20 ), false );
		}
	}

	// -------------------------------------------------------------------------
	// Hilfen
	// -------------------------------------------------------------------------

	/**
	 * Oeffentliche URLs eines Beitrags (nur wenn er veroeffentlicht ist).
	 *
	 * @param WP_Post $post Beitrag.
	 * @return string[]
	 */
	public static function post_urls( $post ) {
		$urls = [];
		if ( 'publish' === get_post_status( $post ) ) {
			$urls[] = get_permalink( $post );
		}
		$urls[] = home_url( '/' );

		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive ) {
			$urls[] = $archive;
		}
		/**
		 * Weitere URLs, die bei Aenderung dieses Beitrags geleert werden.
		 *
		 * @param string[] $urls URLs.
		 * @param WP_Post  $post Beitrag.
		 */
		return (array) apply_filters( 'sf_cache_post_urls', array_filter( $urls ), $post );
	}

	/**
	 * URL der Bricks-CSS-Datei eines Beitrags (nur bei CSS-Ladeart "External files" in Gebrauch).
	 *
	 * @param int $post_id Beitrags-ID.
	 */
	public static function bricks_css_url( $post_id ) {
		$dir = wp_upload_dir( null, false );
		return empty( $dir['baseurl'] ) ? '' : $dir['baseurl'] . '/bricks/css/post-' . (int) $post_id . '.min.css';
	}

	/**
	 * Laeuft der Request in einem Kontext, in dem gespeichert wird (Admin, AJAX, REST,
	 * WP-CLI, Cron)? Schuetzt davor, dass Besucheraufrufe Purges ausloesen, falls ein
	 * Plugin beim Ausliefern Meta oder Optionen schreibt.
	 */
	public static function write_context() {
		return is_admin() || wp_doing_ajax() || wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Ist der Beitrag fuer Besucher sichtbar (Beitragstyp oeffentlich, keine Revision)?
	 *
	 * @param WP_Post $post Beitrag.
	 */
	public static function post_relevant( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( wp_is_post_autosave( $post ) || wp_is_post_revision( $post ) ) {
			return false;
		}
		return is_post_type_viewable( $post->post_type );
	}
}

// =============================================================================
// Hooks: Inhalte
// =============================================================================

// Alte URL merken, bevor ein veroeffentlichter Beitrag geaendert, verschoben oder geloescht
// wird (Slug-Aenderung, Zurueckziehen, Papierkorb).
$sf_cache_old_url = function( $post_id ) {
	$post = get_post( $post_id );
	if ( SF_Cache::post_relevant( $post ) && 'publish' === $post->post_status ) {
		SF_Cache::queue_urls( [ get_permalink( $post ) ], 'alte URL' );
	}
};
add_action( 'pre_post_update', $sf_cache_old_url, 10, 1 );
add_action( 'wp_trash_post', $sf_cache_old_url, 10, 1 );
add_action( 'before_delete_post', $sf_cache_old_url, 10, 1 );

// Veroeffentlichen, Bearbeiten, Zurueckziehen (auch per REST, WP-CLI, Cron fuer geplante Beitraege).
add_action( 'transition_post_status', function( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
		return;
	}
	if ( $post instanceof WP_Post && 'bricks_template' === $post->post_type ) {
		SF_Cache::queue_site( 'Bricks-Template ' . $post->ID );
		return;
	}
	if ( ! SF_Cache::post_relevant( $post ) ) {
		return;
	}
	SF_Cache::queue_urls( SF_Cache::post_urls( $post ), 'Beitrag ' . $post->ID );
	SF_Cache::queue_site( 'Beitrag ' . $post->ID );
}, 10, 3 );

// Bricks-Builder speichert Inhalte als Post-Meta (_bricks_page_content_2 usw.), oft ohne save_post.
$sf_cache_bricks_meta = function( $meta_id, $object_id, $meta_key ) {
	if ( ! is_string( $meta_key ) || 0 !== strpos( $meta_key, '_bricks_page_' ) || ! SF_Cache::write_context() ) {
		return;
	}
	$post = get_post( $object_id );
	if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
		return;
	}
	$css = SF_Cache::bricks_css_url( $post->ID );
	if ( 'bricks_template' === $post->post_type ) {
		SF_Cache::queue_urls( [ $css ], 'Bricks-Template ' . $post->ID );
		SF_Cache::queue_site( 'Bricks-Template ' . $post->ID );
		return;
	}
	if ( ! SF_Cache::post_relevant( $post ) ) {
		return;
	}
	SF_Cache::queue_urls( array_merge( SF_Cache::post_urls( $post ), [ $css ] ), 'Bricks ' . $post->ID );
	SF_Cache::queue_site( 'Bricks ' . $post->ID );
};
add_action( 'added_post_meta', $sf_cache_bricks_meta, 10, 3 );
add_action( 'updated_post_meta', $sf_cache_bricks_meta, 10, 3 );
add_action( 'deleted_post_meta', $sf_cache_bricks_meta, 10, 3 );

// Medien loeschen: Bilddateien bei Cloudflare leeren (Varnish cacht keine Dateien).
add_action( 'delete_attachment', function( $post_id ) {
	$urls = [ wp_get_attachment_url( $post_id ) ];
	$meta = wp_get_attachment_metadata( $post_id );
	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_string( $urls[0] ) ) {
		$base = trailingslashit( dirname( $urls[0] ) );
		foreach ( $meta['sizes'] as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$urls[] = $base . $size['file'];
			}
		}
	}
	SF_Cache::queue_urls( array_filter( $urls, 'is_string' ), 'Medium ' . $post_id );
} );

// Kategorien, Schlagwoerter usw.
$sf_cache_term = function( $term_id, $tt_id = 0, $taxonomy = '' ) {
	$link = get_term_link( (int) $term_id, (string) $taxonomy );
	if ( is_string( $link ) ) {
		SF_Cache::queue_urls( [ $link ], 'Begriff ' . $term_id );
	}
	SF_Cache::queue_site( 'Begriff ' . $term_id );
};
add_action( 'edited_term', $sf_cache_term, 10, 3 );
add_action( 'pre_delete_term', function( $term_id, $taxonomy ) use ( $sf_cache_term ) {
	$sf_cache_term( $term_id, 0, $taxonomy );
}, 10, 2 );

// Kommentare (freigeschaltet oder Freigabe zurueckgenommen).
$sf_cache_comment = function( $comment ) {
	$comment = get_comment( $comment );
	if ( $comment && ! empty( $comment->comment_post_ID ) ) {
		$post = get_post( (int) $comment->comment_post_ID );
		if ( SF_Cache::post_relevant( $post ) ) {
			SF_Cache::queue_urls( [ get_permalink( $post ) ], 'Kommentar' );
			SF_Cache::queue_site( 'Kommentar' );
		}
	}
};
add_action( 'transition_comment_status', function( $new_status, $old_status, $comment ) use ( $sf_cache_comment ) {
	if ( $new_status !== $old_status && ( 'approved' === $new_status || 'approved' === $old_status ) ) {
		$sf_cache_comment( $comment );
	}
}, 10, 3 );
add_action( 'comment_post', function( $comment_id, $approved ) use ( $sf_cache_comment ) {
	if ( 1 === $approved || '1' === $approved ) {
		$sf_cache_comment( $comment_id );
	}
}, 10, 2 );

// =============================================================================
// Hooks: ganze Site
// =============================================================================

add_action( 'wp_update_nav_menu', function() {
	SF_Cache::queue_site( 'Menue' );
} );
add_action( 'wp_delete_nav_menu', function() {
	SF_Cache::queue_site( 'Menue' );
} );

// Optionen, die auf allen Seiten sichtbar sind.
add_action( 'updated_option', function( $option ) {
	if ( ! SF_Cache::write_context() ) {
		return;
	}
	/**
	 * Optionen, deren Aenderung Varnish und alle HTML-Seiten bei Cloudflare leert.
	 *
	 * @param string[] $options Optionsnamen.
	 */
	$site = (array) apply_filters( 'sf_cache_site_options', [
		'blogname',
		'blogdescription',
		'permalink_structure',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'site_icon',
		'autodescription-site-settings', // The SEO Framework
		'polylang',
		'bricks_global_settings',
	] );
	/**
	 * Optionen, die CSS erzeugen: leeren bei Cloudflare alles.
	 *
	 * @param string[] $options Optionsnamen.
	 */
	$all = (array) apply_filters( 'sf_cache_everything_options', [
		'bricks_theme_styles',
		'bricks_global_classes',
		'bricks_color_palette',
		'bricks_global_variables',
	] );
	if ( in_array( $option, $all, true ) ) {
		SF_Cache::queue_everything( 'Option ' . $option );
	} elseif ( in_array( $option, $site, true ) ) {
		SF_Cache::queue_site( 'Option ' . $option );
	}
} );

// Theme, Plugins, Core: CSS/JS koennen sich aendern, deshalb bei Cloudflare alles.
add_action( 'switch_theme', function() {
	SF_Cache::queue_everything( 'Theme gewechselt' );
} );
add_action( 'customize_save_after', function() {
	SF_Cache::queue_everything( 'Customizer' );
} );
add_action( 'activated_plugin', function() {
	SF_Cache::queue_everything( 'Plugin aktiviert' );
} );
add_action( 'deactivated_plugin', function() {
	SF_Cache::queue_everything( 'Plugin deaktiviert' );
} );
add_action( 'upgrader_process_complete', function( $upgrader, $options ) {
	if ( isset( $options['action'], $options['type'] ) && 'update' === $options['action']
		&& in_array( $options['type'], [ 'plugin', 'theme', 'core', 'translation' ], true ) ) {
		SF_Cache::queue_everything( 'Update ' . $options['type'] );
	}
}, 10, 2 );

// Schnittstelle fuer andere Plugins (z. B. sf-redirects):
// do_action( 'sf_cache_purge_site' ); do_action( 'sf_cache_purge_urls', [ $url ] );
add_action( 'sf_cache_purge_site', function() {
	SF_Cache::queue_site( 'extern' );
} );
add_action( 'sf_cache_purge_everything', function() {
	SF_Cache::queue_everything( 'extern' );
} );
add_action( 'sf_cache_purge_urls', function( $urls ) {
	SF_Cache::queue_urls( (array) $urls, 'extern' );
} );

add_action( SF_Cache::CRON_HOOK, [ 'SF_Cache', 'cron' ] );

// =============================================================================
// Cache-Tag fuer Cloudflare: alle HTML-Seiten fuer Gaeste tragen "sf-html", damit
// Cloudflare nur HTML leeren kann (Bilder, CSS und Schriften bleiben im Cache).
// Cloudflare entfernt den Header, bevor die Antwort den Besucher erreicht.
// =============================================================================

add_action( 'send_headers', function() {
	if ( ! headers_sent() && ! is_user_logged_in() ) {
		header( 'Cache-Tag: ' . SF_Cache::HTML_TAG, false );
	}
} );

// =============================================================================
// Bedienung: Button in der Admin-Leiste (nur Administratoren)
// =============================================================================

add_action( 'admin_bar_menu', function( $bar ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$bar->add_node( [
		'id'    => 'sf-cache-purge',
		'title' => 'Cache leeren',
		'href'  => wp_nonce_url( admin_url( 'admin-post.php?action=sf_cache_purge' ), 'sf_cache_purge' ),
		'meta'  => [ 'title' => 'Varnish und Cloudflare komplett leeren' ],
	] );
}, 100 );

add_action( 'admin_post_sf_cache_purge', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'sf_cache_purge' );
	SF_Cache::queue_everything( 'Button' );
	$lines = SF_Cache::flush( true ); // bewusster Klick: Drosselung ignorieren
	set_transient( 'sf_cache_notice_' . get_current_user_id(), implode( ' | ', $lines ), 60 );
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : admin_url() );
	exit;
} );

add_action( 'admin_notices', function() {
	$key = 'sf_cache_notice_' . get_current_user_id();
	$msg = get_transient( $key );
	if ( is_string( $msg ) && '' !== $msg ) {
		delete_transient( $key );
		echo '<div class="notice notice-info is-dismissible"><p><strong>Cache:</strong> ' . esc_html( $msg ) . '</p></div>';
	}
} );

// =============================================================================
// WP-CLI: wp sf-cache status | wp sf-cache purge [<url>...] [--all] [--force]
// =============================================================================

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'sf-cache', new class() {

		/**
		 * Zeigt Konfiguration und die letzten Purges.
		 */
		public function status() {
			$v = SF_Cache::varnish_settings();
			WP_CLI::line( 'Version:    ' . SF_Cache::VERSION );
			WP_CLI::line( 'Varnish:    ' . ( $v['enabled'] ? 'an, ' . $v['server'] . ', Praefix "' . $v['prefix'] . '"' : 'aus/nicht gefunden' ) . ' (' . $v['file'] . ')' );
			WP_CLI::line( 'Cloudflare: ' . ( SF_Cache::cf_configured() ? 'konfiguriert' : 'NICHT konfiguriert' ) );
			$next = wp_next_scheduled( SF_Cache::CRON_HOOK, [ 'tag' ] );
			WP_CLI::line( 'Geplant:    ' . ( $next ? gmdate( 'H:i:s', $next ) . ' UTC' : '-' ) );
			$log = get_option( SF_Cache::OPT_LOG, [] );
			WP_CLI::line( 'Letzte Purges:' );
			foreach ( is_array( $log ) ? $log : [] as $line ) {
				WP_CLI::line( '  ' . $line );
			}
		}

		/**
		 * Leert den Cache.
		 *
		 * ## OPTIONS
		 *
		 * [<url>...]
		 * : Nur diese URLs bei Cloudflare leeren.
		 *
		 * [--all]
		 * : Bei Cloudflare alles leeren statt nur HTML.
		 *
		 * [--force]
		 * : Drosselung (1 Site-Purge pro Minute) ignorieren.
		 *
		 * @param array $args       URLs.
		 * @param array $assoc_args Schalter.
		 */
		public function purge( $args, $assoc_args ) {
			if ( ! empty( $args ) ) {
				SF_Cache::queue_urls( $args, 'WP-CLI' );
			} elseif ( ! empty( $assoc_args['all'] ) ) {
				SF_Cache::queue_everything( 'WP-CLI' );
			} else {
				SF_Cache::queue_site( 'WP-CLI' );
			}
			foreach ( SF_Cache::flush( ! empty( $assoc_args['force'] ) ) as $line ) {
				WP_CLI::line( $line );
			}
		}
	} );
}
