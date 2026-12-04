<?php
/**
 * Extracts internal links from strings (HTML or plain URL) and nested arrays
 * (serialized meta such as Bricks `_bricks_page_content_2` or Meta Box groups).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Extractor {

	const URL_KEYS = array( 'url', 'link', 'href', 'src', 'full', 'permalink' );

	/**
	 * Keys never read or rewritten: Bricks "Code" element content is protected by a code
	 * signature (editing it would stop the element from rendering), and custom CSS/JS.
	 */
	const SKIP_KEYS = array( 'code', 'signature', 'javascriptCode', 'cssCode', 'customCss', 'customScriptsHeader', 'customScriptsBodyHeader', 'customScriptsBodyFooter' );

	public static function skip_key( $k ) {
		return is_string( $k ) && in_array( $k, self::SKIP_KEYS, true );
	}

	/**
	 * @param mixed  $value Raw value (string, or array from maybe_unserialize).
	 * @param string $field Field / meta key name.
	 * @return array[] Each: raw, tag (a|img|plain), anchor, parsed.
	 */
	public static function from_value( $value, $field = '' ) {
		$out = array();
		self::walk( $value, '', '', $out, $field );
		return $out;
	}

	private static function walk( $node, $parent_key, $ctx, array &$out, $field ) {
		if ( is_array( $node ) ) {
			// Bricks element: { id, name, settings: {...} }.
			if ( isset( $node['name'], $node['settings'] ) && is_string( $node['name'] ) && is_array( $node['settings'] ) ) {
				$ctx = 'Bricks · ' . $node['name'];
				foreach ( array( 'text', 'title', 'label', 'content' ) as $tk ) {
					if ( ! empty( $node['settings'][ $tk ] ) && is_string( $node['settings'][ $tk ] ) ) {
						$ctx .= ': ' . self::shorten( wp_strip_all_tags( $node['settings'][ $tk ] ), 80 );
						break;
					}
				}
			}
			foreach ( $node as $k => $v ) {
				// Bricks image arrays repeat the same URL in "full" and "url".
				if ( 'full' === $k && isset( $node['url'] ) && $node['url'] === $v ) {
					continue;
				}
				if ( self::skip_key( $k ) ) {
					continue;
				}
				self::walk( $v, (string) $k, $ctx, $out, $field );
			}
			return;
		}
		if ( $node instanceof stdClass ) {
			foreach ( get_object_vars( $node ) as $k => $v ) {
				self::walk( $v, (string) $k, $ctx, $out, $field );
			}
			return;
		}
		if ( is_string( $node ) && '' !== $node ) {
			self::from_string( $node, $parent_key, $ctx, $out, $field );
		}
	}

	private static function from_string( $s, $parent_key, $ctx, array &$out, $field ) {
		$scan_images = (bool) VLM_Settings::get( 'scan_images' );

		if ( strpos( $s, '<' ) !== false ) {
			if ( preg_match_all( '#<a\b([^>]*)>(.*?)</a\s*>#is', $s, $mm, PREG_SET_ORDER ) ) {
				foreach ( $mm as $m ) {
					$href = self::get_attr( $m[1], 'href' );
					if ( null === $href ) {
						continue;
					}
					$parsed = VLM_URL::parse( $href, true );
					if ( ! $parsed ) {
						continue;
					}
					$anchor = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $m[2] ) ) );
					if ( '' === $anchor && preg_match( '#<img\b[^>]*>#i', $m[2], $im ) ) {
						$alt    = self::get_attr( $im[0], 'alt' );
						$anchor = '[ảnh] ' . ( $alt ? $alt : '' );
					}
					$out[] = array(
						'raw'    => $href,
						'tag'    => 'a',
						'anchor' => self::shorten( $anchor ? $anchor : $ctx, 250 ),
						'parsed' => $parsed,
					);
				}
			}
			if ( $scan_images && preg_match_all( '#<img\b[^>]*>#is', $s, $mm ) ) {
				foreach ( $mm[0] as $tag ) {
					$src = self::get_attr( $tag, 'src' );
					if ( null === $src ) {
						continue;
					}
					$parsed = VLM_URL::parse( $src, true );
					if ( ! $parsed ) {
						continue;
					}
					$alt   = self::get_attr( $tag, 'alt' );
					$out[] = array(
						'raw'    => $src,
						'tag'    => 'img',
						'anchor' => self::shorten( $alt ? $alt : $ctx, 250 ),
						'parsed' => $parsed,
					);
				}
			}
			return;
		}

		// Plain value: the whole string must be one URL.
		$t = trim( $s );
		if ( '' === $t || preg_match( '/\s/', $t ) ) {
			return;
		}
		$allow_relative = in_array( strtolower( $parent_key ), self::URL_KEYS, true ) || preg_match( '/url|link/i', $field );
		$parsed         = VLM_URL::parse( $t, (bool) $allow_relative );
		if ( ! $parsed ) {
			return;
		}
		$tag = $parsed['is_image'] ? 'img' : 'plain';
		if ( 'img' === $tag && ! $scan_images ) {
			return;
		}
		$out[] = array(
			'raw'    => $t,
			'tag'    => $tag,
			'anchor' => self::shorten( $ctx, 250 ),
			'parsed' => $parsed,
		);
	}

	/** Read an attribute value from a tag / attribute string. Returns null if absent. */
	public static function get_attr( $tag, $name ) {
		if ( preg_match( '/(?:^|[\s"\'])' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $tag, $m ) ) {
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				return $m[3];
			}
			if ( isset( $m[2] ) && '' !== $m[2] ) {
				return $m[2];
			}
			return isset( $m[1] ) ? $m[1] : '';
		}
		return null;
	}

	public static function shorten( $s, $len ) {
		$s = trim( (string) $s );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $s ) > $len ) {
			return mb_substr( $s, 0, $len - 1 ) . '…';
		}
		return $s;
	}
}
