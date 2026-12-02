<?php
/**
 * Plugin Name: Solid Frames Core Images
 * Description: Gibt AVIF/WebP-Varianten von Uploads per <picture> aus (MU-Plugin).
 * Version: 1.0.0
 * Author: Solid Frames
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direkten Dateizugriff blockieren
}

// ==============================================================================
// Erwartet neben jedem Original <datei>.jpg|jpeg|png die Varianten
// <datei>.jpg.avif und <datei>.jpg.webp (Endung wird angehängt, nicht ersetzt).
// Das <img> bleibt unverändert als Fallback; nur wenn die Dateien existieren,
// werden <source>-Einträge davor gesetzt. Das Format steht damit im HTML und
// nicht mehr im Accept-Header (CDNs cachen pro URL, nicht pro Format).
//
// Abschalten: define( 'SF_DISABLE_PICTURE', true ); oder
// add_filter( 'sf_core_picture_enabled', '__return_false' );
// ==============================================================================

/**
 * Wandelt eine Upload-URL in den Dateipfad um. Gibt '' zurück, wenn die URL
 * nicht im Upload-Ordner liegt oder keine JPG/PNG-Datei ist.
 */
function sf_core_picture_path( $url ) {
	static $dirs = null;

	if ( null === $dirs ) {
		$uploads = wp_get_upload_dir();
		$dirs    = array(
			preg_replace( '~^https?:~i', '', trailingslashit( $uploads['baseurl'] ) ),
			trailingslashit( $uploads['basedir'] ),
		);
	}

	$url = preg_replace( '~^https?:~i', '', (string) strtok( (string) $url, '?#' ) );

	if ( 0 !== strpos( $url, $dirs[0] ) || ! preg_match( '~\.(jpe?g|png)$~i', $url ) ) {
		return '';
	}

	$rel = rawurldecode( substr( $url, strlen( $dirs[0] ) ) );

	if ( false !== strpos( $rel, '..' ) ) {
		return '';
	}

	return $dirs[1] . $rel;
}

/**
 * Hängt die Endung an die URL, wenn die Variante auf der Platte liegt.
 * Gibt '' zurück, wenn sie fehlt.
 */
function sf_core_picture_variant( $url, $ext ) {
	static $cache = array();

	$key = $ext . '|' . $url;

	if ( ! isset( $cache[ $key ] ) ) {
		$path          = sf_core_picture_path( $url );
		$cache[ $key ] = '';

		if ( '' !== $path && is_file( $path . '.' . $ext ) ) {
			// Endung vor einem evtl. ?ver=-Anhang einfügen.
			$cache[ $key ] = preg_replace( '~^([^?#]*)~', '$1.' . $ext, $url );
		}
	}

	return $cache[ $key ];
}

/**
 * Baut aus einem srcset (oder einzelner src-URL) das srcset einer Variante.
 * Fehlt die Variante für auch nur einen Eintrag, wird das Format ausgelassen,
 * damit der Browser nie eine Größe ohne passende Datei wählt.
 */
function sf_core_picture_srcset( $srcset, $src, $ext ) {
	if ( '' === trim( (string) $srcset ) ) {
		$variant = sf_core_picture_variant( $src, $ext );
		return $variant;
	}

	$out = array();

	foreach ( preg_split( '~,\s+~', trim( $srcset ) ) as $candidate ) {
		if ( ! preg_match( '~^(\S+)(\s+\S+)?$~', trim( $candidate ), $m ) ) {
			return '';
		}

		$variant = sf_core_picture_variant( $m[1], $ext );

		if ( '' === $variant ) {
			return '';
		}

		$out[] = $variant . ( isset( $m[2] ) ? $m[2] : '' );
	}

	return implode( ', ', $out );
}

/**
 * Setzt <picture> mit <source>-Einträgen um ein einzelnes <img>-Tag.
 */
function sf_core_picture_wrap_img( $img ) {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return $img; // WordPress < 6.2
	}

	$tags = new WP_HTML_Tag_Processor( $img );

	if ( ! $tags->next_tag( 'img' ) ) {
		return $img;
	}

	$src = $tags->get_attribute( 'src' );

	if ( ! is_string( $src ) || '' === $src ) {
		return $img;
	}

	$srcset = $tags->get_attribute( 'srcset' );
	$sizes  = $tags->get_attribute( 'sizes' );
	$srcset = is_string( $srcset ) ? $srcset : '';
	$sizes  = is_string( $sizes ) ? ' sizes="' . esc_attr( $sizes ) . '"' : '';

	$sources = '';

	foreach ( array( 'avif' => 'image/avif', 'webp' => 'image/webp' ) as $ext => $type ) {
		$set = sf_core_picture_srcset( $srcset, $src, $ext );

		if ( '' !== $set ) {
			$sources .= '<source type="' . $type . '" srcset="' . esc_attr( $set ) . '"' . $sizes . '>';
		}
	}

	return '' === $sources ? $img : '<picture>' . $sources . $img . '</picture>';
}

/**
 * Läuft die Ersetzung in diesem Request überhaupt?
 */
function sf_core_picture_active() {
	if ( defined( 'SF_DISABLE_PICTURE' ) && SF_DISABLE_PICTURE ) {
		return false;
	}

	// Admin, Feeds (Reader kennen kein <picture>), REST (Block-Editor) und Bricks-Builder.
	if ( is_admin() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return false;
	}

	foreach ( array( 'bricks_is_builder', 'bricks_is_builder_main', 'bricks_is_builder_iframe' ) as $fn ) {
		if ( function_exists( $fn ) && $fn() ) {
			return false;
		}
	}

	return (bool) apply_filters( 'sf_core_picture_enabled', true );
}

// Einzelbilder (Beitragsbilder, Bricks-Bild-Element, wp_get_attachment_image()).
add_filter( 'wp_get_attachment_image', function( $html ) {
	return sf_core_picture_active() ? sf_core_picture_wrap_img( $html ) : $html;
}, 20 );

// Bilder im Inhalt. Nach wp_filter_content_tags (Priorität 12), damit srcset/sizes
// schon gesetzt sind. Vorhandene <picture>-Blöcke (z. B. aus dem Filter oben, wenn
// ein Shortcode ein Bild ausgibt) bleiben unberührt.
add_filter( 'the_content', function( $content ) {
	if ( ! sf_core_picture_active() || false === stripos( $content, '<img' ) ) {
		return $content;
	}

	$out = preg_replace_callback(
		'~<picture\b.*?</picture>|<img\b[^>]*>~is',
		function( $m ) {
			return 0 === stripos( $m[0], '<picture' ) ? $m[0] : sf_core_picture_wrap_img( $m[0] );
		},
		$content
	);
	// Bei Regex-Fehler (z. B. Backtrack-Limit bei <picture> ohne </picture>) liefert
	// preg_replace_callback null. Dann den Inhalt unveraendert lassen statt leeren (Fund 1).
	return null === $out ? $content : $out;
}, 13 );
