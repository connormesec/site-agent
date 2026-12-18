<?php
/**
 * Getting photos from a chat into the site.
 *
 * Chat apps can show an attached photo to the AI but usually cannot hand the
 * file to a tool. So the agent asks for a one-time upload link, the user
 * taps it and picks the photo, and the agent passes the returned
 * upload_token to whatever tool uses the image.
 *
 * Also resolves the other image inputs (url, base64, attachment_id) for any
 * plugin through the `site_agent_resolve_image` filter.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Uploads {

	const TTL       = 15 * MINUTE_IN_SECONDS;
	const MAX_BYTES = 15 * MB_IN_BYTES;
	const MAX_EDGE  = 2400;

	public static function init(): void {
		add_filter( 'site_agent_resolve_image', array( __CLASS__, 'filter_resolve' ), 10, 2 );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ) );
	}

	/** JSON schema other plugins can use for an image parameter. */
	public static function image_schema(): array {
		return array(
			'type'                 => 'object',
			'description'          => 'The image to use. Prefer upload_token from site-agent-request-image-upload. Or a public https url, or base64 file data with a filename, or an existing Media Library attachment_id.',
			'additionalProperties' => false,
			'properties'           => array(
				'upload_token'  => array( 'type' => 'string', 'maxLength' => 64 ),
				'url'           => array( 'type' => 'string', 'format' => 'uri', 'maxLength' => 2000 ),
				'base64'        => array( 'type' => 'string' ),
				'filename'      => array( 'type' => 'string', 'maxLength' => 120 ),
				'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
				'alt'           => array( 'type' => 'string', 'maxLength' => 200 ),
			),
		);
	}

	public static function register_ability(): void {
		wp_register_ability(
			'site-agent/request-image-upload',
			array(
				'label'               => 'Get a photo upload link',
				'description'         => 'Creates a one-time link (valid 15 minutes) where the user can upload a photo from their phone or computer. Use this whenever the user attached or mentioned a photo. Give the user the link, wait until they say it is done, then pass the upload_token to the tool that uses the image.',
				'category'            => 'site-agent',
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'purpose' ),
					'properties'           => array(
						'purpose' => array(
							'type'        => 'string',
							'maxLength'   => 120,
							'description' => 'What the photo is for, shown to the user, e.g. "New headshot for Coach Rowan".',
						),
					),
				),
				'permission_callback' => static fn() => current_user_can( 'upload_files' ) && current_user_can( 'site_agent_edit' ),
				'execute_callback'    => array( __CLASS__, 'create_request' ),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => false ) ),
			)
		);
	}

	public static function create_request( array $in ): array {
		$token = wp_generate_password( 32, false, false );
		set_transient(
			'site_agent_upload_' . $token,
			array(
				'user_id'       => get_current_user_id(),
				'purpose'       => sanitize_text_field( $in['purpose'] ),
				'attachment_id' => 0,
			),
			self::TTL
		);
		return array(
			'upload_url'         => home_url( '/agent/upload/' . $token ),
			'upload_token'       => $token,
			'expires_in_minutes' => 15,
			'tell_the_user'      => 'Tap this link, choose the photo, and press Upload. Then come back here and say "done".',
		);
	}

	private static function get_request( string $token ): ?array {
		$token = preg_replace( '/[^A-Za-z0-9]/', '', $token );
		$data  = get_transient( 'site_agent_upload_' . $token );
		return is_array( $data ) ? $data : null;
	}

	/** The mobile upload page at /agent/upload/{token}. */
	public static function render_page( string $token ): void {
		header( 'X-Frame-Options: DENY' );
		$request = self::get_request( $token );
		if ( ! $request ) {
			Site_Agent_OAuth::page( 'Link expired', '<p>This upload link has expired. Ask your assistant for a new one.</p>' );
			return;
		}

		$message = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_FILES['photo'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the unguessable single-use token is the credential.
			if ( $request['attachment_id'] ) {
				$message = '<p class="ok">A photo was already uploaded with this link. Go back to the chat and say "done".</p>';
			} else {
				$result = self::handle_post( $token, $request );
				if ( is_wp_error( $result ) ) {
					$message = '<p class="error">' . esc_html( $result->get_error_message() ) . '</p>';
				} else {
					$img = wp_get_attachment_image( $result, 'medium', false, array( 'style' => 'max-width:100%;height:auto;border-radius:8px' ) );
					Site_Agent_OAuth::page( 'Uploaded', $img . '<p class="ok"><strong>Got it.</strong> Go back to the chat and say "done".</p>' );
					return;
				}
			}
		}

		$body  = '<p>' . esc_html( $request['purpose'] ) . '</p>' . $message;
		$body .= '<form method="post" enctype="multipart/form-data" id="f">'
			. '<input type="file" name="photo" id="photo" accept="image/jpeg,image/png,image/webp" required style="font-size:16px;margin:12px 0">'
			. '<div id="preview"></div>'
			. '<button type="submit" class="primary" id="go">Upload</button></form>'
			. '<p class="note">JPEG, PNG or WebP. iPhone photos are converted automatically.</p>';
		$body .= self::resize_script();
		Site_Agent_OAuth::page( 'Upload a photo', $body );
	}

	/**
	 * Shrinks big phone photos in the browser before upload (keeps uploads
	 * under host limits; createImageBitmap applies EXIF rotation).
	 */
	private static function resize_script(): string {
		$max = self::MAX_EDGE;
		return <<<HTML
<script>
(function(){
  var input=document.getElementById('photo'),form=document.getElementById('f'),go=document.getElementById('go'),pv=document.getElementById('preview');
  var resized=null;
  input.addEventListener('change',async function(){
    resized=null;pv.innerHTML='';var file=input.files[0];if(!file||!window.createImageBitmap)return;
    try{
      var bmp=await createImageBitmap(file,{imageOrientation:'from-image'});
      var s=Math.min(1,{$max}/Math.max(bmp.width,bmp.height));
      var c=document.createElement('canvas');c.width=Math.round(bmp.width*s);c.height=Math.round(bmp.height*s);
      c.getContext('2d').drawImage(bmp,0,0,c.width,c.height);
      var type=file.type==='image/png'?'image/png':'image/jpeg';
      c.toBlob(function(b){if(!b)return;resized=new File([b],(file.name||'photo').replace(/\.[^.]+$/,'')+(type==='image/png'?'.png':'.jpg'),{type:type});
        var img=new Image();img.src=URL.createObjectURL(b);img.style.cssText='max-width:100%;border-radius:8px;margin:8px 0';pv.appendChild(img);},type,0.88);
    }catch(e){}
  });
  form.addEventListener('submit',function(e){
    if(!resized)return;e.preventDefault();go.disabled=true;go.textContent='Uploading…';
    var dt=new DataTransfer();dt.items.add(resized);input.files=dt.files;form.submit();
  });
})();
</script>
HTML;
	}

	/** @return int|WP_Error attachment id */
	private static function handle_post( string $token, array $request ) {
		$file = $_FILES['photo']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! empty( $file['error'] ) ) {
			return new WP_Error( 'upload', 'The upload failed. Try again, or try a smaller photo.' );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'upload', 'That photo is too big (max 15 MB).' );
		}
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		if ( ! in_array( $check['type'], array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return new WP_Error( 'upload', 'Please choose a JPEG, PNG or WebP photo. (On a computer, HEIC photos need to be exported as JPEG first.)' );
		}

		// Upload as the user who asked for the link.
		$previous = get_current_user_id();
		wp_set_current_user( (int) $request['user_id'] );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = media_handle_upload( 'photo', 0, array( 'post_title' => $request['purpose'] ), array( 'test_form' => false ) );
		wp_set_current_user( $previous );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$request['attachment_id'] = (int) $id;
		set_transient( 'site_agent_upload_' . preg_replace( '/[^A-Za-z0-9]/', '', $token ), $request, self::TTL );
		return (int) $id;
	}

	// ------------------------------------------------------------------
	// Resolving image inputs
	// ------------------------------------------------------------------

	public static function filter_resolve( $value, $input ) {
		if ( null !== $value ) {
			return $value;
		}
		return self::resolve( is_array( $input ) ? $input : array() );
	}

	/**
	 * Turns an image input into a Media Library attachment id.
	 *
	 * @return int|WP_Error
	 */
	public static function resolve( array $input ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'site_agent_forbidden', 'This account cannot upload images.' );
		}
		if ( ! empty( $input['upload_token'] ) ) {
			$request = self::get_request( (string) $input['upload_token'] );
			if ( ! $request || (int) $request['user_id'] !== get_current_user_id() ) {
				return new WP_Error( 'site_agent_upload_missing', 'That upload link expired or belongs to someone else. Ask for a new upload link.' );
			}
			if ( ! $request['attachment_id'] ) {
				return new WP_Error( 'site_agent_upload_pending', 'The user has not uploaded the photo yet. Ask them to open the link and upload it, then try again.' );
			}
			return self::with_alt( (int) $request['attachment_id'], $input );
		}
		if ( ! empty( $input['attachment_id'] ) ) {
			$id = (int) $input['attachment_id'];
			if ( ! wp_attachment_is_image( $id ) ) {
				return new WP_Error( 'site_agent_bad_image', 'That Media Library item is not an image.' );
			}
			return self::with_alt( $id, $input );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		if ( ! empty( $input['url'] ) ) {
			$url = esc_url_raw( (string) $input['url'] );
			if ( ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'site_agent_bad_url', 'That image link cannot be used. Use the upload link instead.' );
			}
			$tmp = download_url( $url, 30 ); // uses wp_safe_remote_get: blocks internal addresses.
			if ( is_wp_error( $tmp ) ) {
				return new WP_Error( 'site_agent_download_failed', 'Could not download that image. Use the upload link instead.' );
			}
			$name = sanitize_file_name( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ?: 'image.jpg' );
			return self::sideload( $tmp, $name, $input );
		}
		if ( ! empty( $input['base64'] ) ) {
			$data = base64_decode( preg_replace( '#^data:[^,]+,#', '', (string) $input['base64'] ), true );
			if ( false === $data || strlen( $data ) > self::MAX_BYTES ) {
				return new WP_Error( 'site_agent_bad_image', 'The image data is invalid or larger than 15 MB.' );
			}
			$tmp = wp_tempnam( 'site-agent' );
			file_put_contents( $tmp, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return self::sideload( $tmp, sanitize_file_name( (string) ( $input['filename'] ?? 'image.jpg' ) ), $input );
		}
		return new WP_Error( 'site_agent_no_image', 'No image given. Call site-agent-request-image-upload and send the user the link.' );
	}

	private static function sideload( string $tmp, string $name, array $input ) {
		if ( filesize( $tmp ) > self::MAX_BYTES ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'site_agent_bad_image', 'That image is larger than 15 MB.' );
		}
		$check = wp_check_filetype_and_ext( $tmp, $name );
		if ( ! in_array( $check['type'], array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'site_agent_bad_image', 'That file is not a JPEG, PNG, WebP or GIF image.' );
		}
		if ( $check['proper_filename'] ) {
			$name = $check['proper_filename'];
		}
		$id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0 );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		return self::with_alt( (int) $id, $input );
	}

	private static function with_alt( int $id, array $input ): int {
		if ( ! empty( $input['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $input['alt'] ) );
		}
		return $id;
	}

	/**
	 * Center-crops an image to an aspect ratio (width/height) as a new
	 * attachment, e.g. 1.0 for square headshots. Returns the original id if
	 * it already fits (within 2%) or cropping isn't possible.
	 */
	public static function crop_to_ratio( int $attachment_id, float $ratio ): int {
		$path = get_attached_file( $attachment_id );
		if ( ! $path || $ratio <= 0 ) {
			return $attachment_id;
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return $attachment_id;
		}
		$size = $editor->get_size();
		$w    = (int) $size['width'];
		$h    = (int) $size['height'];
		if ( ! $w || ! $h || abs( ( $w / $h ) - $ratio ) / $ratio < 0.02 ) {
			return $attachment_id;
		}
		if ( $w / $h > $ratio ) {
			$cw = (int) round( $h * $ratio );
			$ch = $h;
			$x  = (int) round( ( $w - $cw ) / 2 );
			$y  = 0;
		} else {
			$cw = $w;
			$ch = (int) round( $w / $ratio );
			$x  = 0;
			$y  = (int) max( 0, round( ( $h - $ch ) / 3 ) ); // bias up: keep faces in portrait photos.
		}
		$editor->crop( $x, $y, $cw, $ch );
		$info  = pathinfo( $path );
		$saved = $editor->save( $info['dirname'] . '/' . $info['filename'] . '-crop.' . $info['extension'] );
		if ( is_wp_error( $saved ) ) {
			return $attachment_id;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$new_id = wp_insert_attachment(
			array(
				'post_mime_type' => $saved['mime-type'],
				'post_title'     => get_the_title( $attachment_id ),
				'post_status'    => 'inherit',
			),
			$saved['path']
		);
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			return $attachment_id;
		}
		wp_update_attachment_metadata( $new_id, wp_generate_attachment_metadata( $new_id, $saved['path'] ) );
		$alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		if ( $alt ) {
			update_post_meta( $new_id, '_wp_attachment_image_alt', $alt );
		}
		return (int) $new_id;
	}
}
