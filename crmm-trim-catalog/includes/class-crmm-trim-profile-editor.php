<?php

defined( 'ABSPATH' ) || exit;

final class CRMM_Trim_Profile_Editor {
	private const PAGE = 'crmm-trim-profile-editor';
	private const GROUPS = array(
		'classification' => 'group_crmm_trim_classification',
		'catalog'        => 'group_crmm_trim_public_details',
		'shop'           => 'group_crmm_trim_shop_records',
	);

	private static ?WP_Post $profile = null;
	private static array $errors = array();

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'load-post-new.php', array( __CLASS__, 'redirect_new_profile' ) );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'list_edit_link' ), 10, 3 );
	}

	public static function available(): bool {
		return function_exists( 'acf_form_data' ) && function_exists( 'acf_render_fields' );
	}

	private static function list_url(): string {
		return admin_url( 'edit.php?post_type=' . CRMM_Trim_Post_Type::POST_TYPE );
	}

	public static function url( int $post_id = 0 ): string {
		$args = array( 'post_type' => CRMM_Trim_Post_Type::POST_TYPE, 'page' => self::PAGE );
		if ( $post_id ) {
			$args['post'] = $post_id;
		}
		return add_query_arg( $args, admin_url( 'edit.php' ) );
	}

	public static function list_edit_link( ?string $url, int $post_id, string $context ): ?string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( self::available() && $screen && 'edit' === $screen->base && CRMM_Trim_Post_Type::POST_TYPE === $screen->post_type && CRMM_Trim_Post_Type::POST_TYPE === get_post_type( $post_id ) ) {
			return 'display' === $context ? esc_url( self::url( $post_id ) ) : self::url( $post_id );
		}
		return $url;
	}

	public static function register_page(): void {
		if ( ! self::available() ) {
			return;
		}
		$parent = 'edit.php?post_type=' . CRMM_Trim_Post_Type::POST_TYPE;
		$hook = add_submenu_page( $parent, __( 'Trim Profile Editor', 'crmm-trim-catalog' ), __( 'Trim Profile Editor', 'crmm-trim-catalog' ), 'edit_crmm_trim_profiles', self::PAGE, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			// The catalog rows and Add New button supply the entry points.
			remove_submenu_page( $parent, self::PAGE );
			add_action( 'load-' . $hook, array( __CLASS__, 'load' ) );
		}
	}

	public static function redirect_new_profile(): void {
		if ( self::available() && CRMM_Trim_Post_Type::POST_TYPE === ( $_GET['post_type'] ?? '' ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function load(): void {
		$post_type = get_post_type_object( CRMM_Trim_Post_Type::POST_TYPE );
		$post_id   = absint( $_GET['post'] ?? 0 );
		$profile   = $post_id ? get_post( $post_id ) : null;
		if ( $post_id && ( ! $profile || $post_type->name !== $profile->post_type || 'trash' === $profile->post_status ) ) {
			wp_die( esc_html__( 'This trim profile is unavailable.', 'crmm-trim-catalog' ), '', array( 'response' => 404, 'back_link' => true ) );
		}
		if ( ! ( $profile ? current_user_can( 'edit_post', $post_id ) : current_user_can( $post_type->cap->create_posts ) ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this trim profile.', 'crmm-trim-catalog' ), '', array( 'response' => 403 ) );
		}
		if ( ! $profile ) {
			if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
				wp_die( esc_html__( 'Open Add Trim Profile before saving a new profile.', 'crmm-trim-catalog' ), '', array( 'response' => 400 ) );
			}
			$profile = get_default_post_to_edit( $post_type->name, true );
			if ( ! $profile instanceof WP_Post || ! $profile->ID ) {
				wp_die( esc_html__( 'The trim draft could not be opened. Please try again.', 'crmm-trim-catalog' ), '', array( 'response' => 500 ) );
			}
			// Reuse this ID on a retry so replaying Save Draft cannot allocate a second number.
			wp_safe_redirect( self::url( $profile->ID ) );
			exit;
		}

		self::$profile = $profile;
		$GLOBALS['post'] = $profile; // ACF field filters use the current post to lock numbered classifications.
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::save( $post_id );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	private static function fields( string $group_key ): array {
		return acf_get_fields( $group_key ) ?: array();
	}

	private static function groups(): array {
		$groups = self::GROUPS;
		if ( ! current_user_can( CRMM_Trim_Capabilities::VIEW_INTERNAL ) ) {
			unset( $groups['shop'] );
		}
		return $groups;
	}

	private static function input( string $key, string $fallback = '' ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $fallback;
	}

	private static function can_publish(): bool {
		return current_user_can( get_post_type_object( CRMM_Trim_Post_Type::POST_TYPE )->cap->publish_posts );
	}

	private static function edit_content(): bool {
		// Existing block layouts are edited with the block editor to preserve their markup.
		return ! self::$profile || ! has_blocks( self::$profile->post_content );
	}

	private static function save( int $post_id ): void {
		check_admin_referer( 'crmm_save_trim_profile_' . $post_id );
		if ( (string) $post_id !== self::input( 'post_ID' ) || (string) $post_id !== self::input( '_acf_post_id' ) ) {
			wp_die( esc_html__( 'The submitted profile did not match this page. Reload the form and try again.', 'crmm-trim-catalog' ), '', array( 'response' => 400 ) );
		}
		$profile = self::$profile;
		$intent  = self::input( 'crmm_intent', 'save' );
		if ( in_array( $intent, array( 'publish', 'draft' ), true ) && ! self::can_publish() ) {
			wp_die( esc_html__( 'You do not have permission to change this profile’s publishing status.', 'crmm-trim-catalog' ), '', array( 'response' => 403 ) );
		}

		$allowed = array();
		foreach ( self::groups() as $group_key ) {
			$allowed += array_fill_keys( array_column( self::fields( $group_key ), 'key' ), true );
		}
		$values = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? array_intersect_key( $_POST['acf'], $allowed ) : array();
		$_POST['acf'] = $values + array( 'field_crmm_trim_category' => '', 'field_crmm_trim_subtype' => '' );
		if ( ! acf_validate_save_post() ) {
			self::$errors = array_column( acf_get_validation_errors(), 'message' );
			return;
		}

		$number = CRMM_Trim_Number_Registry::for_post( $post_id );
		$title = $number ?: sanitize_text_field( self::input( 'crmm_title' ) );
		$data = array(
			'post_title'   => $title ?: __( 'New trim profile', 'crmm-trim-catalog' ),
			'post_excerpt' => self::input( 'crmm_excerpt', $profile->post_excerpt ?? '' ),
		);
		if ( self::edit_content() ) {
			$data['post_content'] = self::input( 'crmm_content', $profile->post_content ?? '' );
		}
		$status = $profile->post_status;
		if ( 'auto-draft' === $status || ( 'draft' === $intent && 'publish' === $status ) ) {
			$status = 'draft';
		}

		$verification = $_POST['acf']['field_crmm_verification_status'] ?? null;
		if ( $verification === get_post_meta( $post_id, 'verification_status', true ) ) {
			unset( $_POST['acf']['field_crmm_verification_status'] );
		} elseif ( 'verified' === $verification && current_user_can( CRMM_Trim_Capabilities::VERIFY_PROFILES ) ) {
			// The verification hook stamps these values when status changes to Verified.
			unset( $_POST['acf']['field_crmm_verified_by'], $_POST['acf']['field_crmm_verification_date'] );
		}
		acf_save_post( $post_id );
		if ( isset( $_POST['crmm_featured_image'] ) && current_user_can( 'upload_files' ) ) {
			$image = absint( self::input( 'crmm_featured_image' ) );
			if ( ! $image ) {
				delete_post_thumbnail( $post_id );
			} elseif ( wp_attachment_is_image( $image ) ) {
				set_post_thumbnail( $post_id, $image );
			}
		}

		// ACF may assign the permanent number or reset verification on this save.
		$data['post_title'] = CRMM_Trim_Number_Registry::for_post( $post_id ) ?: $data['post_title'];
		$result_notice = 'saved';
		if ( 'publish' === $intent ) {
			if ( CRMM_Trim_Readiness::evaluate( $post_id )['ready'] ) {
				$status = 'publish';
				$result_notice = 'published';
			} else {
				$result_notice = 'blocked';
			}
		} elseif ( 'draft' === $intent && 'publish' === $profile?->post_status ) {
			$result_notice = 'draft';
		}

		$result = wp_update_post( wp_slash( $data + array( 'ID' => $post_id, 'post_status' => $status ) ), true );
		if ( is_wp_error( $result ) ) {
			self::$errors[] = $result->get_error_message();
			self::$profile = get_post( $post_id );
			return;
		}
		if ( 'publish' === $status && 'publish' !== get_post_status( $post_id ) ) {
			$result_notice = 'publish' === $profile?->post_status ? 'returned_to_draft' : 'blocked';
		}

		wp_safe_redirect( add_query_arg( 'crmm_saved', $result_notice, self::url( $post_id ) ) );
		exit;
	}

	public static function enqueue_assets(): void {
		$post_id = self::$profile->ID ?? 0;
		acf_enqueue_scripts( array( 'post_id' => $post_id, 'uploader' => current_user_can( 'upload_files' ) ) );
		CRMM_Trim_Admin::enqueue_classification( $post_id );
		wp_enqueue_style( 'crmm-trim-profile-editor', plugins_url( 'assets/css/admin-profile-editor.css', CRMM_TRIM_CATALOG_FILE ), array( 'acf-input' ), CRMM_TRIM_CATALOG_VERSION );
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media( array( 'post' => $post_id ) );
			wp_enqueue_script( 'crmm-trim-profile-editor', plugins_url( 'assets/js/admin-profile-editor.js', CRMM_TRIM_CATALOG_FILE ), array( 'media-editor' ), CRMM_TRIM_CATALOG_VERSION, true );
		}
	}

	private static function render_feedback(): void {
		foreach ( self::$errors as $error ) {
			wp_admin_notice( esc_html( $error ), array( 'type' => 'error' ) );
		}
		$messages = array(
			'saved'             => array( 'success', __( 'Profile changes saved.', 'crmm-trim-catalog' ) ),
			'published'         => array( 'success', __( 'Profile published.', 'crmm-trim-catalog' ) ),
			'draft'             => array( 'success', __( 'Profile moved to draft.', 'crmm-trim-catalog' ) ),
			'blocked'           => array( 'warning', __( 'Changes saved. Complete the publishing requirements before publishing.', 'crmm-trim-catalog' ) ),
			'returned_to_draft' => array( 'warning', __( 'Changes saved. The profile moved to draft because it no longer meets the publishing requirements.', 'crmm-trim-catalog' ) ),
		);
		$key = sanitize_key( wp_unslash( $_GET['crmm_saved'] ?? '' ) );
		if ( ! self::$errors && isset( $messages[ $key ] ) ) {
			wp_admin_notice( esc_html( $messages[ $key ][1] ), array( 'type' => $messages[ $key ][0] ) );
		}
	}

	private static function render_groups( int $post_id ): void {
		foreach ( self::groups() as $section => $group_key ) {
			$group = acf_get_field_group( $group_key );
			if ( ! $group ) {
				continue;
			}
			$fields = self::fields( $group_key );
			if ( self::$errors ) {
				foreach ( $fields as &$field ) {
					if ( isset( $_POST['acf'][ $field['key'] ] ) ) {
						$field['value'] = wp_unslash( $_POST['acf'][ $field['key'] ] );
					}
				}
				unset( $field );
			}
			printf( '<section id="crmm-%1$s" class="crmm-profile-card"><h2>%2$s</h2><div class="acf-fields crmm-profile-fields">', esc_attr( $section ), esc_html( $group['title'] ) );
			acf_render_fields( $fields, $post_id );
			echo '</div></section>';
		}
	}

	private static function render_profile_details(): void {
		$profile = self::$profile;
		$post_id = $profile->ID ?? 0;
		$number  = $post_id ? CRMM_Trim_Number_Registry::for_post( $post_id ) : '';
		$title   = $number ?: self::input( 'crmm_title', 'auto-draft' === $profile->post_status ? '' : $profile->post_title );
		?>
		<section class="crmm-profile-card crmm-profile-details" aria-labelledby="crmm-details-heading">
			<h2 id="crmm-details-heading"><?php esc_html_e( 'Profile details', 'crmm-trim-catalog' ); ?></h2>
			<div class="crmm-profile-details-fields">
				<label for="title"><?php esc_html_e( 'Profile title', 'crmm-trim-catalog' ); ?></label>
				<input id="title" name="crmm_title" type="text" value="<?php echo esc_attr( $title ); ?>" <?php wp_readonly( '' !== $number ); ?>>
				<?php if ( ! $number ) : ?>
					<p class="description"><?php esc_html_e( 'The permanent part number becomes the title when it is assigned.', 'crmm-trim-catalog' ); ?></p>
				<?php endif; ?>
				<label for="crmm_excerpt"><?php esc_html_e( 'Excerpt', 'crmm-trim-catalog' ); ?></label>
				<textarea id="crmm_excerpt" name="crmm_excerpt" rows="2"><?php echo esc_textarea( self::input( 'crmm_excerpt', $profile->post_excerpt ?? '' ) ); ?></textarea>
				<label for="crmm_content"><?php esc_html_e( 'Profile description', 'crmm-trim-catalog' ); ?></label>
				<?php if ( self::edit_content() ) : ?>
					<textarea id="crmm_content" name="crmm_content" rows="4"><?php echo esc_textarea( self::input( 'crmm_content', $profile->post_content ?? '' ) ); ?></textarea>
				<?php else : ?>
					<p id="crmm_content"><?php esc_html_e( 'This description uses WordPress blocks.', 'crmm-trim-catalog' ); ?> <a href="<?php echo esc_url( get_edit_post_link( $post_id, 'raw' ) ); ?>"><?php esc_html_e( 'Edit the block layout', 'crmm-trim-catalog' ); ?></a></p>
				<?php endif; ?>
				<?php self::render_featured_image( $post_id ); ?>
			</div>
		</section>
		<?php
	}

	private static function render_featured_image( int $post_id ): void {
		$image = absint( self::input( 'crmm_featured_image', $post_id ? (string) get_post_thumbnail_id( $post_id ) : '' ) );
		?>
		<p class="crmm-field-label" id="crmm-featured-label"><?php esc_html_e( 'WordPress featured image', 'crmm-trim-catalog' ); ?></p>
		<p class="description"><?php esc_html_e( 'The publishing checklist uses the Profile Image in Public Profile Details.', 'crmm-trim-catalog' ); ?></p>
		<div class="crmm-featured-preview" id="crmm-featured-preview"><?php echo wp_get_attachment_image( $image, 'medium' ); ?></div>
		<?php if ( current_user_can( 'upload_files' ) ) : ?>
			<input name="crmm_featured_image" id="crmm-featured-image" type="hidden" value="<?php echo esc_attr( $image ); ?>">
			<button type="button" class="button" id="crmm-choose-featured" data-select="<?php esc_attr_e( 'Use this image', 'crmm-trim-catalog' ); ?>" data-title="<?php esc_attr_e( 'Choose a featured image', 'crmm-trim-catalog' ); ?>"><?php esc_html_e( 'Choose image', 'crmm-trim-catalog' ); ?></button>
			<button type="button" class="button-link-delete" id="crmm-remove-featured" <?php echo $image ? '' : 'hidden'; ?>><?php esc_html_e( 'Remove image', 'crmm-trim-catalog' ); ?></button>
		<?php endif; ?>
		<?php
	}

	public static function render(): void {
		$profile  = self::$profile;
		$post_id  = $profile->ID ?? 0;
		$status   = get_post_status_object( $profile->post_status ?? 'draft' );
		$live     = 'publish' === $status->name;
		$is_new   = 'auto-draft' === $status->name;
		$heading  = $is_new ? __( 'Add trim profile', 'crmm-trim-catalog' ) : __( 'Edit trim profile', 'crmm-trim-catalog' );
		$save     = $post_id && ! in_array( $status->name, array( 'draft', 'auto-draft' ), true ) ? __( 'Save changes', 'crmm-trim-catalog' ) : __( 'Save draft', 'crmm-trim-catalog' );
		?>
		<div class="wrap crmm-profile-editor">
			<a href="<?php echo esc_url( self::list_url() ); ?>"><?php esc_html_e( '← All trim profiles', 'crmm-trim-catalog' ); ?></a>
			<div class="crmm-profile-header">
				<h1><?php echo esc_html( $heading ); ?></h1>
				<span class="crmm-profile-status"><?php echo esc_html( 'auto-draft' === $status->name ? __( 'Draft', 'crmm-trim-catalog' ) : $status->label ); ?></span>
				<?php if ( $live ) : ?>
					<a class="button" href="<?php echo esc_url( get_permalink( $profile ) ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'View published profile', 'crmm-trim-catalog' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'crmm-trim-catalog' ); ?></span>
					</a>
				<?php endif; ?>
			</div>
			<?php if ( ! $is_new ) : ?>
				<p class="crmm-profile-record"><?php echo esc_html( $profile->post_title ); ?></p>
			<?php endif; ?>
			<a class="crmm-profile-mobile-jump" href="#crmm-profile-actions"><?php esc_html_e( 'Go to save and publish', 'crmm-trim-catalog' ); ?></a>
			<hr class="wp-header-end">
			<?php self::render_feedback(); ?>
			<form class="acf-form crmm-profile-layout" method="post" action="<?php echo esc_url( self::url( $post_id ) ); ?>">
				<?php wp_nonce_field( 'crmm_save_trim_profile_' . $post_id ); ?>
				<input type="hidden" name="post_ID" value="<?php echo esc_attr( $post_id ); ?>">
				<?php acf_form_data( array( 'screen' => self::PAGE, 'post_id' => $post_id ) ); ?>
				<div class="crmm-profile-main">
					<?php
					self::render_groups( $post_id );
					self::render_profile_details();
					?>
				</div>
				<aside class="crmm-profile-sidebar" aria-label="<?php esc_attr_e( 'Save and publish', 'crmm-trim-catalog' ); ?>">
					<section class="crmm-profile-card crmm-profile-actions" id="crmm-profile-actions">
						<h2><?php esc_html_e( 'Save and publish', 'crmm-trim-catalog' ); ?></h2>
						<div class="crmm-profile-actions-body">
							<button type="submit" class="button button-primary" name="crmm_intent" value="save"><?php echo esc_html( $save ); ?></button>
							<?php if ( $live ) : ?>
								<p><?php esc_html_e( 'Saving updates the live profile. Changes that fail the publishing checks return it to draft.', 'crmm-trim-catalog' ); ?></p>
								<?php if ( self::can_publish() ) : ?>
									<button type="submit" class="button" name="crmm_intent" value="draft"><?php esc_html_e( 'Move to draft', 'crmm-trim-catalog' ); ?></button>
								<?php endif; ?>
							<?php elseif ( $post_id && self::can_publish() && CRMM_Trim_Readiness::evaluate( $post_id )['ready'] ) : ?>
								<button type="submit" class="button" name="crmm_intent" value="publish"><?php esc_html_e( 'Save and publish', 'crmm-trim-catalog' ); ?></button>
							<?php else : ?>
								<p><?php esc_html_e( 'Save your changes and review the publishing requirements below.', 'crmm-trim-catalog' ); ?></p>
							<?php endif; ?>
						</div>
					</section>
					<section class="crmm-profile-card crmm-profile-panel" id="crmm-trim-number-registry">
						<h2><?php esc_html_e( 'Part number registry', 'crmm-trim-catalog' ); ?></h2>
						<?php CRMM_Trim_Admin::render_number_panel( $profile, false ); ?>
					</section>
					<section class="crmm-profile-card crmm-profile-panel">
						<h2><?php esc_html_e( 'Publishing requirements', 'crmm-trim-catalog' ); ?></h2>
						<?php if ( ! $is_new ) : ?>
							<?php CRMM_Trim_Readiness::render_requirements( $post_id ); ?>
						<?php else : ?>
							<p><?php esc_html_e( 'Save the draft to check its part number, approval, verification, dimensions, and profile image.', 'crmm-trim-catalog' ); ?></p>
						<?php endif; ?>
					</section>
					<?php if ( ! $is_new ) : ?>
						<a class="crmm-profile-advanced" href="<?php echo esc_url( get_edit_post_link( $post_id, 'raw' ) ); ?>"><?php esc_html_e( 'Open WordPress editor', 'crmm-trim-catalog' ); ?></a>
					<?php endif; ?>
				</aside>
			</form>
		</div>
		<?php
	}
}
