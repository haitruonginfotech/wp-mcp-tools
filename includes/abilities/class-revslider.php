<?php
/**
 * Slider Revolution (v7): read sliders, slides and layers; change layer text, images and links, slide and slider settings.
 *
 * Slider Revolution 7 keeps a slider in two tables: revslider_sliders7 (one row, settings in `params`) and
 * revslider_slides7 (one row per slide: `params` and `layers`, both JSON). Layers are keyed by layer id; a layer's text is
 * content.text, its picture bg.image.src, and a click link is NOT stored on the layer but as a "link" action on the slide
 * (params.actions) that names the layer. This class reads those tables directly and writes them the way the plugin's own
 * Quick Edit does (markup cleaned with wp_kses_post, a link action per layer), then clears the plugin's caches.
 *
 * Not touched on purpose: callback / script actions, form hooks (where a form's data is sent) and the slider's custom
 * CSS / JavaScript. Those can run code or forward visitors' data; change them in the Slider Revolution editor.
 *
 * Group "revslider" (Tools tab). Honours access levels (not available in "drafts only"), the activity log and Undo.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Revslider {

	const GROUP = 'revslider';

	/** Write tools (for the access level and the activity log). */
	const WRITE_TOOLS = array( 'revslider-edit-layers', 'revslider-update-slide', 'revslider-update-slider', 'revslider-duplicate-slide', 'revslider-duplicate-slider', 'revslider-trash-slider', 'revslider-clear-cache' );

	/** Write tools that can be undone. */
	const UNDO_TOOLS = array( 'revslider-edit-layers', 'revslider-update-slide', 'revslider-update-slider' );

	/** A path with one of these segments is refused: it can run code or forward visitors' data. */
	const BLOCKED_SEGMENTS = array( 'actions', 'codes', 'js', 'css_js', 'script', 'callback', 'hook', 'mto', 'onclick', 'attributes' );

	private static $has_tables = null;

	/* ------------------------------------------------------------------ */
	/* Availability and tables                                             */
	/* ------------------------------------------------------------------ */

	public static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'revslider_' . $name;
	}

	public static function is_available(): bool {
		if ( null === self::$has_tables ) {
			global $wpdb;
			$plugin            = defined( 'RS_REVISION' ) || class_exists( 'RevSliderSlider' ) || class_exists( '\ThemePunch\SR\Core\Slider' );
			$t                 = self::t( 'sliders7' );
			self::$has_tables  = $plugin && $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
		}
		return self::$has_tables;
	}

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'Slider Revolution',
				'description' => 'List, read and edit Slider Revolution 7 sliders: change layer text, images and links, slide and slider settings, duplicate and trash sliders, clear its cache. With Undo',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$slider = $h::s_any( 'Slider id (number) or alias (text).' );
		$slide  = $h::s_int( 'Slide id (from revslider-get-slider).' );

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-list-sliders',
			array(
				'label'       => 'Slider Revolution: list sliders',
				'description' => 'All Slider Revolution sliders with id, title, alias, shortcode, number of slides and the number of posts / pages that embed them by shortcode. Folders are skipped; trashed sliders only with include_trashed.',
				'properties'  => array(
					'search'          => $h::s_str( 'Only sliders whose title or alias contains this text.' ),
					'include_trashed' => $h::s_bool( 'Also list sliders in the trash.' ),
				),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'list_sliders' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-get-slider',
			array(
				'label'       => 'Slider Revolution: get a slider',
				'description' => 'One slider: title, alias, shortcode, its slides (id, order, title, state, layer count) and where it is embedded. Settings are large, so by default only their top-level keys are listed; ask for one part with "path" (e.g. "size", "nav", "general") or everything with "full".',
				'properties'  => array(
					'slider' => $slider,
					'path'   => $h::s_str( 'Return only this part of the settings, dot separated (e.g. "size.width" or "nav").' ),
					'full'   => $h::s_bool( 'Return all settings (can be very large).' ),
				),
				'required'    => array( 'slider' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'get_slider' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-get-slide',
			array(
				'label'       => 'Slider Revolution: get a slide',
				'description' => 'One slide: title, state, background and its layers with id, type, name, text, image and link. Use the layer ids with revslider-edit-layers. "layer" returns one layer completely, "full" returns the slide settings and all layers raw (large).',
				'properties'  => array(
					'slide_id' => $slide,
					'layer'    => $h::s_str( 'Return this layer (id) completely.' ),
					'full'     => $h::s_bool( 'Return the slide settings and all layers raw.' ),
				),
				'required'    => array( 'slide_id' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'get_slide' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-find',
			array(
				'label'       => 'Slider Revolution: find text',
				'description' => 'Search layer texts, layer names, image addresses, link addresses and slide titles in all sliders (or one). Returns slider, slide and layer ids to use with revslider-edit-layers.',
				'properties'  => array(
					'query'  => $h::s_str( 'Text to look for (case-insensitive).' ),
					'slider' => $h::s_any( 'Only this slider (id or alias).' ),
					'limit'  => $h::s_int( 'Hits to return (1-200). Default 50.', array( 'minimum' => 1, 'maximum' => 200 ) ),
				),
				'required'    => array( 'query' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'find' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-edit-layers',
			array(
				'label'       => 'Slider Revolution: edit layers',
				'description' => 'Change several layers of ONE slide in one call: {"slide_id":12,"changes":[{"layer":"3","text":"New <b>title</b>"},{"layer":"5","image":"https://site/img.jpg"},{"layer":"7","link":{"url":"https://x.com","target":"_blank"}},{"layer":"4","set":{"size.w":300}}]}. text = layer text (basic HTML kept); image = address or media id (image or SVG layers); link = click link ("" removes it); set = other layer settings by dot path. Everything is checked first; if one change is wrong nothing is saved. Code, callback actions and form hooks are refused. dry_run reports without saving.',
				'properties'  => array(
					'slide_id' => $slide,
					'changes'  => $h::s_list( 'List of {layer, text?, image?, link?, set?}.', 'object' ),
					'dry_run'  => $h::s_bool( 'Check and report what would change without saving.' ),
				),
				'required'    => array( 'slide_id', 'changes' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'edit_layers' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-update-slide',
			array(
				'label'       => 'Slider Revolution: change a slide',
				'description' => 'Change a slide\'s settings: "title", "state" (published / unpublished), "order" (position), and any other setting by dot path in "set" (e.g. {"bg.color":"#000","slideLength":6000}). Actions (links, callbacks) are changed per layer with revslider-edit-layers.',
				'properties'  => array(
					'slide_id' => $slide,
					'title'    => $h::s_str( 'New slide title.' ),
					'state'    => $h::s_str( 'published or unpublished.', array( 'enum' => array( 'published', 'unpublished' ) ) ),
					'order'    => $h::s_int( 'New position (1 = first).', array( 'minimum' => 1 ) ),
					'set'      => $h::s_obj( 'Other slide settings: dot path => value.' ),
					'dry_run'  => $h::s_bool( 'Report what would change without saving.' ),
				),
				'required'    => array( 'slide_id' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'update_slide' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-update-slider',
			array(
				'label'       => 'Slider Revolution: change a slider',
				'description' => 'Change a slider: "title", "alias" (must be unique) and any setting by dot path in "set" (e.g. {"size.height":{"d":{"v":600}},"general.slideshow.auto":false}); read the current value first with revslider-get-slider "path". Custom CSS / JavaScript and add-on code are refused. dry_run reports without saving.',
				'properties'  => array(
					'slider'  => $slider,
					'title'   => $h::s_str( 'New title.' ),
					'alias'   => $h::s_str( 'New alias (letters, numbers, dashes).' ),
					'set'     => $h::s_obj( 'Settings: dot path => value.' ),
					'dry_run' => $h::s_bool( 'Report what would change without saving.' ),
				),
				'required'    => array( 'slider' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'update_slider' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-duplicate-slide',
			array(
				'label'       => 'Slider Revolution: duplicate a slide',
				'description' => 'Copy a slide to the end of its slider (or of another slider with "to_slider").',
				'properties'  => array(
					'slide_id'  => $slide,
					'to_slider' => $h::s_any( 'Target slider (id or alias). Default: the same slider.' ),
				),
				'required'    => array( 'slide_id' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'duplicate_slide' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-duplicate-slider',
			array(
				'label'       => 'Slider Revolution: duplicate a slider',
				'description' => 'Copy a whole slider (settings and slides). The copy gets a new title and alias.',
				'properties'  => array( 'slider' => $slider ),
				'required'    => array( 'slider' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'duplicate_slider' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-trash-slider',
			array(
				'label'       => 'Slider Revolution: trash or restore a slider',
				'description' => 'Move a slider to Slider Revolution\'s trash (it is kept, pages that embed it show nothing), or bring it back with restore = true. Nothing is deleted for good.',
				'properties'  => array(
					'slider'  => $slider,
					'restore' => $h::s_bool( 'Bring a trashed slider back instead.' ),
				),
				'required'    => array( 'slider' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'trash_slider' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'revslider-clear-cache',
			array(
				'label'       => 'Slider Revolution: clear cache',
				'description' => 'Clear Slider Revolution\'s own output cache (all sliders, or one). Changes made with these tools already do this; use it after changes made elsewhere. A page cache plugin (LiteSpeed ...) is separate: purge it too.',
				'properties'  => array( 'slider' => $h::s_any( 'Only this slider (id or alias). Default: all.' ) ),
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'clear_cache' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Pure helpers (no database)                                          */
	/* ------------------------------------------------------------------ */

	/** @return array */
	public static function decode( $json ): array {
		$v = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $v ) ? $v : array();
	}

	/** @return array<int,string>|null Path segments, or null when the path is empty or blocked. */
	public static function segments( string $path ): ?array {
		$parts = array_values( array_filter( array_map( 'trim', explode( '.', $path ) ), 'strlen' ) );
		if ( ! $parts ) {
			return null;
		}
		foreach ( $parts as $p ) {
			if ( in_array( strtolower( $p ), self::BLOCKED_SEGMENTS, true ) ) {
				return null;
			}
		}
		return $parts;
	}

	/** @return mixed|null */
	public static function path_get( array $data, string $path ) {
		foreach ( array_filter( explode( '.', $path ), 'strlen' ) as $p ) {
			if ( ! is_array( $data ) || ! array_key_exists( $p, $data ) ) {
				return null;
			}
			$data = $data[ $p ];
		}
		return $data;
	}

	/** @param array<int,string> $parts */
	public static function path_set( array &$data, array $parts, $value ): void {
		$ref = &$data;
		foreach ( $parts as $p ) {
			if ( ! isset( $ref[ $p ] ) || ! is_array( $ref[ $p ] ) ) {
				$ref[ $p ] = array();
			}
			$ref = &$ref[ $p ];
		}
		$ref = $value;
	}

	/** Cleans a value that will be stored: markup through wp_kses_post, script addresses refused. @return mixed|WP_Error */
	public static function clean( $v, int $depth = 0 ) {
		if ( $depth > 12 ) {
			return WPMCP_Helpers::error( 'revslider_value', 'The value is nested too deeply.' );
		}
		if ( is_array( $v ) ) {
			$out = array();
			foreach ( $v as $k => $x ) {
				if ( is_string( $k ) && in_array( strtolower( $k ), self::BLOCKED_SEGMENTS, true ) ) {
					return WPMCP_Helpers::error( 'revslider_blocked', 'The key "' . $k . '" can run code or forward data and cannot be set here. Use the Slider Revolution editor.' );
				}
				$c = self::clean( $x, $depth + 1 );
				if ( is_wp_error( $c ) ) {
					return $c;
				}
				$out[ $k ] = $c;
			}
			return $out;
		}
		if ( is_string( $v ) ) {
			if ( preg_match( '/^\s*(javascript|vbscript|data\s*:\s*text\/html)\s*:?/i', $v ) ) {
				return WPMCP_Helpers::error( 'revslider_value', 'Script addresses are not allowed.' );
			}
			if ( false !== strpos( $v, '<' ) ) {
				return wp_kses_post( $v );
			}
		}
		return $v;
	}

	/** Key of a layer in the layers array (keyed by id, or a list of objects with an id), or null. @return int|string|null */
	public static function layer_key( array $layers, string $id ) {
		if ( array_key_exists( $id, $layers ) && is_array( $layers[ $id ] ) ) {
			return $id;
		}
		foreach ( $layers as $k => $l ) {
			if ( is_array( $l ) && isset( $l['id'] ) && (string) $l['id'] === $id ) {
				return $k;
			}
		}
		return null;
	}

	/** Click links per layer id, from the slide's "link" actions. @return array<string,array{url:string,target:string}> */
	public static function links( array $params ): array {
		$out = array();
		foreach ( (array) ( $params['actions'] ?? array() ) as $a ) {
			if ( ! is_array( $a ) || 'link' !== ( $a['a'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $a['src'] ?? array() ) as $lid ) {
				$out[ (string) $lid ] = array( 'url' => (string) ( $a['link'] ?? '' ), 'target' => (string) ( $a['target'] ?? '_blank' ) );
			}
		}
		return $out;
	}

	public static function layer_summary( $id, array $l, array $links ): array {
		$text = isset( $l['content']['text'] ) && is_string( $l['content']['text'] ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $l['content']['text'] ) ) ) : '';
		$img  = '';
		if ( isset( $l['bg']['image']['src'] ) && is_string( $l['bg']['image']['src'] ) ) {
			$img = $l['bg']['image']['src'];
		} elseif ( isset( $l['content']['src'] ) && is_string( $l['content']['src'] ) ) {
			$img = $l['content']['src'];
		}
		$row = array( 'id' => (string) ( $l['id'] ?? $id ), 'type' => (string) ( $l['type'] ?? '' ) );
		if ( ! empty( $l['subtype'] ) ) {
			$row['subtype'] = (string) $l['subtype'];
		}
		foreach ( array( 'alias', 'title', 'name' ) as $k ) {
			if ( ! empty( $l[ $k ] ) && is_string( $l[ $k ] ) ) {
				$row['name'] = $l[ $k ];
				break;
			}
		}
		if ( '' !== $text ) {
			$row['text'] = mb_substr( $text, 0, 200 );
		}
		if ( '' !== $img ) {
			$row['image'] = $img;
		}
		if ( isset( $links[ $row['id'] ] ) ) {
			$row['link'] = $links[ $row['id'] ];
		}
		return $row;
	}

	/**
	 * Applies changes to a slide's layers and params without saving. Everything is checked first.
	 *
	 * @param array $changes [ {layer, text?, image?, link?, set?} ]
	 * @return array{layers:array,params:array,report:array}|WP_Error
	 */
	public static function apply_layer_changes( array $layers, array $params, array $changes ) {
		$errors = array();
		$report = array();
		foreach ( $changes as $i => $c ) {
			$n = '#' . ( $i + 1 );
			if ( ! is_array( $c ) || ! isset( $c['layer'] ) || '' === (string) $c['layer'] ) {
				$errors[] = "$n: \"layer\" is missing.";
				continue;
			}
			$lid = (string) $c['layer'];
			$key = self::layer_key( $layers, $lid );
			if ( null === $key ) {
				$errors[] = "$n: the slide has no layer \"$lid\".";
				continue;
			}
			$done = array();
			if ( array_key_exists( 'text', $c ) ) {
				if ( ! is_string( $c['text'] ) ) {
					$errors[] = "$n: text must be a string.";
				} else {
					$layers[ $key ]['content']         = is_array( $layers[ $key ]['content'] ?? null ) ? $layers[ $key ]['content'] : array();
					$layers[ $key ]['content']['text'] = wp_kses_post( $c['text'] );
					$done[]                            = 'text';
				}
			}
			if ( array_key_exists( 'image', $c ) ) {
				$url = $c['image'];
				if ( is_int( $url ) || ( is_string( $url ) && ctype_digit( $url ) ) ) {
					$url = (string) wp_get_attachment_url( (int) $url );
				}
				$url = is_string( $url ) ? esc_url_raw( $url ) : '';
				if ( '' === $url ) {
					$errors[] = "$n: image needs an address or a media id.";
				} elseif ( 'svg' === ( $layers[ $key ]['type'] ?? '' ) ) {
					if ( ! preg_match( '/\.svg(\?|#|$)/i', $url ) ) {
						$errors[] = "$n: an SVG layer takes an .svg file.";
					} else {
						$layers[ $key ]['content']        = is_array( $layers[ $key ]['content'] ?? null ) ? $layers[ $key ]['content'] : array();
						$layers[ $key ]['content']['src'] = $url;
						$done[]                           = 'image';
					}
				} else {
					$img = is_array( $layers[ $key ]['bg']['image'] ?? null ) ? $layers[ $key ]['bg']['image'] : array();
					unset( $img['srcs'] );
					$img['src']                  = $url;
					$img['u']                    = true;
					$layers[ $key ]['bg']        = is_array( $layers[ $key ]['bg'] ?? null ) ? $layers[ $key ]['bg'] : array();
					$layers[ $key ]['bg']['type'] = 'image';
					$layers[ $key ]['bg']['image'] = $img;
					$done[]                      = 'image';
				}
			}
			if ( array_key_exists( 'link', $c ) ) {
				$url    = is_array( $c['link'] ) ? (string) ( $c['link']['url'] ?? '' ) : (string) $c['link'];
				$target = is_array( $c['link'] ) && '_self' === ( $c['link']['target'] ?? '' ) ? '_self' : '_blank';
				$url    = '' === trim( $url ) ? '' : esc_url_raw( $url );
				if ( '' !== trim( (string) ( is_array( $c['link'] ) ? ( $c['link']['url'] ?? '' ) : $c['link'] ) ) && '' === $url ) {
					$errors[] = "$n: the link address is not allowed.";
				} else {
					$params = self::set_link( $params, $lid, $url, $target );
					$done[] = 'link';
				}
			}
			if ( array_key_exists( 'set', $c ) ) {
				if ( ! is_array( $c['set'] ) ) {
					$errors[] = "$n: set must be an object of path => value.";
				} else {
					foreach ( $c['set'] as $path => $val ) {
						$parts = self::segments( (string) $path );
						if ( null === $parts || ( 2 === count( $parts ) && array( 'content', 'text' ) === $parts ) ) {
							$errors[] = "$n: the path \"$path\" cannot be set here" . ( null !== $parts ? ' (use "text")' : ' (code, actions and hooks are changed in the Slider Revolution editor)' ) . '.';
							continue;
						}
						$val = self::clean( $val );
						if ( is_wp_error( $val ) ) {
							$errors[] = "$n: \"$path\": " . $val->get_error_message();
							continue;
						}
						self::path_set( $layers[ $key ], $parts, $val );
						$done[] = (string) $path;
					}
				}
			}
			if ( ! $done && ! array_intersect( array( 'text', 'image', 'link', 'set' ), array_keys( $c ) ) ) {
				$errors[] = "$n: nothing to change (give text, image, link or set).";
			}
			$report[] = array( 'layer' => $lid, 'changed' => $done );
		}
		if ( $errors ) {
			return WPMCP_Helpers::error( 'revslider_invalid', 'Nothing was saved. ' . implode( ' ', $errors ) );
		}
		return array( 'layers' => $layers, 'params' => $params, 'report' => $report );
	}

	/** Sets, changes or removes the click link of a layer, the way Quick Edit stores it. */
	public static function set_link( array $params, string $lid, string $url, string $target ): array {
		$actions = isset( $params['actions'] ) && is_array( $params['actions'] ) ? $params['actions'] : array();
		$found   = false;
		foreach ( $actions as $k => $a ) {
			if ( ! is_array( $a ) || 'link' !== ( $a['a'] ?? '' ) || ! in_array( $lid, array_map( 'strval', (array) ( $a['src'] ?? array() ) ), true ) ) {
				continue;
			}
			if ( '' === $url ) {
				unset( $actions[ $k ] );
			} else {
				$actions[ $k ]['link']   = $url;
				$actions[ $k ]['target'] = $target;
			}
			$found = true;
			break;
		}
		if ( ! $found && '' !== $url ) {
			$actions[] = array( 'a' => 'link', 'd' => 0, 'evt' => 'click', 'ltype' => 'a', 'rd' => 0, 'src' => array( $lid ), 'link' => $url, 'target' => $target );
		}
		$params['actions'] = array_values( $actions );
		return $params;
	}

	/* ------------------------------------------------------------------ */
	/* Database                                                            */
	/* ------------------------------------------------------------------ */

	/** @param mixed $ref id or alias. @return array<string,mixed>|null */
	public static function slider_row( $ref ): ?array {
		global $wpdb;
		$t = self::t( 'sliders7' );
		if ( is_int( $ref ) || ( is_string( $ref ) && ctype_digit( $ref ) ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE id = %d", (int) $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE alias = %s", (string) $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string,mixed>|null */
	public static function slider_by_alias( string $alias ): ?array {
		global $wpdb;
		$t   = self::t( 'sliders7' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE alias = %s", $alias ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string,mixed>|null */
	public static function slide_row( int $id ): ?array {
		global $wpdb;
		$t   = self::t( 'slides7' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/** @return array<int,array<string,mixed>> */
	public static function slide_rows( int $slider_id ): array {
		global $wpdb;
		$t = self::t( 'slides7' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE slider_id = %d ORDER BY static ASC, slide_order ASC, id ASC", $slider_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function shortcode( string $alias ): string {
		return '[rev_slider alias="' . $alias . '"]';
	}

	/** Posts / pages whose content embeds the slider by shortcode (alias). @return array<int,array{id:int,title:string,type:string}> */
	public static function used_in( string $alias, int $limit = 20 ): array {
		global $wpdb;
		if ( '' === $alias ) {
			return array();
		}
		$like = '%' . $wpdb->esc_like( 'alias="' . $alias . '"' ) . '%';
		$like2 = '%' . $wpdb->esc_like( "alias='" . $alias . "'" ) . '%';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE %s OR post_content LIKE %s) AND (post_content LIKE '%%rev_slider%%' OR post_content LIKE '%%[sr7%%') LIMIT %d", $like, $like2, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( 'id' => (int) $r['ID'], 'title' => (string) $r['post_title'], 'type' => (string) $r['post_type'] );
		}
		return $out;
	}

	/** Clears the plugin's caches after a change (its object cache namespace and the cached output). */
	public static function flush( int $slider_id = 0 ): void {
		$cls = class_exists( '\ThemePunch\SR\Core\Slider' ) ? '\ThemePunch\SR\Core\Slider' : ( class_exists( 'RevSliderSlider' ) ? 'RevSliderSlider' : '' );
		if ( '' !== $cls ) {
			$s = new $cls();
			if ( method_exists( $s, 'invalidate_group_cache' ) ) {
				$s->invalidate_group_cache();
			}
		}
		$cc = class_exists( '\ThemePunch\SR\Core\Cache' ) ? '\ThemePunch\SR\Core\Cache' : ( class_exists( 'RevSliderCache' ) ? 'RevSliderCache' : '' );
		if ( '' !== $cc ) {
			$c = new $cc();
			if ( $slider_id > 0 && method_exists( $c, 'clear_transients_by_slider' ) ) {
				$c->clear_transients_by_slider( $slider_id );
			} elseif ( method_exists( $c, 'clear_all_transients' ) ) {
				$c->clear_all_transients();
			}
		}
	}

	private static function write( string $table, array $data, int $id ): bool {
		global $wpdb;
		return false !== $wpdb->update( self::t( $table ), $data, array( 'id' => $id ) );
	}

	private static function not_found( string $what, $ref ): WP_Error {
		return WPMCP_Helpers::error( 'revslider_not_found', $what . ' "' . $ref . '" was not found.', 404 );
	}

	/* ------------------------------------------------------------------ */
	/* Read tools                                                          */
	/* ------------------------------------------------------------------ */

	public static function list_sliders( array $input ): array {
		global $wpdb;
		$t      = self::t( 'sliders7' );
		$ts     = self::t( 'slides7' );
		$types  = empty( $input['include_trashed'] ) ? "'folder','trash'" : "'folder'";
		$rows   = (array) $wpdb->get_results( "SELECT id, title, alias, type FROM `{$t}` WHERE `type` NOT IN ({$types}) ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = array();
		foreach ( (array) $wpdb->get_results( "SELECT slider_id, COUNT(*) AS n FROM `{$ts}` WHERE static != '1' GROUP BY slider_id", ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$counts[ (int) $c['slider_id'] ] = (int) $c['n'];
		}
		$q   = strtolower( trim( (string) ( $input['search'] ?? '' ) ) );
		$out = array();
		foreach ( $rows as $r ) {
			if ( '' !== $q && false === strpos( strtolower( $r['title'] . ' ' . $r['alias'] ), $q ) ) {
				continue;
			}
			$out[] = array(
				'id'        => (int) $r['id'],
				'title'     => (string) $r['title'],
				'alias'     => (string) $r['alias'],
				'shortcode' => self::shortcode( (string) $r['alias'] ),
				'slides'    => $counts[ (int) $r['id'] ] ?? 0,
				'used_in'   => count( self::used_in( (string) $r['alias'], 50 ) ),
				'trashed'   => 'trash' === $r['type'],
			);
		}
		return array( 'version' => defined( 'RS_REVISION' ) ? RS_REVISION : '', 'count' => count( $out ), 'sliders' => $out );
	}

	public static function get_slider( array $input ) {
		$row = self::slider_row( $input['slider'] ?? '' );
		if ( ! $row ) {
			return self::not_found( 'Slider', (string) ( $input['slider'] ?? '' ) );
		}
		$params = self::decode( $row['params'] );
		$slides = array();
		foreach ( self::slide_rows( (int) $row['id'] ) as $s ) {
			$p        = self::decode( $s['params'] );
			$slides[] = array(
				'id'     => (int) $s['id'],
				'order'  => (int) $s['slide_order'],
				'title'  => (string) ( $p['title'] ?? '' ),
				'state'  => (string) ( $p['publish']['state'] ?? 'published' ),
				'global' => '1' === (string) $s['static'],
				'layers' => count( self::decode( $s['layers'] ) ),
			);
		}
		$out = array(
			'id'        => (int) $row['id'],
			'title'     => (string) $row['title'],
			'alias'     => (string) $row['alias'],
			'shortcode' => self::shortcode( (string) $row['alias'] ),
			'trashed'   => 'trash' === $row['type'],
			'version'   => (string) ( self::decode( $row['settings'] )['version'] ?? '' ),
			'slides'    => $slides,
			'used_in'   => self::used_in( (string) $row['alias'] ),
		);
		$path = trim( (string) ( $input['path'] ?? '' ) );
		if ( '' !== $path ) {
			$out['path']  = $path;
			$out['value'] = self::path_get( $params, $path );
		} elseif ( ! empty( $input['full'] ) ) {
			$out['params'] = $params;
		} else {
			$out['settings_keys'] = array_keys( $params );
		}
		return $out;
	}

	public static function get_slide( array $input ) {
		$id  = absint( $input['slide_id'] ?? 0 );
		$row = $id ? self::slide_row( $id ) : null;
		if ( ! $row ) {
			return self::not_found( 'Slide', $id );
		}
		$params = self::decode( $row['params'] );
		$layers = self::decode( $row['layers'] );
		$links  = self::links( $params );
		$out    = array(
			'id'        => (int) $row['id'],
			'slider_id' => (int) $row['slider_id'],
			'order'     => (int) $row['slide_order'],
			'global'    => '1' === (string) $row['static'],
			'title'     => (string) ( $params['title'] ?? '' ),
			'state'     => (string) ( $params['publish']['state'] ?? 'published' ),
		);
		$only = isset( $input['layer'] ) ? (string) $input['layer'] : '';
		if ( '' !== $only ) {
			$key = self::layer_key( $layers, $only );
			if ( null === $key ) {
				return self::not_found( 'Layer', $only );
			}
			$out['layer'] = $layers[ $key ];
			$out['link']  = $links[ $only ] ?? null;
			return $out;
		}
		if ( ! empty( $input['full'] ) ) {
			$out['params'] = $params;
			$out['layers'] = $layers;
			return $out;
		}
		$out['settings_keys'] = array_keys( $params );
		$out['layers']        = array();
		foreach ( $layers as $k => $l ) {
			if ( is_array( $l ) ) {
				$out['layers'][] = self::layer_summary( $k, $l, $links );
			}
		}
		return $out;
	}

	public static function find( array $input ) {
		$q = strtolower( trim( (string) ( $input['query'] ?? '' ) ) );
		if ( '' === $q ) {
			return WPMCP_Helpers::error( 'revslider_query', 'Give some text to look for.' );
		}
		$limit = max( 1, min( 200, (int) WPMCP_Helpers::arg( $input, 'limit', 50 ) ) );
		global $wpdb;
		$ts    = self::t( 'slides7' );
		$only  = null;
		if ( isset( $input['slider'] ) && '' !== (string) $input['slider'] ) {
			$r = self::slider_row( $input['slider'] );
			if ( ! $r ) {
				return self::not_found( 'Slider', (string) $input['slider'] );
			}
			$only = (int) $r['id'];
		}
		$titles = array();
		foreach ( (array) $wpdb->get_results( 'SELECT id, title, alias FROM `' . self::t( 'sliders7' ) . '`', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$titles[ (int) $r['id'] ] = $r['title'];
		}
		$sql  = "SELECT id, slider_id, params, layers FROM `{$ts}`" . ( null !== $only ? $wpdb->prepare( ' WHERE slider_id = %d', $only ) : '' ) . ' ORDER BY slider_id, slide_order'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$hits = array();
		$more = false;
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $s ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$params = self::decode( $s['params'] );
			$links  = self::links( $params );
			$base   = array( 'slider_id' => (int) $s['slider_id'], 'slider' => (string) ( $titles[ (int) $s['slider_id'] ] ?? '' ), 'slide_id' => (int) $s['id'] );
			$cands  = array();
			if ( isset( $params['title'] ) && is_string( $params['title'] ) ) {
				$cands[] = array( '', 'slide title', $params['title'] );
			}
			foreach ( self::decode( $s['layers'] ) as $k => $l ) {
				if ( ! is_array( $l ) ) {
					continue;
				}
				$sum = self::layer_summary( $k, $l, $links );
				foreach ( array( 'text' => 'text', 'name' => 'name', 'image' => 'image' ) as $f => $label ) {
					if ( isset( $sum[ $f ] ) ) {
						$cands[] = array( $sum['id'], $label, (string) $sum[ $f ] );
					}
				}
				if ( isset( $sum['link'] ) ) {
					$cands[] = array( $sum['id'], 'link', $sum['link']['url'] );
				}
			}
			foreach ( $cands as $c ) {
				if ( false === stripos( $c[2], $q ) ) {
					continue;
				}
				if ( count( $hits ) >= $limit ) {
					$more = true;
					break 2;
				}
				$hits[] = $base + array( 'layer' => $c[0], 'field' => $c[1], 'value' => mb_substr( $c[2], 0, 200 ) );
			}
		}
		return array( 'query' => $input['query'], 'count' => count( $hits ), 'more' => $more, 'hits' => $hits );
	}

	/* ------------------------------------------------------------------ */
	/* Write tools                                                         */
	/* ------------------------------------------------------------------ */

	public static function edit_layers( array $input ) {
		$id  = absint( $input['slide_id'] ?? 0 );
		$row = $id ? self::slide_row( $id ) : null;
		if ( ! $row ) {
			return self::not_found( 'Slide', $id );
		}
		$changes = $input['changes'] ?? null;
		if ( ! is_array( $changes ) || ! $changes ) {
			return WPMCP_Helpers::error( 'revslider_changes', 'Give a list of changes.' );
		}
		$res = self::apply_layer_changes( self::decode( $row['layers'] ), self::decode( $row['params'] ), array_values( $changes ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$dry = ! empty( $input['dry_run'] );
		$out = array( 'slide_id' => $id, 'dry_run' => $dry, 'saved' => false, 'changes' => $res['report'] );
		if ( $dry ) {
			return $out;
		}
		$ok = self::write( 'slides7', array( 'layers' => wp_json_encode( $res['layers'] ), 'params' => wp_json_encode( $res['params'] ) ), $id );
		if ( ! $ok ) {
			return WPMCP_Helpers::error( 'revslider_save', 'The slide could not be saved.', 500 );
		}
		self::flush( (int) $row['slider_id'] );
		$out['saved'] = true;
		return $out;
	}

	public static function update_slide( array $input ) {
		$id  = absint( $input['slide_id'] ?? 0 );
		$row = $id ? self::slide_row( $id ) : null;
		if ( ! $row ) {
			return self::not_found( 'Slide', $id );
		}
		$params = self::decode( $row['params'] );
		$done   = array();
		if ( isset( $input['title'] ) ) {
			$params['title'] = sanitize_text_field( (string) $input['title'] );
			$done[]          = 'title';
		}
		if ( isset( $input['state'] ) ) {
			if ( ! in_array( $input['state'], array( 'published', 'unpublished' ), true ) ) {
				return WPMCP_Helpers::error( 'revslider_state', 'state must be published or unpublished.' );
			}
			self::path_set( $params, array( 'publish', 'state' ), $input['state'] );
			$done[] = 'state';
		}
		$order = isset( $input['order'] ) ? max( 1, (int) $input['order'] ) : null;
		if ( null !== $order ) {
			$params['order'] = $order;
			$done[]          = 'order';
		}
		foreach ( (array) ( $input['set'] ?? array() ) as $path => $val ) {
			$parts = self::segments( (string) $path );
			if ( null === $parts ) {
				return WPMCP_Helpers::error( 'revslider_blocked', 'The path "' . $path . '" cannot be set here (actions, code and hooks are changed in the Slider Revolution editor).' );
			}
			$val = self::clean( $val );
			if ( is_wp_error( $val ) ) {
				return $val;
			}
			self::path_set( $params, $parts, $val );
			$done[] = (string) $path;
		}
		if ( ! $done ) {
			return WPMCP_Helpers::error( 'revslider_nothing', 'Nothing to change.' );
		}
		$dry = ! empty( $input['dry_run'] );
		$out = array( 'slide_id' => $id, 'dry_run' => $dry, 'saved' => false, 'changed' => $done );
		if ( $dry ) {
			return $out;
		}
		$data = array( 'params' => wp_json_encode( $params ) );
		if ( null !== $order ) {
			$data['slide_order'] = $order;
		}
		if ( ! self::write( 'slides7', $data, $id ) ) {
			return WPMCP_Helpers::error( 'revslider_save', 'The slide could not be saved.', 500 );
		}
		self::flush( (int) $row['slider_id'] );
		$out['saved'] = true;
		return $out;
	}

	public static function update_slider( array $input ) {
		$row = self::slider_row( $input['slider'] ?? '' );
		if ( ! $row ) {
			return self::not_found( 'Slider', (string) ( $input['slider'] ?? '' ) );
		}
		$id     = (int) $row['id'];
		$params = self::decode( $row['params'] );
		$data   = array();
		$done   = array();
		if ( isset( $input['title'] ) ) {
			$title = sanitize_text_field( (string) $input['title'] );
			if ( '' === $title ) {
				return WPMCP_Helpers::error( 'revslider_title', 'The title cannot be empty.' );
			}
			$data['title'] = $title;
			if ( array_key_exists( 'title', $params ) ) {
				$params['title'] = $title;
			}
			$done[] = 'title';
		}
		if ( isset( $input['alias'] ) ) {
			$alias = sanitize_title( (string) $input['alias'] );
			if ( '' === $alias ) {
				return WPMCP_Helpers::error( 'revslider_alias', 'The alias cannot be empty.' );
			}
			$other = self::slider_by_alias( $alias );
			if ( $other && (int) $other['id'] !== $id ) {
				return WPMCP_Helpers::error( 'revslider_alias', 'Another slider already uses the alias "' . $alias . '".', 409 );
			}
			$data['alias'] = $alias;
			if ( array_key_exists( 'alias', $params ) ) {
				$params['alias'] = $alias;
			}
			$done[] = 'alias (pages that embed the old alias by shortcode must be updated)';
		}
		foreach ( (array) ( $input['set'] ?? array() ) as $path => $val ) {
			$parts = self::segments( (string) $path );
			if ( null === $parts ) {
				return WPMCP_Helpers::error( 'revslider_blocked', 'The path "' . $path . '" cannot be set here (custom code and add-on code are changed in the Slider Revolution editor).' );
			}
			$val = self::clean( $val );
			if ( is_wp_error( $val ) ) {
				return $val;
			}
			self::path_set( $params, $parts, $val );
			$done[] = (string) $path;
		}
		if ( ! $done ) {
			return WPMCP_Helpers::error( 'revslider_nothing', 'Nothing to change.' );
		}
		$dry = ! empty( $input['dry_run'] );
		$out = array( 'slider_id' => $id, 'dry_run' => $dry, 'saved' => false, 'changed' => $done );
		if ( $dry ) {
			return $out;
		}
		$data['params'] = wp_json_encode( $params );
		if ( ! self::write( 'sliders7', $data, $id ) ) {
			return WPMCP_Helpers::error( 'revslider_save', 'The slider could not be saved.', 500 );
		}
		self::flush( $id );
		$out['saved'] = true;
		return $out;
	}

	/** @return object|null A Slider Revolution Slider object loaded with the id. */
	private static function sr_slider( int $id ) {
		$cls = class_exists( '\ThemePunch\SR\Core\Slider' ) ? '\ThemePunch\SR\Core\Slider' : ( class_exists( 'RevSliderSlider' ) ? 'RevSliderSlider' : '' );
		if ( '' === $cls ) {
			return null;
		}
		$s = new $cls();
		$s->init_by_id( $id, false );
		return false === ( $s->inited ?? true ) ? null : $s;
	}

	public static function duplicate_slide( array $input ) {
		$id  = absint( $input['slide_id'] ?? 0 );
		$row = $id ? self::slide_row( $id ) : null;
		if ( ! $row ) {
			return self::not_found( 'Slide', $id );
		}
		$to = (int) $row['slider_id'];
		if ( isset( $input['to_slider'] ) && '' !== (string) $input['to_slider'] ) {
			$t = self::slider_row( $input['to_slider'] );
			if ( ! $t ) {
				return self::not_found( 'Slider', (string) $input['to_slider'] );
			}
			$to = (int) $t['id'];
		}
		$cls = class_exists( '\ThemePunch\SR\Core\Slide' ) ? '\ThemePunch\SR\Core\Slide' : ( class_exists( 'RevSliderSlide' ) ? 'RevSliderSlide' : '' );
		if ( '' === $cls ) {
			return WPMCP_Helpers::error( 'revslider_missing', 'Slider Revolution is not loaded.', 500 );
		}
		$new = ( new $cls() )->duplicate_slide_by_id( $id, $to );
		if ( ! $new ) {
			return WPMCP_Helpers::error( 'revslider_duplicate', 'The slide could not be copied.', 500 );
		}
		self::flush( $to );
		return array( 'slide_id' => (int) $new, 'slider_id' => $to, 'copied_from' => $id );
	}

	public static function duplicate_slider( array $input ) {
		$row = self::slider_row( $input['slider'] ?? '' );
		if ( ! $row ) {
			return self::not_found( 'Slider', (string) ( $input['slider'] ?? '' ) );
		}
		$s = self::sr_slider( (int) $row['id'] );
		if ( ! $s ) {
			return WPMCP_Helpers::error( 'revslider_missing', 'Slider Revolution is not loaded.', 500 );
		}
		$new = $s->duplicate_slider_by_id( (int) $row['id'] );
		if ( ! $new ) {
			return WPMCP_Helpers::error( 'revslider_duplicate', 'The slider could not be copied.', 500 );
		}
		self::flush();
		$copy = self::slider_row( (int) $new );
		return array( 'slider_id' => (int) $new, 'title' => (string) ( $copy['title'] ?? '' ), 'alias' => (string) ( $copy['alias'] ?? '' ), 'copied_from' => (int) $row['id'] );
	}

	public static function trash_slider( array $input ) {
		$row = self::slider_row( $input['slider'] ?? '' );
		if ( ! $row ) {
			return self::not_found( 'Slider', (string) ( $input['slider'] ?? '' ) );
		}
		$s = self::sr_slider( (int) $row['id'] );
		if ( ! $s ) {
			return WPMCP_Helpers::error( 'revslider_missing', 'Slider Revolution is not loaded.', 500 );
		}
		$restore = ! empty( $input['restore'] );
		$ok      = $restore ? $s->restore_slider() : $s->trash_slider();
		if ( ! $ok ) {
			return WPMCP_Helpers::error( 'revslider_trash', $restore ? 'The slider is not in the trash.' : 'The slider is already in the trash (or is a folder).', 409 );
		}
		self::flush( (int) $row['id'] );
		return array( 'slider_id' => (int) $row['id'], 'trashed' => ! $restore );
	}

	public static function clear_cache( array $input ) {
		$id = 0;
		if ( isset( $input['slider'] ) && '' !== (string) $input['slider'] ) {
			$row = self::slider_row( $input['slider'] );
			if ( ! $row ) {
				return self::not_found( 'Slider', (string) $input['slider'] );
			}
			$id = (int) $row['id'];
		}
		self::flush( $id );
		return array( 'cleared' => $id ? 'slider ' . $id : 'all sliders' );
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                                */
	/* ------------------------------------------------------------------ */

	/** Before a write: remember the rows that will change. */
	public static function snapshot( string $slug, array $input ): ?array {
		if ( ! in_array( $slug, self::UNDO_TOOLS, true ) || ! empty( $input['dry_run'] ) ) {
			return null;
		}
		if ( 'revslider-update-slider' === $slug ) {
			$row = self::slider_row( $input['slider'] ?? '' );
			if ( ! $row ) {
				return null;
			}
			$old = array( 'title' => (string) $row['title'], 'alias' => (string) $row['alias'], 'params' => (string) $row['params'] );
			return strlen( $old['params'] ) > WPMCP_Undo::MAX_LEN ? null : array( 'type' => 'revslider', 'table' => 'sliders7', 'id' => (int) $row['id'], 'old' => $old );
		}
		$row = self::slide_row( absint( $input['slide_id'] ?? 0 ) );
		if ( ! $row ) {
			return null;
		}
		$old = array( 'params' => (string) $row['params'], 'layers' => (string) $row['layers'], 'slide_order' => (string) $row['slide_order'] );
		return strlen( $old['params'] ) + strlen( $old['layers'] ) > WPMCP_Undo::MAX_LEN ? null : array( 'type' => 'revslider', 'table' => 'slides7', 'id' => (int) $row['id'], 'slider_id' => (int) $row['slider_id'], 'old' => $old );
	}

	private static function current_fields( array $snap ): ?array {
		$row = 'sliders7' === $snap['table'] ? self::slider_row( (int) $snap['id'] ) : self::slide_row( (int) $snap['id'] );
		if ( ! $row ) {
			return null;
		}
		$cur = array();
		foreach ( array_keys( $snap['old'] ) as $f ) {
			$cur[ $f ] = (string) ( $row[ $f ] ?? '' );
		}
		return $cur;
	}

	/** After a successful write: remember the new values, to detect a later change. */
	public static function finish( array $snap, $result ): ?array {
		if ( ! is_array( $result ) || empty( $result['saved'] ) ) {
			return null;
		}
		$cur = self::current_fields( $snap );
		if ( null === $cur || $cur === $snap['old'] ) {
			return null;
		}
		$snap['after'] = $cur;
		return $snap;
	}

	/** Undo. @return true|array|WP_Error */
	public static function restore( array $snap, $changed ) {
		$cur = self::current_fields( $snap );
		if ( null === $cur ) {
			return new WP_Error( 'wpmcp_undo_missing', 'The slider or slide no longer exists.' );
		}
		if ( $cur !== $snap['after'] ) {
			return $changed; // Changed again since: do not overwrite.
		}
		if ( ! self::write( $snap['table'], $snap['old'], (int) $snap['id'] ) ) {
			return new WP_Error( 'wpmcp_undo_failed', 'Could not restore the previous values.' );
		}
		self::flush( 'slides7' === $snap['table'] ? (int) ( $snap['slider_id'] ?? 0 ) : (int) $snap['id'] );
		return true;
	}
}
