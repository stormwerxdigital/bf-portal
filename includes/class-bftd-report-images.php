<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pictures of a child's work on their records (1.226.10).
 *
 * A work sample, a media field and a screenshot pasted into a report's text
 * were uploaded through the media library like any other image, so they sat
 * in uploads/YYYY/MM under the name they came with. A pasted screenshot is
 * image.png, image-1.png and so on, which anybody can guess. Message files
 * were already kept private (BFTD_Attachments, 1.226.4); these now go the
 * same way:
 *
 *   - an image uploaded to a student, or to a record about one (a session, a
 *     diagnostic, a progress report), is stored in uploads/bftd-private/YYYY/MM
 *     under a random name, its EXIF taken off, and marked with KEY. An image
 *     uploaded to anything else (the library, the brand settings, a page)
 *     stays where it always went: it is not a child's;
 *   - every address WordPress hands out for one (wp_get_attachment_url, every
 *     size, srcset, the media window) is a signed link that BFTD_Attachments
 *     serves only to somebody who may see that student;
 *   - report text keeps the plain file address, so what is stored does not
 *     expire, and a picture in it is swapped for a signed link as the text is
 *     drawn (pre_kses, which every wp_kses_post on the way out passes through,
 *     and the_editor_content for the editor). A signed link that comes back
 *     from the editor is turned back into the file address on save;
 *   - images uploaded before this stay where they are until somebody runs
 *     `wp bftd report-images --move` (or the button in the notice).
 *
 * (1.226.11) Every file now, not only a child's pictures: "all files and
 * media need to be private". The library's resources, a page's pictures, a
 * PDF on a report, anything unattached all go to the same folder under a
 * random name and are handed out through the same signed link:
 *
 *   - a file uploaded to a child's record (any type now, not only an image)
 *     is marked KEY and follows the child, as above;
 *   - anything else is marked PRIVATE_KEY and is opened by anybody signed in
 *     with a portal role, staff or family (BFTD_Roles::is_portal_user). A
 *     signed-out visitor never;
 *   - the few files that have to be fetched without a session stay public:
 *     the portal and login logos, the site icon and the site logo (the sign
 *     in screen, the browser tab), and any file an email template or the
 *     email footer points at (a mail program fetches without signing in).
 *     public_ids() is that list. Choosing one in the settings moves it out
 *     of the private folder (make_public), and an upload made on the brand
 *     or sign-in settings, or in the Customizer, is not routed at all;
 *   - pages, posts and templates are signed as they are drawn (the_content,
 *     the media blocks, widgets, esc_url), and the block editor gets signed
 *     links in what it loads and puts the file addresses back on save;
 *   - `wp bftd private-media` (report-images still works) moves the rest of
 *     the library over, pictures of children's work first, with the same
 *     copy, check, switch, rewrite and only then delete, and --undo.
 */
class BFTD_Report_Images {

	/** On any other private file (1.226.11): 1. Opened by anybody signed in with a portal role. */
	const PRIVATE_KEY = '_bftd_private_media';
	/** The size a PDF's preview picture is asked for by: its own "full", which is not the PDF (1.226.11). */
	const PREVIEW     = 'full-preview';
	/** The blocks whose drawn HTML carries a file's address (1.226.11). */
	const MEDIA_BLOCKS = array( 'core/image', 'core/gallery', 'core/cover', 'core/file', 'core/media-text', 'core/video', 'core/audio', 'core/post-featured-image' );

	/** On a private report image: the student it is about (0 until its record has one). */
	const KEY        = '_bftd_report_student';
	/** The record it was uploaded to, so a student chosen later can be found. */
	const RECORD_KEY = '_bftd_report_record';
	/** What the move did, so it can be finished after an interruption or undone. */
	const MOVED_KEY  = '_bftd_report_moved';
	/** A signed address lives this long, rounded up to the hour: a report left open all afternoon still shows its pictures. */
	const TTL        = 21600;
	/** The count the notice shows, and the images the last run left where they were. */
	const COUNT_KEY  = 'bftd_report_images_left';
	const SKIP_KEY   = 'bftd_report_images_skipped';
	const ACTION     = 'bftd_report_images_move';
	const BATCH      = 20;

	/** The upload in progress, between the prefilter and the attachment it becomes. */
	private static $pending = null;
	/** Signed addresses made on this request. */
	private static $urls = array();
	/** Files already matched to an attachment on this request. */
	private static $files = array();
	/** public_ids(), once a request until a setting it reads changes (1.226.11). */
	private static $public = null;
	/** True while an address is being written back into HTML, so esc_url leaves it as it is (1.226.11). */
	private static $quiet = false;

	public static function init() {
		add_filter( 'wp_handle_upload_prefilter', array( __CLASS__, 'route_upload' ), 99 );
		add_filter( 'wp_handle_sideload_prefilter', array( __CLASS__, 'route_upload' ), 99 );
		add_filter( 'wp_handle_upload', array( __CLASS__, 'after_upload' ), 1 );
		add_action( 'add_attachment', array( __CLASS__, 'mark_upload' ) );
		add_action( 'save_post', array( __CLASS__, 'claim_for_student' ), 99, 2 );

		add_filter( 'wp_get_attachment_url', array( __CLASS__, 'filter_url' ), 99, 2 );
		add_filter( 'image_downsize', array( __CLASS__, 'downsize' ), 10, 3 );
		add_filter( 'wp_get_attachment_image_attributes', array( __CLASS__, 'image_attributes' ), 10, 3 );
		add_filter( 'wp_get_original_image_url', array( __CLASS__, 'original_url' ), 10, 2 );

		add_filter( 'pre_kses', array( __CLASS__, 'sign_html' ), 10, 1 );
		add_filter( 'the_editor_content', array( __CLASS__, 'sign_html' ), 5, 1 );   // before format_for_editor escapes it
		add_filter( 'rest_prepare_attachment', array( __CLASS__, 'rest_guard' ), 10, 2 );

		// Pages, posts, templates and widgets as they are drawn (1.226.11). Late,
		// after core has added its srcset, which goes: the src is the size chosen.
		foreach ( array( 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'sign_html' ), 99, 1 );
		}
		// Only the blocks that carry a file, so a paragraph costs nothing.
		foreach ( self::MEDIA_BLOCKS as $name ) add_filter( 'render_block_' . $name, array( __CLASS__, 'sign_block' ), 99, 2 );
		add_filter( 'clean_url', array( __CLASS__, 'sign_clean_url' ), 99, 3 );
		// What the block editor loads, and what any editor saves (1.226.11).
		add_action( 'rest_api_init', array( __CLASS__, 'rest_editor_hooks' ) );
		add_filter( 'content_save_pre', array( __CLASS__, 'unsign_slashed' ), 99, 1 );
		add_filter( 'excerpt_save_pre', array( __CLASS__, 'unsign_slashed' ), 99, 1 );

		// The files that stay public, kept public when they are chosen (1.226.11).
		$brand = class_exists( 'BFTD_Brand' ) ? BFTD_Brand::OPTION_KEY : 'bftd_brand';
		foreach ( array( $brand, 'site_icon', 'site_logo', 'theme_mods_' . get_option( 'stylesheet' ), 'bftd_email_templates', 'bftd_email_brand' ) as $opt ) {
			add_action( 'add_option_' . $opt, array( __CLASS__, 'publicise_exceptions' ), 20, 0 );
			add_action( 'update_option_' . $opt, array( __CLASS__, 'publicise_exceptions' ), 20, 0 );
		}
		foreach ( array( 'bftd_email_templates', 'bftd_email_brand' ) as $opt ) {
			add_filter( 'pre_update_option_' . $opt, array( __CLASS__, 'unsign_text' ), 10, 1 );
		}

		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_move' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'bftd private-media', array( __CLASS__, 'cli' ) );
			WP_CLI::add_command( 'bftd report-images', array( __CLASS__, 'cli' ) );   // its 1.226.10 name
		}
	}

	/* ------------------------------------------------------------------ */
	/* Whose it is                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Is this post about a child? A student, anything of ours carrying a
	 * student, or a report type that has not been given its student yet (a new
	 * session gets its work samples before its first save). The library is not.
	 */
	public static function is_child_record( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! class_exists( 'BFTD_CPT' ) ) return false;
		$type = (string) get_post_type( $post_id );
		if ( 0 !== strpos( $type, 'bftd_' ) ) return false;
		if ( in_array( $type, BFTD_Access::library_types(), true ) ) return false;
		if ( BFTD_CPT::student_id( $post_id ) > 0 ) return true;
		return in_array( $type, BFTD_Access::report_types(), true );
	}

	/** Is this attachment kept private and served through the signed link: a child's (KEY) or anything else (PRIVATE_KEY, 1.226.11)? */
	public static function is_private( $id ) {
		$id = (int) $id;
		return $id > 0 && ( (bool) get_post_meta( $id, self::KEY ) || (bool) get_post_meta( $id, self::PRIVATE_KEY ) );
	}

	/** Is it a child's: one that follows the student rather than the portal (1.226.11)? */
	public static function is_child_media( $id ) {
		$id = (int) $id;
		return $id > 0 && (bool) get_post_meta( $id, self::KEY );
	}

	/** The student a private report image is about, worked out from its record if it was uploaded before there was one. */
	public static function student_for( $id ) {
		$s = (int) get_post_meta( $id, self::KEY, true );
		if ( $s > 0 ) return $s;
		$record = (int) get_post_meta( $id, self::RECORD_KEY, true );
		$s      = $record ? (int) BFTD_CPT::student_id( $record ) : 0;
		if ( $s > 0 ) update_post_meta( $id, self::KEY, $s );
		return $s;
	}

	/**
	 * May this person see this picture? Whoever may see the student: an
	 * administrator or manager, a tutor on the student (BFTD_Access), the
	 * student's own family. Until the record has a student, whoever uploaded
	 * it and the managers.
	 */
	public static function can_view( $id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) return false;
		if ( user_can( $user_id, 'manage_options' ) ) return true;
		// Anything that is not a child's: whoever is signed in with a portal role (1.226.11).
		if ( ! self::is_child_media( $id ) ) return BFTD_Roles::is_portal_user( $user_id );
		$student = self::student_for( $id );
		if ( ! $student ) {
			return BFTD_Roles::can_manage( $user_id ) || (int) get_post_field( 'post_author', (int) $id ) === $user_id;
		}
		if ( BFTD_CPT::STUDENT !== get_post_type( $student ) ) return false;
		if ( BFTD_Roles::is_staff( $user_id ) ) return BFTD_Access::can_staff_view( $student, $user_id );
		return in_array( $user_id, BFTD_CPT::client_ids( $student ), true );
	}

	/* ------------------------------------------------------------------ */
	/* New uploads                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * The media library's upload (admin-ajax upload-attachment, the media
	 * window, the drop and paste in a report's editor) names the record being
	 * edited as post_id. An image for a child's record is renamed and sent to
	 * the private folder; anything else goes on as it was.
	 */
	public static function route_upload( $file ) {
		self::$pending = null;
		if ( ! is_array( $file ) || ! empty( $file['error'] ) || empty( $file['name'] ) || empty( $file['tmp_name'] ) ) return $file;
		// A message file is already on its way there (BFTD_Attachments::attach_to_comment).
		if ( has_filter( 'upload_dir', array( 'BFTD_Attachments', 'private_dir' ) ) ) return $file;

		// phpcs:disable WordPress.Security.NonceVerification -- core checked the upload's nonce
		$post_id = isset( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;
		// The block editor's upload names its post as "post" (1.226.11).
		if ( ! $post_id && defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_REQUEST['post'] ) ) $post_id = (int) $_REQUEST['post'];
		// phpcs:enable
		$child = self::is_child_record( $post_id );

		// Every kind the site takes, now (1.226.11); one core will refuse is left for it to refuse.
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) return $file;
		if ( ! $child && self::upload_stays_public( $file, $post_id ) ) return $file;

		// A private file never falls back to the public folder.
		if ( ! BFTD_Attachments::protect_dir() ) {
			$file['error'] = __( 'The private folder for the portal\'s files could not be made, so this was not uploaded.', 'bftd' );
			return $file;
		}

		self::$pending = array(
			'kind'    => $child ? 'child' : 'general',
			'student' => $child ? max( 0, (int) BFTD_CPT::student_id( $post_id ) ) : 0,
			'record'  => $post_id,
			'name'    => sanitize_file_name( wp_basename( $file['name'] ) ),
			'stem'    => BFTD_Attachments::random_name(),
		);
		$file['name'] = self::$pending['stem'] . '.' . strtolower( $check['ext'] );
		add_filter( 'upload_dir', array( 'BFTD_Attachments', 'private_dir' ) );
		return $file;
	}

	/**
	 * An upload that is to stay public (1.226.11): one made on the brand or
	 * sign-in settings, or in the Customizer or the general settings (the
	 * site icon and logo), by somebody who may change them. Those are fetched
	 * before anybody signs in. Whatever is chosen there is made public on
	 * save anyway (publicise_exceptions); this saves the round trip.
	 */
	private static function upload_stays_public( $file, $post_id ) {
		$keep = false;
		$ref  = (string) wp_get_raw_referer();
		if ( '' !== $ref && ! $post_id ) {
			$path = (string) wp_parse_url( $ref, PHP_URL_PATH );
			parse_str( (string) wp_parse_url( $ref, PHP_URL_QUERY ), $q );
			$page = wp_basename( $path );
			if ( 'admin.php' === $page && class_exists( 'BFTD_Settings' ) && BFTD_Settings::PAGE_SLUG === ( $q['page'] ?? '' ) ) {
				$keep = in_array( (string) ( $q['tab'] ?? '' ), array( '', 'brand', 'login' ), true ) && BFTD_Roles::can_administer();
			} elseif ( in_array( $page, array( 'customize.php', 'options-general.php' ), true ) ) {
				$keep = current_user_can( 'manage_options' ) || current_user_can( 'customize' );
			}
		}
		return (bool) apply_filters( 'bftd_upload_stays_public', $keep, $file, (int) $post_id );
	}

	/** The file is in place: the folder goes back to normal, and the photo loses its EXIF before anything reads it. */
	public static function after_upload( $upload ) {
		if ( ! self::$pending ) return $upload;
		remove_filter( 'upload_dir', array( 'BFTD_Attachments', 'private_dir' ) );
		if ( empty( $upload['error'] ) && ! empty( $upload['file'] ) ) {
			BFTD_Attachments::strip_metadata( $upload['file'], isset( $upload['type'] ) ? $upload['type'] : '' );
		}
		return $upload;
	}

	/** The attachment the upload became: marked, its name kept for display, its title made neutral. */
	public static function mark_upload( $id ) {
		if ( ! self::$pending ) return;
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( 0 !== strpos( $rel, BFTD_Attachments::DIR . '/' ) ) return;
		$p             = self::$pending;
		self::$pending = null;
		update_post_meta( $id, BFTD_Attachments::NAME_KEY, $p['name'] );
		if ( 'child' === ( $p['kind'] ?? 'child' ) ) {
			update_post_meta( $id, self::KEY, (int) $p['student'] );
			update_post_meta( $id, self::RECORD_KEY, (int) $p['record'] );
			self::neutral_title( $id );
			return;
		}
		// Not a child's (1.226.11): its title is the name it came with, as
		// core would have made it, not the random one it is stored under.
		update_post_meta( $id, self::PRIVATE_KEY, 1 );
		if ( (string) get_post_field( 'post_title', $id ) === (string) ( $p['stem'] ?? '' ) ) {
			global $wpdb;
			$title = sanitize_text_field( pathinfo( $p['name'], PATHINFO_FILENAME ) );
			$wpdb->update( $wpdb->posts, array( 'post_title' => '' !== $title ? $title : __( 'File', 'bftd' ) ), array( 'ID' => (int) $id ) );
			clean_post_cache( (int) $id );
		}
	}

	/**
	 * A title and slug that say nothing about the child: the media library
	 * takes them from the file's name. Written to the row, so no save hooks
	 * run on it. (1.226.11) A file that is not a picture is a "Student file".
	 */
	private static function neutral_title( $id ) {
		global $wpdb;
		$title = wp_attachment_is_image( (int) $id ) ? __( 'Work sample', 'bftd' ) : __( 'Student file', 'bftd' );
		$wpdb->update( $wpdb->posts, array( 'post_title' => $title, 'post_name' => 'bftd-work-' . (int) $id ), array( 'ID' => (int) $id ) );
		clean_post_cache( (int) $id );
	}

	/** A record saved with its student: pictures uploaded to it before then are that student's. */
	public static function claim_for_student( $post_id, $post ) {
		if ( ! $post || 0 !== strpos( (string) $post->post_type, 'bftd_' ) || wp_is_post_revision( $post_id ) ) return;
		$student = (int) BFTD_CPT::student_id( $post_id );
		if ( $student <= 0 ) return;
		$ids = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array( 'key' => self::RECORD_KEY, 'value' => (int) $post_id ),
				array( 'key' => self::KEY, 'value' => '0' ),
			),
		) );
		foreach ( $ids as $id ) update_post_meta( $id, self::KEY, $student );
	}

	/* ------------------------------------------------------------------ */
	/* The addresses handed out                                            */
	/* ------------------------------------------------------------------ */

	/** A signed address for one size, made once per request. */
	public static function url( $id, $size = 'full' ) {
		$k = (int) $id . '|' . $size . '|' . get_current_user_id();
		if ( ! isset( self::$urls[ $k ] ) ) self::$urls[ $k ] = BFTD_Attachments::signed_url( (int) $id, $size, self::TTL );
		return self::$urls[ $k ];
	}

	/** The plain file address of one size: what report text stores. */
	public static function file_url( $id, $size = 'full' ) {
		$rel  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$file = wp_basename( (string) BFTD_Attachments::size_path( $id, $size ) );
		return wp_get_upload_dir()['baseurl'] . '/' . dirname( $rel ) . '/' . $file;
	}

	/**
	 * wp_get_attachment_url. Every image's address passes here, so a public one
	 * costs one strpos: a private file's address always has the folder in it.
	 */
	public static function filter_url( $url, $id ) {
		if ( false === strpos( (string) $url, '/' . BFTD_Attachments::DIR . '/' ) ) return $url;
		return self::is_private( $id ) ? self::url( $id, 'full' ) : $url;
	}

	/**
	 * image_downsize, which wp_get_attachment_image_src, wp_get_attachment_image
	 * and the media window all ask. Core would build a size's address from the
	 * file address, which is now a signed link; this answers for every size.
	 */
	public static function downsize( $out, $id, $size ) {
		if ( false !== $out ) return $out;
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( 0 !== strpos( $rel, BFTD_Attachments::DIR . '/' ) || ! self::is_private( $id ) ) return $out;

		$meta = wp_get_attachment_metadata( $id );
		// A PDF (1.226.11): its preview pictures where it has them, as core
		// would give them; nothing where it has none, which is core's answer.
		if ( ! wp_attachment_is_image( $id ) ) {
			if ( empty( $meta['sizes']['full']['file'] ) ) return $out;
			$name = 'full' === $size ? 'full' : self::size_name( $id, $meta, $size );
			$name = 'full' === $name ? self::PREVIEW : $name;
			$s    = self::PREVIEW === $name ? $meta['sizes']['full'] : $meta['sizes'][ $name ];
			return array( self::url( $id, $name ), (int) ( $s['width'] ?? 0 ), (int) ( $s['height'] ?? 0 ), self::PREVIEW !== $name );
		}
		$name = self::size_name( $id, $meta, $size );
		if ( 'full' !== $name ) {
			$s = $meta['sizes'][ $name ];
			return array( self::url( $id, $name ), (int) $s['width'], (int) $s['height'], true );
		}
		$w = is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0;
		$h = is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0;
		if ( 'full' !== $size && $w && $h ) list( $w, $h ) = image_constrain_size_for_editor( $w, $h, $size );
		return array( self::url( $id, 'full' ), $w, $h, false );
	}

	/** Which of the image's sizes answers a request: a name it has, or the closest to a width and height; 'full' otherwise. */
	private static function size_name( $id, $meta, $size ) {
		if ( 'full' === $size || ! is_array( $meta ) || empty( $meta['sizes'] ) ) return 'full';
		if ( is_string( $size ) ) return isset( $meta['sizes'][ $size ]['file'] ) ? $size : 'full';
		$data = image_get_intermediate_size( $id, $size );
		if ( empty( $data['file'] ) ) return 'full';
		foreach ( $meta['sizes'] as $k => $s ) {
			if ( isset( $s['file'] ) && $s['file'] === $data['file'] ) return $k;
		}
		return 'full';
	}

	/**
	 * srcset. Core only makes one when the image's address is a file next to
	 * its sizes, which a signed link is not, so it is made here from the
	 * sizes with the same shape, each its own signed link.
	 */
	public static function image_attributes( $attr, $attachment, $size ) {
		if ( ! $attachment instanceof WP_Post || ! empty( $attr['srcset'] ) || ! self::is_private( $attachment->ID ) ) return $attr;
		$meta = wp_get_attachment_metadata( $attachment->ID );
		if ( empty( $meta['width'] ) || empty( $meta['height'] ) || empty( $meta['sizes'] ) ) return $attr;
		$src = image_downsize( $attachment->ID, $size );
		if ( ! $src || ! $src[1] || ! $src[2] ) return $attr;

		$max  = (int) apply_filters( 'max_srcset_image_width', 2048, array( $src[1], $src[2] ) );
		$set  = array();
		$all  = array( 'full' => array( 'width' => $meta['width'], 'height' => $meta['height'] ) ) + (array) $meta['sizes'];
		foreach ( $all as $name => $s ) {
			$sw = (int) ( $s['width'] ?? 0 );
			$sh = (int) ( $s['height'] ?? 0 );
			if ( ! $sw || ! $sh || $sw > $max || isset( $set[ $sw ] ) ) continue;
			if ( ! wp_image_matches_ratio( $src[1], $src[2], $sw, $sh ) ) continue;
			$set[ $sw ] = self::url( $attachment->ID, $name ) . ' ' . $sw . 'w';
		}
		if ( count( $set ) < 2 ) return $attr;
		ksort( $set );
		$attr['srcset'] = implode( ', ', $set );
		if ( empty( $attr['sizes'] ) ) {
			$sizes = wp_calculate_image_sizes( array( $src[1], $src[2] ), null, $meta, $attachment->ID );
			if ( $sizes ) $attr['sizes'] = $sizes;
		}
		return $attr;
	}

	/** The original of a scaled photo is not served on its own; the full size stands in. */
	public static function original_url( $url, $id ) {
		return self::is_private( $id ) ? self::url( $id, 'full' ) : $url;
	}

	/** The REST media endpoint: one of these, asked for by somebody who cannot see the child, is not there. */
	public static function rest_guard( $response, $post ) {
		if ( ! $post instanceof WP_Post || ! self::is_private( $post->ID ) || self::can_view( $post->ID ) ) return $response;
		return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), array( 'status' => 404 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Pictures in report text                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Every <img> (and link) in some HTML that points at a private report
	 * image, by its file address or by a signed link made for somebody else,
	 * now points at a signed link for this viewer. Its srcset goes: the src is
	 * the size the tutor chose. Anything else is left exactly as it was, and
	 * HTML with neither the folder nor a signed link in it is not even parsed.
	 */
	public static function sign_html( $html ) {
		if ( ! is_string( $html ) || '' === $html ) return $html;
		if ( false === strpos( $html, '/' . BFTD_Attachments::DIR . '/' ) && false === strpos( $html, 'bftd_file=' ) ) return $html;
		return self::rewrite_block_attrs( self::rewrite_html( $html, true ), true );
	}

	/** The other way, for saving: a signed link back to the file address, which does not expire. */
	public static function unsign_html( $html ) {
		if ( ! is_string( $html ) || false === strpos( $html, 'bftd_file=' ) ) return $html;
		return self::rewrite_block_attrs( self::rewrite_html( $html, false ), false );
	}

	/**
	 * content_save_pre and excerpt_save_pre hand the text over slashed (1.226.11):
	 * a page saved from an editor that was given signed links stores the file
	 * addresses again. Last, after kses (which signs as it passes pre_kses).
	 */
	public static function unsign_slashed( $data ) {
		if ( ! is_string( $data ) || false === strpos( $data, 'bftd_file=' ) ) return $data;
		return wp_slash( self::unsign_html( wp_unslash( $data ) ) );
	}

	/** One media block as it is drawn, in a page, a template or a widget (1.226.11). */
	public static function sign_block( $html, $block ) {
		if ( ! is_string( $html ) || '' === $html || ! in_array( $block['blockName'] ?? '', self::MEDIA_BLOCKS, true ) ) return $html;
		return self::sign_html( $html );
	}

	/**
	 * A file address printed on its own through esc_url (a link field, a
	 * resource's "open it"), 1.226.11. Only for display: what is saved
	 * (esc_url_raw, the db context) keeps the file address.
	 */
	public static function sign_clean_url( $url, $original = '', $context = 'display' ) {
		if ( self::$quiet || 'display' !== $context || false === strpos( (string) $url, '/' . BFTD_Attachments::DIR . '/' ) ) return $url;
		$hit = self::match( html_entity_decode( (string) $url ) );
		return $hit ? esc_url( self::url( $hit[0], $hit[1] ) ) : $url;
	}

	/** The REST answers the block editor loads a post from, for every type it edits (1.226.11). */
	public static function rest_editor_hooks() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			if ( 'attachment' !== $type ) add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'rest_raw' ), 10, 3 );
		}
	}

	/** The raw text the editor edits, signed for whoever is editing; saving puts the file addresses back (unsign_slashed). */
	public static function rest_raw( $response, $post, $request ) {
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || 'edit' !== $request['context'] ) return $response;
		$d = $response->get_data();
		foreach ( array( 'content', 'excerpt' ) as $k ) {
			if ( isset( $d[ $k ]['raw'] ) && is_string( $d[ $k ]['raw'] ) ) $d[ $k ]['raw'] = self::sign_html( $d[ $k ]['raw'] );
		}
		$response->set_data( $d );
		return $response;
	}

	/**
	 * A setting written as text with addresses in it (the email templates and
	 * footer, 1.226.11): a signed link pasted in becomes the file address, so
	 * what is stored does not expire; publicise_exceptions then makes the file
	 * public, since a mail program cannot sign in.
	 */
	public static function unsign_text( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) $value[ $k ] = self::unsign_text( $v );
			return $value;
		}
		if ( ! is_string( $value ) || false === strpos( $value, 'bftd_file=' ) ) return $value;
		return preg_replace_callback( '#https?://[^\s"\'<>]+#i', function ( $m ) {
			$url = html_entity_decode( $m[0] );
			$hit = false !== strpos( $url, 'bftd_file=' ) ? self::match( $url ) : null;
			return $hit ? self::file_url( $hit[0], $hit[1] ) : $m[0];
		}, $value );
	}

	/** Which attribute of which tag carries a file's address (1.226.11: more than img and a). */
	private static function url_attrs( $tag ) {
		switch ( $tag ) {
			case 'IMG':    return array( 'src' );
			case 'A':      return array( 'href' );
			case 'VIDEO':  return array( 'src', 'poster' );
			case 'AUDIO':
			case 'SOURCE':
			case 'TRACK':
			case 'EMBED':
			case 'IFRAME': return array( 'src' );
			case 'OBJECT': return array( 'data' );
		}
		return array();
	}

	private static function rewrite_html( $html, $sign ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) return $html;
		$p = new WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag() ) {
			$tag = $p->get_tag();
			foreach ( self::url_attrs( $tag ) as $attr ) {
				$v = $p->get_attribute( $attr );
				if ( ! is_string( $v ) || '' === $v ) continue;
				$hit = self::match( $v, 'IMG' === $tag ? (string) $p->get_attribute( 'class' ) : '' );
				if ( ! $hit || ( ! $sign && ! $hit[2] ) ) continue;
				// set_attribute passes an address through esc_url, which
				// sign_clean_url would sign straight back (1.226.11).
				self::$quiet = true;
				try {
					$p->set_attribute( $attr, $sign ? self::url( $hit[0], $hit[1] ) : self::file_url( $hit[0], $hit[1] ) );
				} finally {
					self::$quiet = false;
				}
				if ( 'IMG' === $tag || 'SOURCE' === $tag ) {
					$p->remove_attribute( 'srcset' );
					$p->remove_attribute( 'sizes' );
				}
			}
		}
		return $p->get_updated_html();
	}

	/**
	 * The addresses a block keeps in its comment rather than its HTML (a cover's
	 * url, a file block's href), 1.226.11, so the editor finds the same signed
	 * link in both and the block still checks out as valid; and back on save.
	 */
	private static function rewrite_block_attrs( $html, $sign ) {
		if ( false === strpos( $html, '<!-- wp:' ) || ! function_exists( 'serialize_block_attributes' ) ) return $html;
		return preg_replace_callback( '#<!--\s+(wp:[a-z][a-z0-9_/-]*)\s+(\{.*?\})\s+(/?)-->#s', function ( $m ) use ( $sign ) {
			if ( false === strpos( $m[2], '/' . BFTD_Attachments::DIR . '/' ) && false === strpos( $m[2], 'bftd_file=' ) ) return $m[0];
			$attrs = json_decode( $m[2], true );
			if ( ! is_array( $attrs ) ) return $m[0];
			$changed = false;
			$attrs   = self::rewrite_values( $attrs, $sign, $changed );
			return $changed ? '<!-- ' . $m[1] . ' ' . serialize_block_attributes( $attrs ) . ' ' . $m[3] . '-->' : $m[0];
		}, $html );
	}

	private static function rewrite_values( $v, $sign, &$changed ) {
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) $v[ $k ] = self::rewrite_values( $x, $sign, $changed );
			return $v;
		}
		if ( ! is_string( $v ) || ( false === strpos( $v, '/' . BFTD_Attachments::DIR . '/' ) && false === strpos( $v, 'bftd_file=' ) ) ) return $v;
		$hit = self::match( $v );
		if ( ! $hit || ( ! $sign && ! $hit[2] ) ) return $v;
		$changed = true;
		return $sign ? self::url( $hit[0], $hit[1] ) : self::file_url( $hit[0], $hit[1] );
	}

	/** Is this address on this site? A relative one is. */
	private static function ours( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host ) return true;
		return strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * The private report image an address is for: array( id, size, signed ),
	 * or null. A file address is matched by its wp-image-N class where it has
	 * one, checked against the file, or by the random name.
	 */
	private static function match( $url, $class = '' ) {
		if ( false !== strpos( $url, 'bftd_file=' ) ) {
			if ( ! self::ours( $url ) ) return null;
			// kses leaves &amp; in a block's comment (1.226.11).
			parse_str( (string) wp_parse_url( str_replace( '&amp;', '&', $url ), PHP_URL_QUERY ), $q );
			$id = (int) ( $q['bftd_file'] ?? 0 );
			if ( ! $id || ! self::is_private( $id ) ) return null;
			$size = sanitize_key( (string) ( $q['size'] ?? 'full' ) );
			return array( $id, '' === $size ? 'full' : $size, true );
		}
		$at = strpos( $url, '/' . BFTD_Attachments::DIR . '/' );
		if ( false === $at || ! self::ours( $url ) ) return null;
		$rel  = preg_replace( '/[?#].*$/', '', substr( $url, $at + 1 ) );
		$hint = preg_match( '/\bwp-image-(\d+)\b/', $class, $m ) ? (int) $m[1] : 0;
		$hit  = self::find_file( $rel, $hint );
		return $hit ? array( $hit[0], $hit[1], false ) : null;
	}

	/** array( id, size ) for a file in the private folder, or null. */
	private static function find_file( $rel, $hint = 0 ) {
		$k = $rel . '|' . $hint;
		if ( isset( self::$files[ $k ] ) ) return self::$files[ $k ];
		$ids  = $hint ? array( $hint ) : array();
		$stem = preg_replace( '/[-.].*$/', '', wp_basename( $rel ) );
		$out  = null;
		if ( $hint && null !== ( $name = self::size_of_file( $hint, $rel ) ) && self::is_private( $hint ) ) {
			$out = array( $hint, $name );
		} elseif ( '' !== $stem ) {
			global $wpdb;
			$like = $wpdb->esc_like( dirname( $rel ) . '/' . $stem ) . '%';
			$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s LIMIT 20", $like ) );
			foreach ( $ids as $id ) {
				$name = self::size_of_file( (int) $id, $rel );
				if ( null !== $name && self::is_private( (int) $id ) ) { $out = array( (int) $id, $name ); break; }
			}
		}
		// Only a match is kept (1.226.11): a file looked up while it was being
		// uploaded, before it was marked, is found once it is.
		if ( $out ) self::$files[ $k ] = $out;
		return $out;
	}

	/** Which size of this attachment a file (uploads-relative) is: 'full', a size's name, or null if it is not one of its files. */
	public static function size_of_file( $id, $rel ) {
		$main = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $main || dirname( $main ) !== dirname( $rel ) ) return null;
		$base = wp_basename( $rel );
		if ( wp_basename( $main ) === $base ) return 'full';
		$meta = wp_get_attachment_metadata( $id );
		if ( ! is_array( $meta ) ) return null;
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $s ) {
			if ( isset( $s['file'] ) && wp_basename( $s['file'] ) === $base ) return (string) $name;
		}
		if ( ! empty( $meta['original_image'] ) && wp_basename( $meta['original_image'] ) === $base ) return 'full';
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Moving images uploaded before 1.226.10                              */
	/* ------------------------------------------------------------------ */

	/** Every record about a child: id => student (0 for a report that has none yet). */
	public static function records() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_type, m.meta_value AS student FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			 WHERE p.post_type LIKE %s",
			BFTD_CPT::STUDENT_KEY, $wpdb->esc_like( 'bftd_' ) . '%'
		) );
		$lib = BFTD_Access::library_types();
		$out = array();
		foreach ( $rows as $r ) {
			if ( in_array( $r->post_type, $lib, true ) ) continue;
			$s = BFTD_CPT::STUDENT === $r->post_type ? (int) $r->ID : (int) $r->student;
			if ( $s > 0 || in_array( $r->post_type, BFTD_Access::report_types(), true ) ) $out[ (int) $r->ID ] = max( 0, $s );
		}
		return $out;
	}

	/** Meta key => field, for every field that stores attachment ids (galleries, media, and rows holding them). */
	public static function media_fields() {
		$out = array();
		$add = function ( $group, $fields ) use ( &$out ) {
			foreach ( (array) $fields as $key => $f ) {
				$t = isset( $f['type'] ) ? $f['type'] : '';
				$keep = in_array( $t, array( 'gallery', 'media' ), true );
				if ( 'rows' === $t ) {
					foreach ( (array) ( $f['columns'] ?? array() ) as $col ) {
						if ( in_array( $col['type'] ?? '', array( 'gallery', 'media' ), true ) ) $keep = true;
					}
				}
				if ( $keep ) $out[ BFTD_Schema::meta_key( $group, $key ) ] = $f;
			}
		};
		foreach ( BFTD_Schema::sections() as $sid => $sec ) $add( $sid, $sec['fields'] ?? array() );
		if ( class_exists( 'BFTD_MetaBoxes' ) ) {
			$add( 'session', BFTD_MetaBoxes::session_fields() );
			$add( 'session', array( 'activities' => array( 'type' => 'rows', 'columns' => BFTD_MetaBoxes::activity_columns() ) ) );
		}
		return (array) apply_filters( 'bftd_report_image_fields', $out );
	}

	/**
	 * Which images the child's records use, and how: id => array(
	 * 'students' => student => true, 'how' => array, 'outside' => array ).
	 * Three ways in: a work sample or media field (rows included), an
	 * attachment uploaded to the record, and a picture in the record's text.
	 * The same fields on anything that is not a child's record (a library
	 * resource's gallery) are 'outside'.
	 */
	public static function scan( $records = null ) {
		global $wpdb;
		$records = null === $records ? self::records() : $records;
		$refs    = array();
		$note    = function ( $id, $post_id, $how ) use ( &$refs, $records ) {
			$id = (int) $id;
			if ( $id <= 0 ) return;
			if ( isset( $records[ $post_id ] ) ) {
				$refs[ $id ]['students'][ $records[ $post_id ] ] = true;
				$refs[ $id ]['how'][ $how . ' on #' . $post_id ] = true;
			} else {
				$refs[ $id ]['outside'][ $how . ' on ' . get_post_type( $post_id ) . ' #' . $post_id ] = true;
			}
		};

		$fields = self::media_fields();
		if ( $fields ) {
			$in   = implode( ',', array_fill( 0, count( $fields ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ($in)", array_keys( $fields ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $r ) {
				foreach ( BFTD_Fields::attachment_ids_in( maybe_unserialize( $r->meta_value ), $fields[ $r->meta_key ] ) as $id ) {
					$note( $id, (int) $r->post_id, 'work sample' );
				}
			}
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.ID, a.post_parent FROM {$wpdb->posts} a JOIN {$wpdb->posts} p ON p.ID = a.post_parent
			 WHERE a.post_type = 'attachment' AND p.post_type LIKE %s", $wpdb->esc_like( 'bftd_' ) . '%'
		) );
		foreach ( $rows as $r ) {
			if ( isset( $records[ (int) $r->post_parent ] ) ) $note( $r->ID, (int) $r->post_parent, 'uploaded' );
		}

		$like  = '%' . $wpdb->esc_like( '<img' ) . '%';
		$type  = $wpdb->esc_like( 'bftd_' ) . '%';
		$texts = array_merge(
			$wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value AS v FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type LIKE %s AND m.meta_value LIKE %s", $type, $like ) ),
			$wpdb->get_results( $wpdb->prepare( "SELECT ID AS post_id, post_content AS v FROM {$wpdb->posts} WHERE post_type LIKE %s AND post_content LIKE %s", $type, $like ) )
		);
		foreach ( $texts as $r ) {
			if ( ! isset( $records[ (int) $r->post_id ] ) ) continue;
			foreach ( self::strings_in( maybe_unserialize( $r->v ) ) as $html ) {
				foreach ( self::images_in( $html ) as $img ) {
					$id = self::public_file_id( $img[0], $img[1] );
					if ( $id ) $note( $id, (int) $r->post_id, 'picture in the text' );
				}
			}
		}
		return $refs;
	}

	/** Every string in a value, arrays walked. */
	private static function strings_in( $v ) {
		if ( is_string( $v ) ) return false !== stripos( $v, '<img' ) ? array( $v ) : array();
		$out = array();
		if ( is_array( $v ) ) foreach ( $v as $x ) $out = array_merge( $out, self::strings_in( $x ) );
		return $out;
	}

	/** Each <img>'s src and class. */
	private static function images_in( $html ) {
		$out = array();
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) return $out;
		$p = new WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag( 'img' ) ) {
			$src = $p->get_attribute( 'src' );
			if ( is_string( $src ) && '' !== $src ) $out[] = array( $src, (string) $p->get_attribute( 'class' ) );
		}
		return $out;
	}

	/** The attachment a public uploads address belongs to (any of its sizes), or 0. */
	public static function public_file_id( $url, $class = '' ) {
		if ( ! self::ours( $url ) ) return 0;
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = rtrim( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ), '/' ) . '/';
		if ( 0 !== strpos( $path, $base ) ) return 0;
		$rel = rawurldecode( substr( $path, strlen( $base ) ) );
		if ( 0 === strpos( $rel, BFTD_Attachments::DIR . '/' ) ) return 0;

		if ( preg_match( '/\bwp-image-(\d+)\b/', $class, $m ) && null !== self::size_of_file( (int) $m[1], $rel ) ) return (int) $m[1];
		global $wpdb;
		$tries = array_unique( array(
			$rel,
			preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $rel ),
			preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '-scaled$1', $rel ),
		) );
		foreach ( $tries as $t ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $t ) );
			if ( $id && null !== self::size_of_file( $id, $rel ) ) return $id;
		}
		return 0;
	}

	/**
	 * What to do with each image the records use: 'move' => id => student,
	 * 'skip' => id => why, 'already' => count of images already private.
	 */
	public static function plan( $ids = null, $quick = false ) {
		$records = self::records();
		$skipped = $quick ? array_map( 'intval', (array) get_option( self::SKIP_KEY, array() ) ) : array();
		$refs    = self::scan( $records );
		$out     = array( 'move' => array(), 'skip' => array(), 'already' => 0, 'how' => array() );
		foreach ( $refs as $id => $r ) {
			if ( null !== $ids && ! in_array( (int) $id, array_map( 'intval', (array) $ids ), true ) ) continue;
			if ( empty( $r['how'] ) ) continue;   // only used outside a child's records: not ours to move
			if ( $quick && in_array( (int) $id, $skipped, true ) ) continue;
			$why = self::skip_reason( (int) $id, $r, $records, $quick );
			if ( 'already' === $why ) { $out['already']++; continue; }
			if ( '' !== $why ) { $out['skip'][ (int) $id ] = $why; continue; }
			$students = array_keys( array_filter( $r['students'] ) );
			$out['move'][ (int) $id ] = (int) $students[0];
			$out['how'][ (int) $id ]  = implode( '; ', array_keys( $r['how'] ) );
		}
		ksort( $out['move'] );
		return $out;
	}

	/** Why an image is left where it is: '' to move it, 'already' when it already is private. */
	private static function skip_reason( $id, $r, $records, $quick = false ) {
		if ( 'attachment' !== get_post_type( $id ) ) return 'not in the media library';
		if ( get_post_meta( $id, BFTD_Attachments::LINK_KEY, true ) ) return 'a message file (wp bftd private-attachments moves those)';
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( 0 === strpos( $rel, BFTD_Attachments::DIR . '/' ) ) return 'already';
		// (1.226.11) A PDF or any other file on a child's record is the child's too.
		if ( '' === $rel || ! file_exists( wp_get_upload_dir()['basedir'] . '/' . $rel ) ) return 'its file is missing';
		$students = array_keys( array_filter( $r['students'] ?? array() ) );
		if ( count( $students ) > 1 ) return 'used for more than one student (#' . implode( ', #', $students ) . ')';
		if ( ! $students ) return 'its record has no student yet';
		if ( ! empty( $r['outside'] ) ) return 'also used ' . implode( '; ', array_keys( $r['outside'] ) );
		return $quick ? '' : self::used_elsewhere( $id, $records );
	}

	/**
	 * Anywhere else this image is used: the parent it was uploaded to, a
	 * featured image, the portal's brand, the site icon or logo, or its
	 * address in any page, meta or setting that is not a child's record.
	 * '' when there is none.
	 */
	private static function used_elsewhere( $id, $records ) {
		global $wpdb;
		$parent = (int) get_post_field( 'post_parent', $id );
		if ( $parent && ! isset( $records[ $parent ] ) ) return 'uploaded to ' . get_post_type( $parent ) . ' #' . $parent;

		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s", (string) $id ) ) as $p ) {
			if ( ! isset( $records[ (int) $p ] ) ) return 'featured image of #' . (int) $p;
		}
		$brand = get_option( class_exists( 'BFTD_Brand' ) ? BFTD_Brand::OPTION_KEY : 'bftd_brand' );
		if ( is_array( $brand ) ) {
			foreach ( $brand as $k => $v ) {
				if ( is_scalar( $v ) && (int) $v === $id && ( '_id' === substr( (string) $k, -3 ) || 'login_logo' === $k ) ) return 'the portal brand (' . $k . ')';
			}
		}
		if ( (int) get_option( 'site_icon' ) === $id ) return 'the site icon';
		if ( (int) get_theme_mod( 'custom_logo' ) === $id ) return 'the site logo';

		$likes = function ( $col ) use ( $wpdb, $id ) {
			$or = array();
			foreach ( self::files_of( $id ) as $rel ) $or[] = $wpdb->prepare( "$col LIKE %s", '%' . $wpdb->esc_like( $rel ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL
			return $or ? '(' . implode( ' OR ', $or ) . ')' : '(1=0)';
		};
		$cls = $wpdb->prepare( '(post_content LIKE %s OR post_content LIKE %s)', '%' . $wpdb->esc_like( 'wp-image-' . $id . '"' ) . '%', '%' . $wpdb->esc_like( 'wp-image-' . $id . ' ' ) . '%' );
		foreach ( $wpdb->get_results( "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment') AND ( " . $likes( 'post_content' ) . " OR $cls )" ) as $p ) { // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! isset( $records[ (int) $p->ID ] ) ) return 'in the text of ' . $p->post_type . ' #' . (int) $p->ID;
		}
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, p.post_type FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type NOT IN ('revision','attachment') AND m.post_id <> %d AND " . $likes( 'm.meta_value' ), $id ) ) as $p ) { // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! isset( $records[ (int) $p->post_id ] ) ) return 'in a field of ' . $p->post_type . ' #' . (int) $p->post_id;
		}
		$opt = $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND " . $likes( 'option_value' ) . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $opt ) return 'in the setting ' . $opt;
		return '';
	}

	/** Every file of an attachment, uploads-relative: the file, its sizes, a scaled photo's original, the image editor's backups. */
	public static function files_of( $id ) {
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $rel ) return array();
		$dir  = dirname( $rel );
		$out  = array( $rel );
		$meta = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) ) {
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) if ( ! empty( $s['file'] ) ) $out[] = $dir . '/' . wp_basename( $s['file'] );
			if ( ! empty( $meta['original_image'] ) ) $out[] = $dir . '/' . wp_basename( $meta['original_image'] );
		}
		$backup = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		if ( is_array( $backup ) ) foreach ( $backup as $b ) if ( ! empty( $b['file'] ) ) $out[] = $dir . '/' . wp_basename( $b['file'] );
		return array_values( array_unique( $out ) );
	}

	/**
	 * Move one image and every file that goes with it into the private
	 * folder under a random name, and point the records' text at it.
	 *
	 * In this order, so nothing is lost if it stops part way: copy every
	 * file and check each copy matches; write down what is about to change
	 * (MOVED_KEY); switch the attachment over; rewrite the text; and only
	 * then remove the old files. Run again, an interrupted one is finished
	 * (finish()).
	 *
	 * (1.226.11) $kind 'general' moves a file that is not a child's: it is
	 * marked PRIVATE_KEY in place of KEY, keeps its title, and its address is
	 * rewritten everywhere it is written down (rewrite_texts with no records).
	 * The log is the 1.226.10 one with 'kind' added; a log without it is a
	 * child's.
	 *
	 * @return string|WP_Error 'moved' or 'already'
	 */
	public static function move_one( $id, $student, $records = null, $kind = 'child' ) {
		$id  = (int) $id;
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $rel || path_is_absolute( $rel ) || preg_match( '#(^|/)\.\.(/|$)#', $rel ) ) return new WP_Error( 'bftd_path', 'unexpected file path' );
		if ( 0 === strpos( $rel, BFTD_Attachments::DIR . '/' ) ) return 'already';
		$base = wp_get_upload_dir()['basedir'];
		if ( ! file_exists( $base . '/' . $rel ) ) return new WP_Error( 'bftd_missing', 'its file is missing' );
		if ( ! BFTD_Attachments::protect_dir() ) return new WP_Error( 'bftd_dir', 'the private folder could not be made or locked' );

		$sub     = preg_match( '#^(\d{4}/\d{2})/#', $rel, $m ) ? $m[1] : gmdate( 'Y/m' );
		$new_dir = BFTD_Attachments::DIR . '/' . $sub;
		if ( ! wp_mkdir_p( $base . '/' . $new_dir ) ) return new WP_Error( 'bftd_dir', 'could not make ' . $new_dir );

		$stem    = BFTD_Attachments::random_name();
		$old_dir = dirname( $rel );
		$map     = array();   // old => new, uploads-relative
		$name    = function ( $file, $slot ) use ( &$map, $old_dir, $new_dir, $stem ) {
			$old = $old_dir . '/' . wp_basename( $file );
			if ( ! isset( $map[ $old ] ) ) {
				$map[ $old ] = $new_dir . '/' . $stem . ( '' === $slot ? '' : '-' . $slot ) . '.' . strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
			}
			return wp_basename( $map[ $old ] );
		};

		$meta     = wp_get_attachment_metadata( $id );
		$backup   = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$main     = $name( $rel, '' );
		$new_meta = $meta;
		if ( is_array( $meta ) ) {
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $k => $s ) {
				if ( ! empty( $s['file'] ) ) $new_meta['sizes'][ $k ]['file'] = $name( $s['file'], sanitize_key( $k ) );
			}
			if ( ! empty( $meta['original_image'] ) ) $new_meta['original_image'] = $name( $meta['original_image'], 'original' );
			$new_meta['file'] = $new_dir . '/' . $main;
		}
		$new_backup = $backup;
		if ( is_array( $backup ) ) {
			foreach ( $backup as $k => $b ) {
				if ( ! empty( $b['file'] ) ) $new_backup[ $k ]['file'] = $name( $b['file'], 'bk-' . sanitize_key( $k ) );
			}
		}

		// Copies first, each checked against its original.
		$made = array();
		foreach ( $map as $old => $new ) {
			$from = $base . '/' . $old;
			$to   = $base . '/' . $new;
			if ( ! file_exists( $from ) ) continue;   // a size that was already missing stays missing
			if ( ! @copy( $from, $to ) || ! self::same_file( $from, $to ) ) {
				@unlink( $to );
				foreach ( $made as $f ) @unlink( $f );
				return new WP_Error( 'bftd_copy', 'could not copy ' . $old );
			}
			$made[] = $to;
		}

		$post = get_post( $id );
		$log  = array(
			'state'      => 'copied',
			'student'    => (int) $student,
			'files'      => $map,
			'old_file'   => $rel,
			'new_file'   => $new_dir . '/' . $main,
			'old_meta'   => $meta,
			'new_meta'   => $new_meta,
			'old_backup' => $backup,
			'new_backup' => $new_backup,
			'old_title'  => $post ? $post->post_title : '',
			'old_slug'   => $post ? $post->post_name : '',
			'had_name'   => '' !== (string) get_post_meta( $id, BFTD_Attachments::NAME_KEY, true ),
			'time'       => time(),
			'texts'      => array(),
			'kind'       => 'general' === $kind ? 'general' : 'child',
		);
		update_post_meta( $id, self::MOVED_KEY, $log );
		return self::finish( $id, $records );
	}

	/** Was this log written for a file that is not a child's (1.226.11)? */
	private static function is_general_log( $log ) {
		return is_array( $log ) && 'general' === ( $log['kind'] ?? '' );
	}

	/** Carry a move on from wherever it stopped. Safe to run on a finished one. */
	public static function finish( $id, $records = null ) {
		$log = get_post_meta( $id, self::MOVED_KEY, true );
		if ( ! is_array( $log ) ) return new WP_Error( 'bftd_log', 'no record of a move' );
		$base = wp_get_upload_dir()['basedir'];

		if ( 'copied' === $log['state'] ) {
			// Every copy still there? If not, nothing has been switched yet: start again.
			foreach ( $log['files'] as $old => $new ) {
				if ( file_exists( $base . '/' . $old ) && ! self::same_file( $base . '/' . $old, $base . '/' . $new ) ) {
					foreach ( $log['files'] as $n ) @unlink( $base . '/' . $n );
					update_post_meta( $id, '_wp_attached_file', $log['old_file'] );
					if ( is_array( $log['old_meta'] ) ) update_post_meta( $id, '_wp_attachment_metadata', $log['old_meta'] );
					if ( is_array( $log['old_backup'] ) ) update_post_meta( $id, '_wp_attachment_backup_sizes', $log['old_backup'] );
					delete_post_meta( $id, self::is_general_log( $log ) ? self::PRIVATE_KEY : self::KEY );
					delete_post_meta( $id, self::MOVED_KEY );
					return new WP_Error( 'bftd_copy', 'a copy did not match its original; left where it was' );
				}
			}
			// Straight to the meta rows: these are exact values, not something
			// for other plugins' metadata filters to regenerate.
			update_post_meta( $id, '_wp_attached_file', $log['new_file'] );
			if ( is_array( $log['new_meta'] ) ) update_post_meta( $id, '_wp_attachment_metadata', $log['new_meta'] );
			if ( is_array( $log['new_backup'] ) ) update_post_meta( $id, '_wp_attachment_backup_sizes', $log['new_backup'] );
			$general = self::is_general_log( $log );
			if ( $general ) update_post_meta( $id, self::PRIVATE_KEY, 1 );
			else update_post_meta( $id, self::KEY, (int) $log['student'] );
			if ( empty( $log['had_name'] ) ) {
				$display = is_array( $log['old_meta'] ) && ! empty( $log['old_meta']['original_image'] ) ? $log['old_meta']['original_image'] : $log['old_file'];
				update_post_meta( $id, BFTD_Attachments::NAME_KEY, sanitize_file_name( wp_basename( $display ) ) );
			}
			if ( ! $general ) self::neutral_title( $id );   // a library file keeps its title (1.226.11)
			$log['texts'] = $general
				? self::rewrite_texts( $log['files'], array(), true )
				: self::rewrite_texts( $log['files'], null === $records ? self::records() : $records );
			$log['state'] = 'moved';
			update_post_meta( $id, self::MOVED_KEY, $log );
		}

		if ( 'moved' === $log['state'] ) {
			// Only now do the old files go, and only those whose copy is there.
			foreach ( $log['files'] as $old => $new ) {
				if ( file_exists( $base . '/' . $new ) && file_exists( $base . '/' . $old ) ) @unlink( $base . '/' . $old );
			}
			$log['state'] = 'done';
			update_post_meta( $id, self::MOVED_KEY, $log );
		}
		clean_post_cache( $id );
		self::$files = array();   // (1.226.11) its files are somewhere else now
		return 'moved';
	}

	/**
	 * Put a moved image back where it was, its text with it. Copies back and
	 * checks them before anything is switched, as the move does.
	 *
	 * @return string|WP_Error 'restored'
	 */
	public static function undo_one( $id, $records = null ) {
		$id  = (int) $id;
		$log = get_post_meta( $id, self::MOVED_KEY, true );
		if ( ! is_array( $log ) ) return new WP_Error( 'bftd_log', 'no record of a move' );
		$base = wp_get_upload_dir()['basedir'];

		foreach ( $log['files'] as $old => $new ) {
			$from = $base . '/' . $new;
			$to   = $base . '/' . $old;
			if ( ! file_exists( $from ) ) continue;
			if ( file_exists( $to ) ) {
				if ( self::same_file( $from, $to ) ) continue;
				return new WP_Error( 'bftd_taken', 'another file now has the old name ' . $old );
			}
			if ( ! wp_mkdir_p( dirname( $to ) ) || ! @copy( $from, $to ) || ! self::same_file( $from, $to ) ) {
				return new WP_Error( 'bftd_copy', 'could not copy back ' . $new );
			}
		}

		update_post_meta( $id, '_wp_attached_file', $log['old_file'] );
		if ( is_array( $log['old_meta'] ) ) update_post_meta( $id, '_wp_attachment_metadata', $log['old_meta'] );
		if ( is_array( $log['old_backup'] ) ) update_post_meta( $id, '_wp_attachment_backup_sizes', $log['old_backup'] );
		if ( empty( $log['had_name'] ) ) delete_post_meta( $id, BFTD_Attachments::NAME_KEY );
		if ( self::is_general_log( $log ) ) {
			delete_post_meta( $id, self::PRIVATE_KEY );
			self::rewrite_texts( array_flip( $log['files'] ), array(), true );
		} else {
			delete_post_meta( $id, self::KEY );
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_title' => $log['old_title'], 'post_name' => $log['old_slug'] ), array( 'ID' => $id ) );
			self::rewrite_texts( array_flip( $log['files'] ), null === $records ? self::records() : $records );
		}
		foreach ( $log['files'] as $old => $new ) {
			if ( file_exists( $base . '/' . $old ) && file_exists( $base . '/' . $new ) ) @unlink( $base . '/' . $new );
		}
		delete_post_meta( $id, self::MOVED_KEY );
		clean_post_cache( $id );
		self::$files = array();
		return 'restored';
	}

	private static function same_file( $a, $b ) {
		return is_file( $a ) && is_file( $b ) && filesize( $a ) === filesize( $b ) && md5_file( $a ) === md5_file( $b );
	}

	/**
	 * Point the text of every child's record (its fields and its content)
	 * from the old files' addresses to the new ones. Matched on the path
	 * under uploads, so an http, https or relative address all change.
	 *
	 * (1.226.11) $everywhere: a file that is not a child's is rewritten
	 * wherever it is written down: every post's content and excerpt (pages,
	 * templates, revisions, library items), every post's meta, and every
	 * setting but transients and the kept histories. Not the activity log,
	 * which is its own table and keeps what was said at the time.
	 *
	 * @param array $map old => new, uploads-relative
	 * @return string[] what changed, as meta:ID, post:ID and option:name
	 */
	private static function rewrite_texts( $map, $records, $everywhere = false ) {
		global $wpdb;
		$seg   = wp_basename( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) ) . '/';
		$pairs = array();
		foreach ( $map as $old => $new ) $pairs[ $seg . $old ] = $seg . $new;
		if ( ! $pairs ) return array();
		// Longest first, so one name that begins another is never half replaced.
		uksort( $pairs, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
		if ( $everywhere ) return self::rewrite_everywhere( $pairs );

		$or_m = array();
		$or_p = array();
		foreach ( array_keys( $pairs ) as $from ) {
			$or_m[] = $wpdb->prepare( 'm.meta_value LIKE %s', '%' . $wpdb->esc_like( $from ) . '%' );
			$or_p[] = $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( $from ) . '%' );
		}
		$type = $wpdb->esc_like( 'bftd_' ) . '%';
		$done = array();

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_id, m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type LIKE %s AND (" . implode( ' OR ', $or_m ) . ')', $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			if ( ! isset( $records[ (int) $r->post_id ] ) ) continue;
			$v   = maybe_unserialize( $r->meta_value );
			$new = self::replace_deep( $v, $pairs );
			if ( $new === $v ) continue;
			update_metadata_by_mid( 'post', (int) $r->meta_id, $new );
			wp_cache_delete( (int) $r->post_id, 'post_meta' );
			$done[] = 'meta:' . (int) $r->meta_id;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type LIKE %s AND (" . implode( ' OR ', $or_p ) . ')', $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			if ( ! isset( $records[ (int) $r->ID ] ) ) continue;
			$new = strtr( $r->post_content, $pairs );
			if ( $new === $r->post_content ) continue;
			$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => (int) $r->ID ) );
			clean_post_cache( (int) $r->ID );
			$done[] = 'post:' . (int) $r->ID;
		}
		return $done;
	}

	/** rewrite_texts for a file that is not a child's (1.226.11). Straight to the rows: no save hooks. */
	private static function rewrite_everywhere( $pairs ) {
		global $wpdb;
		$like = function ( $col ) use ( $wpdb, $pairs ) {
			$or = array();
			foreach ( array_keys( $pairs ) as $from ) $or[] = $wpdb->prepare( "$col LIKE %s", '%' . $wpdb->esc_like( $from ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL
			return '(' . implode( ' OR ', $or ) . ')';
		};
		$done = array();

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key <> %s AND " . $like( 'meta_value' ), self::MOVED_KEY ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			$v   = maybe_unserialize( $r->meta_value );
			$new = self::replace_deep( $v, $pairs );
			if ( $new === $v ) continue;
			$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $new ) ), array( 'meta_id' => (int) $r->meta_id ) );
			wp_cache_delete( (int) $r->post_id, 'post_meta' );
			$done[] = 'meta:' . (int) $r->meta_id;
		}
		$rows = $wpdb->get_results( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE " . $like( 'post_content' ) . ' OR ' . $like( 'post_excerpt' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			$c = strtr( $r->post_content, $pairs );
			$e = strtr( $r->post_excerpt, $pairs );
			if ( $c === $r->post_content && $e === $r->post_excerpt ) continue;
			$wpdb->update( $wpdb->posts, array( 'post_content' => $c, 'post_excerpt' => $e ), array( 'ID' => (int) $r->ID ) );
			clean_post_cache( (int) $r->ID );
			$done[] = 'post:' . (int) $r->ID;
		}
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name NOT LIKE '%\\_history' AND " . $like( 'option_value' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			$v   = maybe_unserialize( $r->option_value );
			$new = self::replace_deep( $v, $pairs );
			if ( $new === $v ) continue;
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $new ) ), array( 'option_name' => $r->option_name ) );
			wp_cache_delete( $r->option_name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$done[] = 'option:' . $r->option_name;
		}
		return $done;
	}

	private static function replace_deep( $v, $pairs ) {
		if ( is_string( $v ) ) return strtr( $v, $pairs );
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) $v[ $k ] = self::replace_deep( $x, $pairs );
		}
		return $v;
	}

	/** Moves left unfinished by an interrupted run, finished first. */
	private static function unfinished() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::MOVED_KEY ) );
		$out = array();
		foreach ( $ids as $id ) {
			$log = get_post_meta( (int) $id, self::MOVED_KEY, true );
			if ( is_array( $log ) && 'done' !== ( $log['state'] ?? '' ) ) $out[] = (int) $id;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Everything else, and what stays public (1.226.11)                   */
	/* ------------------------------------------------------------------ */

	/**
	 * The files that stay public, id => why. Only what is fetched without
	 * anybody signed in: the portal and login logos (the sign in screen),
	 * the site icon (the browser tab, the sign in screen) and the site logo,
	 * and any file the email templates or the email footer point at (a mail
	 * program fetches without a session; the emails as shipped carry no
	 * picture, the wordmark is text). Filterable: bftd_public_media.
	 */
	public static function public_ids( $fresh = false ) {
		if ( null !== self::$public && ! $fresh ) return self::$public;
		$out   = array();
		$brand = get_option( class_exists( 'BFTD_Brand' ) ? BFTD_Brand::OPTION_KEY : 'bftd_brand' );
		if ( is_array( $brand ) ) {
			foreach ( $brand as $k => $v ) {
				if ( is_scalar( $v ) && (int) $v > 0 && ( '_id' === substr( (string) $k, -3 ) || 'login_logo' === $k ) ) $out[ (int) $v ] = 'the portal brand (' . $k . ')';
			}
		}
		if ( (int) get_option( 'site_icon' ) > 0 ) $out[ (int) get_option( 'site_icon' ) ] = 'the site icon';
		if ( (int) get_theme_mod( 'custom_logo' ) > 0 ) $out[ (int) get_theme_mod( 'custom_logo' ) ] = 'the site logo';
		if ( (int) get_option( 'site_logo' ) > 0 ) $out[ (int) get_option( 'site_logo' ) ] = 'the site logo';   // a block theme's Site Logo
		foreach ( array( 'bftd_email_templates', 'bftd_email_brand' ) as $opt ) {
			foreach ( self::ids_in_text( get_option( $opt ) ) as $id ) $out[ $id ] = 'in the email setting ' . $opt;
		}
		self::$public = (array) apply_filters( 'bftd_public_media', $out );
		return self::$public;
	}

	/** The attachments a setting's text points at, public or private, by address or signed link. */
	private static function ids_in_text( $v ) {
		$out = array();
		if ( is_array( $v ) ) {
			foreach ( $v as $x ) $out = array_merge( $out, self::ids_in_text( $x ) );
			return array_values( array_unique( $out ) );
		}
		if ( ! is_string( $v ) || ( false === strpos( $v, '/' . wp_basename( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) ) . '/' ) && false === strpos( $v, 'bftd_file=' ) ) ) return $out;
		preg_match_all( '#(?:https?://[^\s"\'<>()]+|(?<=["\'])/[^\s"\'<>()]+)#i', $v, $m );
		foreach ( $m[0] as $url ) {
			$url = html_entity_decode( $url );
			$id  = self::public_file_id( $url );
			if ( ! $id ) {
				$hit = self::match( $url );
				$id  = $hit ? $hit[0] : 0;
			}
			if ( $id ) $out[] = (int) $id;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Make one file public again: the way back for a logo or icon chosen
	 * from the private library. A file the move put away goes back where it
	 * was (undo_one); one uploaded private leaves the folder under the same
	 * random name. Never a message file or a child's: those stay private and
	 * this says why.
	 *
	 * @return string|WP_Error 'public' or 'already'
	 */
	public static function make_public( $id ) {
		$id = (int) $id;
		if ( 'attachment' !== get_post_type( $id ) ) return new WP_Error( 'bftd_public', 'not in the media library' );
		if ( get_post_meta( $id, BFTD_Attachments::LINK_KEY, true ) ) return new WP_Error( 'bftd_public', 'a message file is never made public' );
		if ( self::is_child_media( $id ) ) return new WP_Error( 'bftd_public', 'a student\'s file is never made public' );
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( 0 !== strpos( $rel, BFTD_Attachments::DIR . '/' ) ) {
			delete_post_meta( $id, self::PRIVATE_KEY );
			return 'already';
		}
		$log = get_post_meta( $id, self::MOVED_KEY, true );
		if ( is_array( $log ) && 'done' === ( $log['state'] ?? '' ) ) {
			$r = self::undo_one( $id );
			return is_wp_error( $r ) ? $r : 'public';
		}

		$base = wp_get_upload_dir()['basedir'];
		$sub  = preg_match( '#^' . preg_quote( BFTD_Attachments::DIR, '#' ) . '/(\d{4}/\d{2})/#', $rel, $m ) ? $m[1] : gmdate( 'Y/m' );
		$map  = array();
		foreach ( self::files_of( $id ) as $f ) $map[ $f ] = $sub . '/' . wp_basename( $f );
		foreach ( $map as $old => $new ) {
			if ( file_exists( $base . '/' . $new ) ) return new WP_Error( 'bftd_taken', 'another file already has the name ' . $new );
		}
		if ( ! wp_mkdir_p( $base . '/' . $sub ) ) return new WP_Error( 'bftd_dir', 'could not make ' . $sub );
		$made = array();
		foreach ( $map as $old => $new ) {
			if ( ! file_exists( $base . '/' . $old ) ) continue;
			if ( ! @copy( $base . '/' . $old, $base . '/' . $new ) || ! self::same_file( $base . '/' . $old, $base . '/' . $new ) ) {
				@unlink( $base . '/' . $new );
				foreach ( $made as $f ) @unlink( $f );
				return new WP_Error( 'bftd_copy', 'could not copy ' . $old );
			}
			$made[] = $base . '/' . $new;
		}
		update_post_meta( $id, '_wp_attached_file', $map[ $rel ] );
		$meta = wp_get_attachment_metadata( $id, true );
		if ( is_array( $meta ) && isset( $meta['file'] ) ) {
			$meta['file'] = $map[ $rel ];
			update_post_meta( $id, '_wp_attachment_metadata', $meta );
		}
		delete_post_meta( $id, self::PRIVATE_KEY );
		self::rewrite_texts( $map, array(), true );
		foreach ( $map as $old => $new ) {
			if ( file_exists( $base . '/' . $new ) && file_exists( $base . '/' . $old ) ) @unlink( $base . '/' . $old );
		}
		clean_post_cache( $id );
		self::$files = array();
		return 'public';
	}

	/**
	 * A logo, icon or email setting has been saved: whatever it now names is
	 * made public, so the sign in screen and a mail program can fetch it.
	 * What it named before stays where it is until the next move.
	 *
	 * @return array id => 'public' | 'already' | error message
	 */
	public static function publicise_exceptions() {
		$out = array();
		foreach ( array_keys( self::public_ids( true ) ) as $id ) {
			$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
			if ( 0 !== strpos( $rel, BFTD_Attachments::DIR . '/' ) && ! get_post_meta( $id, self::PRIVATE_KEY ) ) continue;
			$r          = self::make_public( $id );
			$out[ $id ] = is_wp_error( $r ) ? $r->get_error_message() : $r;
		}
		if ( $out ) delete_transient( self::COUNT_KEY );
		return $out;
	}

	/**
	 * The whole plan (1.226.11): the child's pictures first, as plan() finds
	 * them, then every other file still at a public address.
	 *
	 *   'move'    => id => student   a child's, moved as before
	 *   'general' => id => how       anything else, for anybody in the portal
	 *   'public'  => id => why       kept public (public_ids)
	 *   'expose'  => id => why       kept public but now private: made public
	 *   'skip'    => id => why       left: a message file, a missing file
	 *   'already' => count of files already private (message files aside)
	 */
	public static function plan_all( $ids = null, $quick = false ) {
		global $wpdb;
		$out = self::plan( $ids, $quick );
		$out += array( 'general' => array(), 'public' => array(), 'expose' => array(), 'child_skip' => $out['skip'] );
		$out['already'] = 0;
		$public = self::public_ids( true );
		$want   = null === $ids ? null : array_flip( array_map( 'intval', (array) $ids ) );
		$rows   = $wpdb->get_results( "SELECT p.ID, p.post_parent, m.meta_value AS rel FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' WHERE p.post_type = 'attachment' ORDER BY p.ID" );
		if ( $rows ) update_meta_cache( 'post', wp_list_pluck( $rows, 'ID' ) );
		$base = wp_get_upload_dir()['basedir'];
		foreach ( $rows as $r ) {
			$id = (int) $r->ID;
			if ( null !== $want && ! isset( $want[ $id ] ) ) continue;
			$rel     = (string) $r->rel;
			$private = 0 === strpos( $rel, BFTD_Attachments::DIR . '/' );
			if ( isset( $public[ $id ] ) ) {
				unset( $out['move'][ $id ], $out['skip'][ $id ], $out['how'][ $id ] );
				$refused = get_post_meta( $id, BFTD_Attachments::LINK_KEY, true ) || self::is_child_media( $id );
				if ( $private && ! $refused ) $out['expose'][ $id ] = $public[ $id ];
				elseif ( $private ) $out['skip'][ $id ] = $public[ $id ] . ', but it is a student\'s or a message file, so it stays private';
				else $out['public'][ $id ] = $public[ $id ];
				continue;
			}
			if ( get_post_meta( $id, BFTD_Attachments::LINK_KEY, true ) ) {
				if ( ! $private ) $out['skip'][ $id ] = 'a message file (wp bftd private-attachments moves those)';
				continue;
			}
			if ( $private ) { $out['already']++; continue; }
			if ( isset( $out['move'][ $id ] ) ) continue;
			if ( '' === $rel || ! file_exists( $base . '/' . $rel ) ) { $out['skip'][ $id ] = 'its file is missing'; continue; }
			$why = isset( $out['skip'][ $id ] ) ? 'not one student\'s: ' . $out['skip'][ $id ] : '';
			unset( $out['skip'][ $id ] );
			$parent = (int) $r->post_parent;
			$on     = $parent ? 'uploaded to ' . get_post_type( $parent ) . ' #' . $parent : 'not attached to anything';
			$out['general'][ $id ] = '' !== $why ? $why : $on;
		}
		return $out;
	}

	/**
	 * Move up to $limit files: a child's first, then the rest (1.226.11).
	 * Returns counts: moved, failed, resumed, made public, and the errors by
	 * id.
	 */
	public static function move_batch( $limit = 0, $ids = null, $log = null ) {
		$out     = array( 'moved' => 0, 'failed' => 0, 'resumed' => 0, 'public' => 0, 'errors' => array() );
		$records = self::records();
		foreach ( self::unfinished() as $id ) {
			$r = self::finish( $id, $records );
			if ( is_wp_error( $r ) ) { $out['failed']++; $out['errors'][ $id ] = $r->get_error_message(); }
			else $out['resumed']++;
			if ( $log ) call_user_func( $log, $id, $r, $out );
		}
		$plan = self::plan_all( $ids );
		foreach ( array_keys( $plan['expose'] ) as $id ) {
			$r = self::make_public( $id );
			if ( is_wp_error( $r ) ) { $out['failed']++; $out['errors'][ $id ] = $r->get_error_message(); }
			else $out['public']++;
		}
		$todo = array();
		foreach ( $plan['move'] as $id => $student ) $todo[] = array( $id, $student, 'child' );
		foreach ( array_keys( $plan['general'] ) as $id ) $todo[] = array( $id, 0, 'general' );
		$n = 0;
		foreach ( $todo as $t ) {
			if ( $limit && $n >= $limit ) break;
			$n++;
			$r = self::move_one( $t[0], $t[1], $records, $t[2] );
			if ( is_wp_error( $r ) ) { $out['failed']++; $out['errors'][ $t[0] ] = $r->get_error_message(); }
			elseif ( 'moved' === $r ) $out['moved']++;
			if ( $log ) call_user_func( $log, $t[0], $r, $out );
		}
		// What the child's list left, as 1.226.10 kept it: the notice's quick count leaves those to the rest.
		update_option( self::SKIP_KEY, array_keys( $plan['child_skip'] ), false );
		delete_transient( self::COUNT_KEY );
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* WP-CLI and the notice                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Move every file still at a public address into the private folder
	 * (1.226.11; pictures of children's work first, as 1.226.10 did).
	 *
	 * Without an option it only lists what would move, what stays public and
	 * why, and what is left where it is. Safe to run again: a moved file is
	 * left alone, and one a run stopped part way through is finished first.
	 * `wp bftd report-images` is the same command under its 1.226.10 name.
	 *
	 * ## OPTIONS
	 *
	 * [--move]
	 * : Move them.
	 *
	 * [--undo]
	 * : Put every file this command moved back where it was, and its text with it.
	 *
	 * [--ids=<ids>]
	 * : Only these attachments, comma separated.
	 *
	 * [--batch=<n>]
	 * : Files moved between progress lines. Default 50.
	 *
	 * [--limit=<n>]
	 * : Stop after this many.
	 */
	public static function cli( $args, $assoc ) {
		$limit = isset( $assoc['limit'] ) ? max( 0, (int) $assoc['limit'] ) : 0;
		$batch = isset( $assoc['batch'] ) ? max( 1, (int) $assoc['batch'] ) : 50;
		$only  = isset( $assoc['ids'] ) ? array_values( array_filter( array_map( 'absint', explode( ',', (string) $assoc['ids'] ) ) ) ) : null;

		if ( ! empty( $assoc['undo'] ) ) {
			global $wpdb;
			$ids     = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id", self::MOVED_KEY ) ) );
			if ( null !== $only ) $ids = array_values( array_intersect( $ids, $only ) );
			$records = self::records();
			$done    = 0;
			$failed  = 0;
			foreach ( $ids as $i => $id ) {
				if ( $limit && $i >= $limit ) break;
				$r = self::undo_one( $id, $records );
				if ( is_wp_error( $r ) ) { $failed++; WP_CLI::warning( "#$id: " . $r->get_error_message() ); }
				else { $done++; WP_CLI::log( "#$id put back." ); }
			}
			delete_transient( self::COUNT_KEY );
			WP_CLI::log( sprintf( 'Put back %d, failed %d.', $done, $failed ) );
			$failed ? WP_CLI::warning( 'Some could not be put back; they are still private and still work.' ) : WP_CLI::success( 'Done.' );
			return;
		}

		if ( empty( $assoc['move'] ) ) {
			$plan = self::plan_all( $only );
			update_option( self::SKIP_KEY, array_keys( $plan['child_skip'] ), false );
			delete_transient( self::COUNT_KEY );
			$file = function ( $id ) { return get_post_meta( $id, '_wp_attached_file', true ); };
			foreach ( $plan['move'] as $id => $student ) {
				WP_CLI::log( sprintf( 'Would move #%d %s (student #%d; %s)', $id, $file( $id ), $student, $plan['how'][ $id ] ) );
			}
			foreach ( $plan['general'] as $id => $how ) {
				WP_CLI::log( sprintf( 'Would move #%d %s (anybody signed in to the portal; %s)', $id, $file( $id ), $how ) );
			}
			foreach ( $plan['expose'] as $id => $why ) {
				WP_CLI::log( sprintf( 'Would make #%d %s public again: %s', $id, $file( $id ), $why ) );
			}
			foreach ( $plan['public'] as $id => $why ) {
				WP_CLI::log( sprintf( 'Keeping #%d %s public: %s', $id, $file( $id ), $why ) );
			}
			foreach ( $plan['skip'] as $id => $why ) {
				WP_CLI::log( sprintf( 'Leaving #%d %s: %s', $id, $file( $id ), $why ) );
			}
			$left = count( self::unfinished() );
			WP_CLI::log( sprintf(
				'Would move %d (%d of students\' work, %d other files), keeping %d public, leaving %d where they are, already private %d%s.',
				count( $plan['move'] ) + count( $plan['general'] ), count( $plan['move'] ), count( $plan['general'] ),
				count( $plan['public'] ) + count( $plan['expose'] ), count( $plan['skip'] ), $plan['already'],
				$left ? sprintf( ', %d interrupted to finish', $left ) : ''
			) );
			if ( $plan['move'] || $plan['general'] || $plan['expose'] ) WP_CLI::log( 'Run again with --move to move them (take a backup of the database and uploads first).' );
			return;
		}

		// The list is worked out once; every $batch files a progress line,
		// and the request's object cache is let go so a long run stays small.
		$seen  = 0;
		$total = self::move_batch( $limit, $only, function ( $id, $res, $so_far ) use ( $batch, &$seen ) {
			if ( is_wp_error( $res ) ) WP_CLI::warning( "#$id: " . $res->get_error_message() );
			else WP_CLI::log( "#$id " . get_post_meta( $id, '_wp_attached_file', true ) );
			if ( 0 === ++$seen % $batch ) {
				WP_CLI::log( sprintf( '... %d moved, %d failed so far.', $so_far['moved'], $so_far['failed'] ) );
				if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) wp_cache_flush_runtime();
			}
		} );

		WP_CLI::log( sprintf( 'Moved %d, finished %d interrupted, made public %d, failed %d.', $total['moved'], $total['resumed'], $total['public'], $total['failed'] ) );
		$total['failed'] ? WP_CLI::warning( 'Some could not be moved; they are where they were and still work.' ) : WP_CLI::success( 'Done.' );
	}

	/**
	 * How many the notice says are left (1.226.11: every file, not only a
	 * child's). The quick list: without the search of every page and setting
	 * for each image, which is the slow part; what the last run found was
	 * used elsewhere counts with the rest, which it now joins.
	 */
	public static function left_count() {
		$n = get_transient( self::COUNT_KEY );
		if ( false === $n ) {
			$p = self::plan_all( null, true );
			$n = count( $p['move'] ) + count( $p['general'] );
			set_transient( self::COUNT_KEY, $n, 12 * HOUR_IN_SECONDS );
		}
		return (int) $n;
	}

	/**
	 * Administrators only. A file at a public address can be opened by anyone
	 * holding its link, so this stays until they are moved. The button moves
	 * the next batch and comes back; nothing moves without a click.
	 */
	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		$done = isset( $_GET['bftd_report_images'] ) ? array_map( 'absint', explode( '-', sanitize_text_field( wp_unslash( $_GET['bftd_report_images'] ) ) ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $done ) {
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				empty( $done[1] ) ? 'success' : 'warning',
				esc_html( sprintf( 'Moved %d file(s) into the private folder%s.', $done[0], empty( $done[1] ) ? '' : sprintf( '; %d could not be moved (run wp bftd private-media to see why)', $done[1] ) ) )
			);
		}
		$n = self::left_count();
		if ( ! $n ) return;
		?>
		<div class="notice notice-warning">
			<p><strong><?php echo esc_html( sprintf( '%d file(s) in the media library are still at public addresses.', $n ) ); ?></strong>
			<?php esc_html_e( 'Anyone holding one of their links can open them. Only the logos, the site icon and files the emails point at need to stay public, and those are kept. Check the web server refuses the private folder (see the README), take a backup, then move them with WP-CLI:', 'bftd' ); ?>
			<code>wp bftd private-media</code> <code>wp bftd private-media --move</code></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><button type="submit" class="button"><?php echo esc_html( sprintf( 'Move the next %d now', min( $n, self::BATCH ) ) ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public static function handle_move() {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'bftd' ), '', array( 'response' => 403 ) );
		check_admin_referer( self::ACTION );
		$r    = self::move_batch( self::BATCH );
		$back = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect( add_query_arg( 'bftd_report_images', $r['moved'] . '-' . $r['failed'], remove_query_arg( 'bftd_report_images', $back ) ) );
		exit;
	}
}
