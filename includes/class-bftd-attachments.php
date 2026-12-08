<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Files on messages: a screenshot pasted in, a photo of a page, a school
 * report a parent wants a tutor to see.
 *
 * These are children's work samples and school documents, so they are not
 * served from a guessable uploads path. Every attachment is stored with its
 * comment, and the front end links to a short-lived signed URL that checks
 * the viewer's access before streaming the file. A family cannot reach another
 * family's file by editing a URL, and a stale link stops working.
 *
 * (1.226.4) The signed link was the only way the portal handed a file out,
 * but the file itself sat in uploads/YYYY/MM under the name it was uploaded
 * with, so anyone with the plain address could fetch it, and every tutor
 * could browse every family's files in the Media Library. Now:
 *
 *   - new files go to uploads/bftd-private/YYYY/MM under a random name (the
 *     name they came with is kept in meta, for display and the download);
 *     that folder carries an Apache deny file, and nginx needs the rule in
 *     the README, because nginx ignores .htaccess;
 *   - message files are left out of the media window, the Media Library list
 *     and the REST media list for everybody but administrators, and opening
 *     one as a post needs access to its conversation;
 *   - files already uploaded stay where they are until somebody runs
 *     `wp bftd private-attachments --move`, which moves them in.
 *
 * (1.226.10) Pictures of a child's work on their records (work samples,
 * media fields, screenshots pasted into report text) are kept the same way;
 * BFTD_Report_Images routes and marks them, and the signed link, the serving,
 * the media lists, the caps and the attachment page here answer for them too,
 * with "may this person see the student" in place of "may they see the
 * conversation".
 *
 * (1.226.11) And every other file in the media library: BFTD_Report_Images
 * marks it PRIVATE_KEY, and the link here serves it to anybody signed in with
 * a portal role. A PDF or a picture opens in the browser; any other kind is
 * downloaded, so nothing uploaded is ever run as a page of this site.
 *
 * (1.226.12) Not to anybody with a portal role any more: staff, whoever
 * uploaded it, and a family only where the file is shown in something they
 * can see (BFTD_Report_Images::can_view). The link itself is only made for
 * somebody who may open it, so the caps, the REST item, the attachment page
 * and the serving here all answer the same way.
 */
class BFTD_Attachments {

	const MAX_FILES = 5;
	const META_KEY  = 'bftd_attachments';
	const TTL       = 900; // signed links live 15 minutes

	/** The folder under uploads that is never served directly (1.226.4). */
	const DIR       = 'bftd-private';
	/** The name a file came with, since the stored one is random (1.226.4). */
	const NAME_KEY  = '_bftd_original_name';
	const LINK_KEY  = '_bftd_comment_id';
	/** One file's ceiling (1.226.4). A phone photo or a scanned report fits easily. */
	const MAX_BYTES = 15728640; // 15 MB

	/** What moves the upload into place. A property so the tests can sideload. */
	private static $handler = 'wp_handle_upload';

	public static function allowed_types() {
		return array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'gif'          => 'image/gif',
			'webp'         => 'image/webp',
			'heic'         => 'image/heic',
			'pdf'          => 'application/pdf',
			'txt'          => 'text/plain',
			'doc'          => 'application/msword',
			'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		);
	}

	public static function max_bytes() {
		return (int) apply_filters( 'bftd_attachment_max_bytes', self::MAX_BYTES );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_serve' ) );

		// Out of every media list but an administrator's (1.226.4).
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'hide_from_library' ) );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'hide_from_library' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'hide_from_list' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'restrict_caps' ), 10, 4 );
		add_action( 'template_redirect', array( __CLASS__, 'guard_attachment_page' ), 0 );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'bftd private-attachments', array( __CLASS__, 'cli_migrate' ) );
		}
	}

	/**
	 * Move an uploaded batch into the media library and record the ids on the
	 * comment. Returns the attachment ids that actually landed.
	 */
	public static function attach_to_comment( $comment_id, $files ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$comment = get_comment( $comment_id );
		if ( ! $comment ) return array();

		// No folder that can be locked, no upload: a file must never fall back
		// to the public uploads path (1.226.4).
		if ( ! self::protect_dir() ) return array();

		$ids   = array();
		$count = 0;
		$max   = self::max_bytes();

		foreach ( (array) $files as $file ) {
			if ( $count >= self::MAX_FILES ) break;
			if ( empty( $file['name'] ) || ! empty( $file['error'] ) ) continue;

			// Too big to keep (1.226.4). The size PHP reports and the file on disk.
			if ( (int) ( $file['size'] ?? 0 ) > $max ) continue;
			if ( ! empty( $file['tmp_name'] ) && is_file( $file['tmp_name'] ) && filesize( $file['tmp_name'] ) > $max ) continue;

			$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::allowed_types() );
			if ( empty( $check['ext'] ) || empty( $check['type'] ) ) continue;

			// Stored under a random name, so the address says nothing and cannot
			// be guessed; the name it came with is kept for display (1.226.4).
			$original     = sanitize_file_name( wp_basename( $file['name'] ) );
			$file['name'] = self::random_name() . '.' . strtolower( $check['ext'] );

			$handler = self::$handler;   // called by name: it takes $file by reference
			add_filter( 'upload_dir', array( __CLASS__, 'private_dir' ) );
			try {
				$moved = $handler( $file, array(
					'test_form' => false,
					'mimes'     => self::allowed_types(),
				) );
			} finally {
				remove_filter( 'upload_dir', array( __CLASS__, 'private_dir' ) );
			}
			if ( ! empty( $moved['error'] ) || empty( $moved['file'] ) ) continue;

			$attach_id = wp_insert_attachment( array(
				'post_mime_type' => $moved['type'],
				// Neutral title: the attachment page and admin lists must not carry a child's file name (1.226.6).
				// The name it came with is kept in NAME_KEY for the portal and the download.
				'post_title'     => __( 'Message attachment', 'bftd' ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_parent'    => (int) $comment->comment_post_ID,
			), $moved['file'] );

			if ( ! $attach_id ) continue;

			// A phone photo carries where and when it was taken; that goes
			// before anything else reads the file (1.226.7).
			self::strip_metadata( $moved['file'], $moved['type'] );
			// No preview pages rendered from a family's PDF (1.226.7): making
			// them hands an uploaded file to Ghostscript, and nothing here
			// shows them; the file opens as itself.
			add_filter( 'fallback_intermediate_image_sizes', '__return_empty_array', 99 );
			try {
				wp_update_attachment_metadata( $attach_id, wp_generate_attachment_metadata( $attach_id, $moved['file'] ) );
			} finally {
				remove_filter( 'fallback_intermediate_image_sizes', '__return_empty_array', 99 );
			}
			update_post_meta( $attach_id, self::LINK_KEY, (int) $comment_id );
			update_post_meta( $attach_id, self::NAME_KEY, $original );

			$ids[] = (int) $attach_id;
			$count++;
		}

		if ( $ids ) update_comment_meta( $comment_id, self::META_KEY, $ids );
		return $ids;
	}

	/** Public since 1.226.10: report images are stored under the same kind of name. */
	public static function random_name() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Drop a photo's EXIF and other metadata (GPS position, camera, time)
	 * in place, turning it the right way up first so nothing looks different
	 * (1.226.7). The colour profile is kept. Best effort: a file either
	 * library cannot read is left as it came.
	 *
	 * @return bool whether the file was rewritten
	 */
	public static function strip_metadata( $path, $mime ) {
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || ! is_file( $path ) ) return false;
		if ( ! apply_filters( 'bftd_strip_attachment_metadata', true, $path, $mime ) ) return false;
		try {
			if ( class_exists( 'Imagick' ) ) {
				$im = new Imagick( $path );
				$turn = array( 3 => 180, 6 => 90, 8 => -90 );
				$o = (int) $im->getImageOrientation();
				if ( isset( $turn[ $o ] ) ) $im->rotateImage( 'transparent', $turn[ $o ] );
				$icc = array();
				try { $icc = $im->getImageProfiles( 'icc', true ); } catch ( Exception $e ) { $icc = array(); }
				$im->stripImage();
				if ( ! empty( $icc['icc'] ) ) $im->profileImage( 'icc', $icc['icc'] );
				$im->setImageOrientation( 1 );
				$ok = $im->writeImage( $path );
				$im->clear();
				return (bool) $ok;
			}
			if ( 'image/jpeg' === $mime && function_exists( 'imagecreatefromjpeg' ) ) {
				$img = @imagecreatefromjpeg( $path );
				if ( ! $img ) return false;
				$o = 1;
				if ( function_exists( 'exif_read_data' ) ) { $x = @exif_read_data( $path ); $o = (int) ( $x['Orientation'] ?? 1 ); }
				$turn = array( 3 => 180, 6 => -90, 8 => 90 );   // GD turns the other way
				if ( isset( $turn[ $o ] ) ) $img = imagerotate( $img, $turn[ $o ], 0 );
				$ok = imagejpeg( $img, $path, 90 );   // GD writes no EXIF
				imagedestroy( $img );
				return (bool) $ok;
			}
		} catch ( Throwable $e ) {
			return false;
		}
		return false;   // PNG and WebP without Imagick: little metadata, left as is
	}

	/**
	 * upload_dir, only while a message file is being stored: the same YYYY/MM
	 * layout, under the private folder (1.226.4).
	 */
	public static function private_dir( $dirs ) {
		$sub            = '/' . self::DIR . $dirs['subdir'];
		$dirs['subdir'] = $sub;
		$dirs['path']   = $dirs['basedir'] . $sub;
		$dirs['url']    = $dirs['baseurl'] . $sub;
		return $dirs;
	}

	/**
	 * The private folder, with Apache's deny file and an empty index in it.
	 * Checked on each upload rather than once, so a folder somebody emptied
	 * by hand is locked again before the next file lands in it (1.226.4).
	 */
	public static function protect_dir() {
		$up = wp_get_upload_dir();
		if ( ! empty( $up['error'] ) ) return false;
		$dir = $up['basedir'] . '/' . self::DIR;
		if ( ! wp_mkdir_p( $dir ) ) return false;

		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			$deny = "# Brilliant Futures: message files are only served through the portal's signed links.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
			if ( false === file_put_contents( $dir . '/.htaccess', $deny ) ) return false;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return true;
	}

	/** The name to show for an attachment: the one it came with, where known. */
	public static function display_name( $attach_id, $path = '' ) {
		$name = (string) get_post_meta( $attach_id, self::NAME_KEY, true );
		if ( '' !== $name ) return $name;
		$path = $path ? $path : (string) get_attached_file( $attach_id );
		return wp_basename( $path );
	}

	public static function for_comment( $comment_id ) {
		$ids = get_comment_meta( $comment_id, self::META_KEY, true );
		$ids = is_array( $ids ) ? array_map( 'absint', $ids ) : array();

		$out = array();
		foreach ( $ids as $id ) {
			$file = get_attached_file( $id );
			if ( ! $file || ! file_exists( $file ) ) continue;
			$out[] = array(
				'id'    => $id,
				'name'  => self::display_name( $id, $file ),
				'size'  => size_format( filesize( $file ), 0 ),
				'mime'  => get_post_mime_type( $id ),
				'image' => (bool) wp_attachment_is_image( $id ),
				'url'   => self::signed_url( $id ),
				'thumb' => wp_attachment_is_image( $id ) ? self::signed_url( $id, 'thumbnail' ) : '',
			);
		}
		return $out;
	}

	private static function signature( $attach_id, $expires, $user_id, $size ) {
		return hash_hmac( 'sha256', $attach_id . '|' . $expires . '|' . $user_id . '|' . $size, wp_salt( 'auth' ) );
	}

	/**
	 * @param int $ttl seconds; 0 is the message files' 15 minutes. A longer one
	 *                 is rounded up to the hour, so the same picture keeps the
	 *                 same address for a while and the browser can cache it
	 *                 (1.226.10, report images).
	 */
	public static function signed_url( $attach_id, $size = 'full', $ttl = 0 ) {
		$user_id = self::link_user();
		$expires = $ttl > 0
			? (int) ( ceil( ( time() + (int) $ttl ) / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS )
			: time() + self::TTL;
		$size    = sanitize_key( $size );   // what the serving end reads it back as
		return add_query_arg( array(
			'bftd_file' => (int) $attach_id,
			'size'      => $size,
			'u'         => $user_id,
			'e'         => $expires,
			'sig'       => self::signature( $attach_id, $expires, $user_id, $size ),
		), home_url( '/' ) );
	}

	/**
	 * Serve a file if, and only if, the link is intact, unexpired, being used
	 * by the person it was issued to, and that person still has access to the
	 * conversation it belongs to. Access is re-checked at download time, not
	 * trusted from when the link was made.
	 */
	public static function maybe_serve() {
		if ( empty( $_GET['bftd_file'] ) || empty( $_GET['sig'] ) ) return;

		$path = self::resolve( wp_unslash( $_GET ) );
		if ( is_wp_error( $path ) ) {
			$code = $path->get_error_data();
			wp_die( esc_html( $path->get_error_message() ), (int) ( $code['status'] ?? 403 ) );
		}
		$id = (int) $_GET['bftd_file'];

		foreach ( self::serve_headers( $id, $path ) as $h ) header( $h );
		readfile( $path );
		exit;
	}

	/**
	 * The headers a file goes out with (1.226.11: worked out here, so they can
	 * be checked without sending anything).
	 *
	 * The name it came with, not the random one on disk (1.226.4). Quotes and
	 * control characters out of the plain form; the full name in RFC 5987.
	 * Its own type; inline for a PDF or a picture, which the browser shows,
	 * and a download for anything else (a Word file, a text file, an SVG),
	 * which is never drawn as a page of this site. Never sniffed.
	 */
	public static function serve_headers( $id, $path ) {
		$name  = self::display_name( $id, $path );
		$plain = preg_replace( '/[^\x20-\x7e]|["\\\\]/', '_', $name );
		$mime  = (string) get_post_mime_type( $id );
		// A preview picture of a PDF, or a size of an image, is its own type, not the attachment's (1.226.11).
		$check = wp_check_filetype( $path );
		if ( ! empty( $check['type'] ) ) $mime = $check['type'];
		if ( '' === $mime ) $mime = 'application/octet-stream';
		$inline = 'application/pdf' === $mime || ( 0 === strpos( $mime, 'image/' ) && 'image/svg+xml' !== $mime );
		// A private library file or report image is asked for by the same viewer
		// many times while a page is open; its address holds for the hour (1.226.10).
		$long = class_exists( 'BFTD_Report_Images' ) && BFTD_Report_Images::is_private( $id );
		return array(
			'Content-Type: ' . $mime,
			'Content-Length: ' . filesize( $path ),
			'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $plain . '"; filename*=UTF-8\'\'' . rawurlencode( $name ),
			'X-Content-Type-Options: nosniff',
			'Cache-Control: private, max-age=' . ( $long ? 3600 : 600 ),
		);
	}

	/**
	 * The checks behind maybe_serve, without the sending (1.226.10), so they
	 * can be asked directly: the file to send, or why not.
	 *
	 * A message file needs access to its conversation; a report image
	 * (BFTD_Report_Images) needs the viewer to be allowed to see its student;
	 * any other private file (1.226.11) needs a portal role, and (1.226.12)
	 * to be staff, its uploader, or a family it is shown to. Anything else, a
	 * public file among them, is refused, as before.
	 *
	 * @param array $q bftd_file, size, u, e, sig
	 * @return string|WP_Error
	 */
	public static function resolve( $q ) {
		$id      = (int) ( $q['bftd_file'] ?? 0 );
		$expires = (int) ( $q['e'] ?? 0 );
		$user    = (int) ( $q['u'] ?? 0 );
		$size    = isset( $q['size'] ) ? sanitize_key( (string) $q['size'] ) : 'full';
		$sig     = sanitize_text_field( (string) ( $q['sig'] ?? '' ) );
		$no      = function ( $msg, $status = 403 ) { return new WP_Error( 'bftd_file', $msg, array( 'status' => $status ) ); };

		if ( ! $id || ! hash_equals( self::signature( $id, $expires, $user, $size ), $sig ) ) return $no( 'That link is not valid.' );
		if ( $expires < time() ) return $no( 'That link has expired. Open it again from the portal.' );
		if ( get_current_user_id() !== $user ) return $no( 'That link was issued to someone else.' );

		$comment_id = (int) get_post_meta( $id, self::LINK_KEY, true );
		if ( $comment_id ) {
			$comment = get_comment( $comment_id );
			if ( ! $comment || ! BFTD_Threads::can_access( $comment->comment_post_ID, $user ) ) return $no( 'You do not have access to that file.' );
		} elseif ( ! class_exists( 'BFTD_Report_Images' ) || ! BFTD_Report_Images::is_private( $id ) || ! BFTD_Report_Images::can_view( $id, $user ) ) {
			return $no( 'You do not have access to that file.' );
		}

		$path = self::size_path( $id, $size );
		if ( ! $path || ! file_exists( $path ) ) return $no( 'That file is no longer here.', 404 );
		return $path;
	}

	/**
	 * The file on disk for one size (1.226.10: any size the image has, where
	 * only the thumbnail was known). A size it does not have is the full file.
	 */
	public static function size_path( $id, $size = 'full' ) {
		$path = get_attached_file( $id );
		if ( ! $path || 'full' === $size ) return $path;
		$meta = wp_get_attachment_metadata( $id );
		// A PDF's own "full" preview picture, which is not the PDF (1.226.11).
		if ( 'full-preview' === $size ) {
			return empty( $meta['sizes']['full']['file'] ) ? $path : dirname( $path ) . '/' . wp_basename( $meta['sizes']['full']['file'] );
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $s ) {
			if ( sanitize_key( $name ) === $size && ! empty( $s['file'] ) ) return dirname( $path ) . '/' . wp_basename( $s['file'] );
		}
		return $path;
	}

	/**
	 * Who a link is made out to: the person signed in, or, while a senior
	 * manager is viewing the portal as a client, the manager (1.226.10). The
	 * page is drawn as the client but the browser fetching the pictures is
	 * the manager's, so a link made out to the client was refused as issued
	 * to someone else.
	 *
	 * Public since 1.226.12: BFTD_Report_Images asks whether this person may
	 * open a file before it makes them a link.
	 */
	public static function link_user() {
		if ( class_exists( 'BFTD_View_As' ) && BFTD_View_As::active() && BFTD_View_As::viewer_id() ) return (int) BFTD_View_As::viewer_id();
		return get_current_user_id();
	}

	/* ------------------------------------------------------------------ */
	/* Out of the media library (1.226.4)                                  */
	/* ------------------------------------------------------------------ */

	/** Administrators see everything, as they always have. */
	private static function sees_all( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		return $user_id && user_can( $user_id, 'manage_options' );
	}

	/**
	 * The rule every media list gets: nothing that belongs to a message. And
	 * (1.226.10) a report image only for staff who can see its student: a
	 * manager sees them all, a tutor their own students', anybody else none
	 * (a family never browses the library; a visitor reading the REST media
	 * list sees nothing of a child's).
	 */
	private static function exclude( $meta_query ) {
		$ours = array( 'key' => self::LINK_KEY, 'compare' => 'NOT EXISTS' );
		$also = self::report_clause();
		if ( empty( $meta_query ) || ! is_array( $meta_query ) ) return $also ? array( 'relation' => 'AND', $ours, $also ) : array( $ours );
		return $also ? array( 'relation' => 'AND', $meta_query, $ours, $also ) : array( 'relation' => 'AND', $meta_query, $ours );
	}

	/**
	 * The report-image part of exclude(), or null where it lets everything
	 * through (1.226.10). (1.226.11) Somebody who is not staff (a family, a
	 * visitor reading the REST media list) is shown no private file at all:
	 * a family is handed a file on the page that uses it, not a list.
	 */
	private static function report_clause( $user_id = 0 ) {
		if ( ! class_exists( 'BFTD_Report_Images' ) ) return null;
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( $user_id && class_exists( 'BFTD_Roles' ) && BFTD_Roles::can_manage( $user_id ) ) return null;
		$none = array( 'key' => BFTD_Report_Images::KEY, 'compare' => 'NOT EXISTS' );
		if ( ! $user_id || ! class_exists( 'BFTD_Roles' ) || ! BFTD_Roles::is_staff( $user_id ) ) {
			return array( 'relation' => 'AND', $none, array( 'key' => BFTD_Report_Images::PRIVATE_KEY, 'compare' => 'NOT EXISTS' ) );
		}
		$students = array_map( 'absint', BFTD_Access::visible_student_ids( $user_id ) );
		if ( ! $students ) return $none;
		return array( 'relation' => 'OR', $none, array( 'key' => BFTD_Report_Images::KEY, 'value' => $students, 'compare' => 'IN' ) );
	}

	/**
	 * The media window (ajax_query_attachments_args) and the REST media list
	 * (rest_attachment_query): both hand over WP_Query args.
	 */
	public static function hide_from_library( $args ) {
		if ( self::sees_all() ) return $args;
		$args['meta_query'] = self::exclude( $args['meta_query'] ?? array() );
		if ( self::own_only() ) $args['author'] = get_current_user_id();   // (1.226.7)
		return $args;
	}

	/** Media Library in list view, which is a plain main query on upload.php. */
	public static function hide_from_list( $q ) {
		global $pagenow;
		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $q->is_main_query() ) return;
		if ( self::sees_all() ) return;
		$q->set( 'meta_query', self::exclude( $q->get( 'meta_query' ) ) );
		if ( self::own_only() ) $q->set( 'author', get_current_user_id() );   // (1.226.7)
	}

	/**
	 * Opening, editing or deleting a message file as a post needs access to
	 * the conversation it was posted in, whoever uploaded it. Watching only
	 * core's three post caps, and only attachments, keeps this off the path of
	 * every other capability check.
	 */
	/**
	 * Front-end attachment page (?attachment_id=N) for a message file (1.226.6). Core takes an attachment's status
	 * from its parent, a published student or record, so the page was public and printed a link to the file with
	 * its name; the parent type isn't viewable, so core also skipped its own redirect. Anyone who can't read the
	 * file now gets a not-found page.
	 */
	public static function guard_attachment_page() {
		if ( ! is_attachment() ) return;
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) return;
		// A report image the same way (1.226.10): restrict_caps answers for both.
		$report = class_exists( 'BFTD_Report_Images' ) && BFTD_Report_Images::is_private( $post->ID );
		if ( ! $report && ! get_post_meta( $post->ID, self::LINK_KEY, true ) ) return;
		if ( current_user_can( 'read_post', $post->ID ) ) return;

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	public static function restrict_caps( $caps, $cap, $user_id, $args ) {
		if ( 'read_post' !== $cap && 'edit_post' !== $cap && 'delete_post' !== $cap ) return $caps;
		if ( empty( $args[0] ) ) return $caps;
		$id = $args[0] instanceof WP_Post ? (int) $args[0]->ID : (int) $args[0];
		if ( 'attachment' !== get_post_type( $id ) ) return $caps;

		$comment_id = (int) get_post_meta( $id, self::LINK_KEY, true );
		// A report image follows its student (1.226.10): whoever cannot see the
		// child cannot open, edit or delete the picture of their work either.
		// Any other private file (1.226.11) the same way, by its own rule.
		if ( ! $comment_id && class_exists( 'BFTD_Report_Images' ) && BFTD_Report_Images::is_private( $id ) ) {
			if ( ! self::sees_all( $user_id ) && ! BFTD_Report_Images::can_view( $id, $user_id ) ) $caps[] = 'do_not_allow';
			return $caps;
		}
		if ( ! $comment_id ) return $caps;
		if ( self::sees_all( $user_id ) ) return $caps;

		$comment = get_comment( $comment_id );
		if ( ! $comment || ! BFTD_Threads::can_access( $comment->comment_post_ID, $user_id ) ) $caps[] = 'do_not_allow';
		return $caps;
	}

	/* ------------------------------------------------------------------ */
	/* Work samples (1.226.7)                                              */
	/* ------------------------------------------------------------------ */

	/*
	 * A work sample or a media field stores an attachment id, and the report
	 * draws that id as an image with its plain file address. The id was taken
	 * as posted, so any id would do: a message file from another family's
	 * conversation (ids count up, so they are easy to guess) came back as a
	 * picture with its address on the page. Now an id has to be an image that
	 * is not a message file, and one that belongs with the record.
	 */

	/** An image, and never a file somebody attached to a message. */
	public static function is_work_image( $attach_id ) {
		$attach_id = (int) $attach_id;
		if ( $attach_id <= 0 || 'attachment' !== get_post_type( $attach_id ) ) return false;
		if ( get_post_meta( $attach_id, self::LINK_KEY, true ) ) return false;
		return (bool) wp_attachment_is_image( $attach_id );
	}

	/** The student a record (or the record an upload hangs off) is about; 0 for none. */
	private static function student_of( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || ! class_exists( 'BFTD_CPT' ) ) return 0;
		if ( 0 !== strpos( (string) get_post_type( $post_id ), 'bftd_' ) ) return 0;
		return (int) BFTD_CPT::student_id( $post_id );
	}

	/**
	 * May this image be drawn on this record? Not a message file, and not a
	 * piece of another child's work: an upload that hangs off a different
	 * student's record stays on that student's pages. An image uploaded on its
	 * own, or on a page that is not about a student, is anybody's.
	 */
	public static function shows_on( $attach_id, $record_id = 0 ) {
		if ( ! self::is_work_image( $attach_id ) ) return false;
		$parent = (int) get_post_field( 'post_parent', (int) $attach_id );
		if ( ! $parent || $parent === (int) $record_id ) return true;
		$theirs = self::student_of( $parent );
		return ! $theirs || $theirs === self::student_of( $record_id );
	}

	/**
	 * May the person saving put this image on this record? One the record
	 * already had stays. A new one must be drawable here (above), and either
	 * hang off this record or this student, or be their own upload or an
	 * image they could edit.
	 */
	public static function may_attach( $attach_id, $record_id, $kept = array() ) {
		$attach_id = (int) $attach_id;
		if ( ! self::is_work_image( $attach_id ) ) return false;
		if ( in_array( $attach_id, array_map( 'intval', (array) $kept ), true ) ) return true;
		if ( ! self::shows_on( $attach_id, $record_id ) ) return false;
		$parent = (int) get_post_field( 'post_parent', $attach_id );
		$theirs = self::student_of( $parent );
		if ( $parent && $record_id && ( $parent === (int) $record_id || ( $theirs && $theirs === self::student_of( $record_id ) ) ) ) return true;
		// Their own upload, or one they could edit anyway.
		if ( get_current_user_id() && (int) get_post_field( 'post_author', $attach_id ) === get_current_user_id() ) return true;
		return current_user_can( 'edit_post', $attach_id );
	}

	/**
	 * The media window, for somebody who is not a manager: the images they
	 * uploaded themselves (1.226.7). Every family's work samples used to be in
	 * every tutor's picker. Filterable, for a practice that wants tutors to
	 * share a library: return false from bftd_media_own_only.
	 */
	private static function own_only( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id || self::sees_all( $user_id ) ) return false;
		if ( class_exists( 'BFTD_Roles' ) && BFTD_Roles::can_manage( $user_id ) ) return false;
		return (bool) apply_filters( 'bftd_media_own_only', true, $user_id );
	}

	/* ------------------------------------------------------------------ */
	/* Moving files uploaded before 1.226.4                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Move every message file still in the public uploads folders into the
	 * private one, under a random name. Nothing runs this by itself: it is
	 * `wp bftd private-attachments --move`. Safe to run again: a file already
	 * moved is left alone.
	 *
	 * @param bool  $apply false only counts what would move
	 * @param array $ids   limit to these attachments (the tests use this)
	 * @return array counts: moved, would, already, missing, failed
	 */
	public static function migrate( $apply = false, $ids = null ) {
		$out = array( 'moved' => 0, 'would' => 0, 'already' => 0, 'missing' => 0, 'failed' => 0, 'retitled' => 0 );
		if ( $apply && ! self::protect_dir() ) {
			$out['failed'] = -1;
			return $out;
		}
		if ( null === $ids ) {
			$ids = get_posts( array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::LINK_KEY,
			) );
		}
		foreach ( (array) $ids as $id ) {
			$out[ self::migrate_one( (int) $id, $apply ) ]++;
			// Its title too, wherever the file is (1.226.7). Files uploaded
			// before 1.226.6 carry the name they came with as their title and
			// slug, which the attachment page and admin lists show.
			if ( self::neutral_title( (int) $id, $apply ) ) $out['retitled']++;
		}
		return $out;
	}

	/**
	 * Give a message file the neutral title and slug new ones get (1.226.7).
	 * Written straight to the row, so no save hooks run on it. True when it
	 * changed, or would change.
	 */
	public static function neutral_title( $id, $apply = false ) {
		if ( ! (int) get_post_meta( $id, self::LINK_KEY, true ) ) return false;
		$p = get_post( $id );
		if ( ! $p || 'attachment' !== $p->post_type ) return false;
		$title = __( 'Message attachment', 'bftd' );
		$slug  = ( 0 === strpos( $p->post_name, 'message-attachment' ) || 0 === strpos( $p->post_name, 'bftd-file-' ) ) ? $p->post_name : 'bftd-file-' . (int) $id;
		if ( $p->post_title === $title && $p->post_name === $slug ) return false;
		if ( ! $apply ) return true;
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_title' => $title, 'post_name' => $slug ), array( 'ID' => (int) $id ) );
		clean_post_cache( (int) $id );
		return true;
	}

	/** One attachment: its file, every size, and the original of a scaled image. */
	public static function migrate_one( $id, $apply = false ) {
		if ( ! (int) get_post_meta( $id, self::LINK_KEY, true ) ) return 'missing';
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $rel ) return 'missing';
		if ( 0 === strpos( $rel, self::DIR . '/' ) ) return 'already';

		$base = wp_get_upload_dir()['basedir'];
		$old  = $base . '/' . $rel;
		if ( ! file_exists( $old ) ) return 'missing';
		if ( ! $apply ) return 'would';

		$sub     = preg_match( '#^(\d{4}/\d{2})/#', $rel, $m ) ? $m[1] : gmdate( 'Y/m' );
		$new_rel = self::DIR . '/' . $sub;
		$new_dir = $base . '/' . $new_rel;
		if ( ! wp_mkdir_p( $new_dir ) ) return 'failed';

		$stem    = self::random_name();
		$old_dir = dirname( $old );
		$main    = $new_dir . '/' . $stem . '.' . strtolower( pathinfo( $old, PATHINFO_EXTENSION ) );
		$moves   = array( $old => $main );
		$meta    = wp_get_attachment_metadata( $id );
		// A big photo is kept as name-scaled.jpg; the name it came with is the original's.
		$display = is_array( $meta ) && ! empty( $meta['original_image'] ) ? wp_basename( $meta['original_image'] ) : wp_basename( $old );

		if ( is_array( $meta ) ) {
			$extra = array();
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $k => $s ) {
				if ( empty( $s['file'] ) ) continue;
				$extra[ 'sizes|' . $k ] = $s['file'];
			}
			if ( ! empty( $meta['original_image'] ) ) $extra['original_image'] = $meta['original_image'];

			foreach ( $extra as $slot => $file ) {
				$from = $old_dir . '/' . wp_basename( $file );
				if ( isset( $moves[ $from ] ) ) {
					$to_name = wp_basename( $moves[ $from ] );   // two sizes sharing one file
				} else {
					$to_name = $stem . '-' . sanitize_key( str_replace( 'sizes|', '', $slot ) ) . '.' . strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
					if ( file_exists( $from ) ) $moves[ $from ] = $new_dir . '/' . $to_name;
				}
				if ( 'original_image' === $slot ) $meta['original_image'] = $to_name;
				else $meta['sizes'][ substr( $slot, 6 ) ]['file'] = $to_name;
			}
			$meta['file'] = $new_rel . '/' . wp_basename( $main );
		}

		// All or nothing: a file half moved would leave a thumbnail pointing nowhere.
		$done = array();
		foreach ( $moves as $from => $to ) {
			if ( @rename( $from, $to ) ) { $done[ $from ] = $to; continue; }
			foreach ( $done as $f => $t ) @rename( $t, $f );
			return 'failed';
		}

		if ( '' === (string) get_post_meta( $id, self::NAME_KEY, true ) ) {
			update_post_meta( $id, self::NAME_KEY, sanitize_file_name( $display ) );
		}
		update_attached_file( $id, $main );
		if ( is_array( $meta ) ) wp_update_attachment_metadata( $id, $meta );
		return 'moved';
	}

	/**
	 * Move message files uploaded before 1.226.4 into the private folder.
	 *
	 * ## OPTIONS
	 *
	 * [--move]
	 * : Move them. Without it, only counts what would move.
	 */
	public static function cli_migrate( $args, $assoc ) {
		$apply = ! empty( $assoc['move'] );
		$r     = self::migrate( $apply );
		if ( -1 === $r['failed'] ) WP_CLI::error( 'The private folder could not be made or locked.' );
		WP_CLI::log( sprintf( '%s %d, already private %d, file missing %d, failed %d. %s %d.',
			$apply ? 'Moved' : 'Would move', $apply ? $r['moved'] : $r['would'], $r['already'], $r['missing'], $r['failed'],
			$apply ? 'Titles made neutral' : 'Titles to make neutral', $r['retitled'] ) );
		if ( ! $apply && $r['would'] ) WP_CLI::log( 'Run again with --move to move them.' );
		if ( $r['failed'] ) WP_CLI::warning( 'Some files could not be moved; they are where they were and still work.' );
		else WP_CLI::success( 'Done.' );
	}
}
