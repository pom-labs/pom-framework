<?php

namespace POMFramework\Mcp;

use WP_Error;

/** A human can authorize a bounded set of direct site edits without approving each preview. */
final class WriteAccess {
	public const TOOLS = array( 'pom_get_write_access', 'pom_request_write_access' );
	public const DURATIONS = array( 60, 120 );

	private ReviewStore $store;
	private TokenStore $tokens;
	private array $operations;

	public function __construct( ReviewStore $store, TokenStore $tokens, array $operations ) {
		$this->store = $store;
		$this->tokens = $tokens;
		$this->operations = $operations;
	}

	public static function labels(): array {
		return array(
			'content'  => __( 'Create and edit draft or pending pages and posts, their featured images and CSS, and create authoring plans', 'pom-framework' ),
			'media'    => __( 'Upload images and edit media descriptions', 'pom-framework' ),
			'design'   => __( 'Change site-wide colors, fonts, buttons, styles and CSS, and rebuild assets', 'pom-framework' ),
			'publish'  => __( 'Publish pages and posts and edit live content, featured images and CSS', 'pom-framework' ),
			'homepage' => __( 'Set a published page as the static homepage', 'pom-framework' ),
		);
	}

	/** Freeze operation names at consent so later provider additions cannot widen an existing decision. */
	public function catalog(): array {
		$groups = array();
		$labels = self::labels();
		foreach ( $this->operations as $operation ) {
			if ( $operation->effect !== Operation::WRITE || ! is_callable( $operation->temporary_target ) || ! $operation->allows_site_writes() ) { continue; }
			foreach ( array_intersect( $operation->temporary_scopes, array_keys( $labels ) ) as $scope ) {
				$groups[ $scope ][] = $operation->name;
			}
		}
		return $groups;
	}

	private function direct( array $actor ): bool {
		return ( $actor['auth_type'] ?? '' ) === 'oauth' && ! AccountGateway::registered() && ! AccountDestination::actor( $actor )
			&& ! empty( $actor['grant_fingerprint'] ) && ! empty( $actor['grant_id'] ) && get_current_user_id() === (int) $actor['user_id']
			&& in_array( Settings::WRITE_SCOPE, $actor['scopes'] ?? array(), true ) && Settings::get()['enabled'] && Settings::writes_enabled();
	}

	public function discover( array $input, array $actor ) {
		if ( ! $this->direct( $actor ) ) { return self::unavailable(); }
		$groups = $this->catalog();
		$result = array( 'site_url' => Settings::issuer(), 'duration_minutes' => self::DURATIONS, 'default_minutes' => 60,
			'scopes' => array_intersect_key( self::labels(), $groups ), 'operations' => $groups, 'active' => array(), 'pending' => array() );
		foreach ( $this->store->access_records() as $id => $record ) {
			if ( hash_equals( $record['owner'], Reviews::owner( $actor ) ) ) {
				$result[ $record['status'] === 'approved' ? 'active' : 'pending' ][] = Reviews::describe( $id, $record );
			}
		}
		return $result;
	}

	public function request( array $input, array $actor ) {
		if ( ! $this->direct( $actor ) ) { return self::unavailable(); }
		$scopes = $input['scopes'] ?? null;
		$minutes = $input['duration_minutes'] ?? 60;
		$catalog = $this->catalog();
		$page = $input['page_id'] ?? 0;
		if ( ! is_array( $scopes ) || ! $scopes || array_filter( $scopes, 'is_string' ) !== $scopes || array_diff( $scopes, array_keys( $catalog ) )
			|| count( $scopes ) !== count( array_unique( $scopes ) ) || ! in_array( $minutes, self::DURATIONS, true )
			|| ( isset( $input['page_id'] ) && ( ! is_int( $page ) || $page < 1 || array_diff( $scopes, array( 'publish', 'homepage' ) )
				|| get_post_type( $page ) !== 'page' || ! current_user_can( 'edit_post', $page ) ) ) ) {
			return self::unavailable();
		}
		$client = $this->tokens->get_client( $actor['client_id'] );
		if ( ! $client ) { return self::unavailable(); }
		$record = array(
			'user' => get_current_user_id(), 'blog' => get_current_blog_id(), 'owner' => Reviews::owner( $actor ),
			'connection' => Reviews::reference( $actor ), 'tool' => __( 'Temporary write access', 'pom-framework' ),
			'status' => 'pending', 'expires' => time() + 15 * MINUTE_IN_SECONDS, 'entries' => array(),
			'review_mode' => $input['review_mode'] ?? 'auto',
			'access' => array( 'client' => sanitize_text_field( $client['client_name'] ), 'duration_minutes' => $minutes,
				'page_id' => $page, 'scopes' => array_values( $scopes ), 'operations' => array_intersect_key( $catalog, array_flip( $scopes ) ) ),
		);
		// An interrupted client can repeat a request without creating a second consent or extending its expiry.
		foreach ( $this->store->access_records() as $id => $existing ) {
			if ( hash_equals( $record['owner'], $existing['owner'] ) && $record['review_mode'] === $existing['review_mode']
				&& $record['access']['operations'] === $existing['access']['operations'] && $page === $existing['access']['page_id']
				&& $minutes === $existing['access']['duration_minutes'] ) {
				return Reviews::describe( $id, $existing );
			}
		}
		$id = $this->store->create( $record );
		return is_wp_error( $id ) ? $id : Reviews::describe( $id, $record );
	}

	/** Match one consent, never a union of grants or a client-supplied classification. */
	private function covers( ?array $grant, array $actor, Operation $operation, array $entry ): bool {
		if ( ! isset( $grant['access'] ) || $grant['status'] !== 'approved' || $grant['expires'] <= time()
			|| ! hash_equals( $grant['owner'], Reviews::owner( $actor ) ) || ! $this->direct( $actor )
			|| $operation->effect !== Operation::WRITE || ! $operation->allows_site_writes() || ! is_callable( $operation->temporary_target ) ) { return false; }
		$target = ( $operation->temporary_target )( $entry['arguments'], $entry['preview'] );
		$scope = $target['scope'] ?? '';
		$access = $grant['access'];
		$allowed = $access['operations'][ $scope ] ?? array();
		if ( ! in_array( $scope, $operation->temporary_scopes, true ) || ! in_array( $operation->name, $allowed, true ) ) { return false; }
		if ( isset( $target['operation'] ) ) {
			// A resolved journal step also needs its inner operation's live site permissions.
			$inner = $this->operations[ $target['operation'] ] ?? null;
			if ( ! $inner || $inner->effect !== Operation::WRITE || ! $inner->allows_site_writes()
				|| ! in_array( $inner->name, $allowed, true ) || ! in_array( $scope, $inner->temporary_scopes, true ) ) { return false; }
		}
		return ! $access['page_id'] || $access['page_id'] === ( $target['page_id'] ?? 0 );
	}

	/** Keep the original one-shot review, preview hash, receipt and claim for every covered write. */
	public function authorize( array $record, array $actor, Operation $operation ): array {
		if ( $record['review_mode'] !== 'auto' || ! $this->direct( $actor ) || ! $operation->temporary_scopes ) { return $record; }
		foreach ( $this->store->access_records() as $id => $grant ) {
			if ( ! $this->covers( $grant, $actor, $operation, $record['entries'][0] ) ) { continue; }
			$record['status'] = 'approved';
			$record['decision'] = array( 'status' => 'approved', 'source' => 'temporary_access', 'access_id' => $id,
				'recorded_at' => gmdate( 'c' ), 'access_expires_at' => gmdate( 'c', $grant['expires'] ) );
			break;
		}
		return $record;
	}

	/** A later grant must never resurrect work queued under an expired or revoked decision. */
	public function valid( array $record, array $actor, Operation $operation ): bool {
		if ( ( $record['decision']['source'] ?? '' ) !== 'temporary_access' ) { return true; }
		[ $grant ] = $this->store->load( $record['decision']['access_id'] );
		return $this->covers( $grant, $actor, $operation, $record['entries'][0] );
	}

	/** Editors can also find their revocation links without permission to manage site settings. */
	public static function list_active(): void {
		if ( ! Settings::get()['enabled'] || ! Settings::writes_enabled() || AccountGateway::registered() ) { return; }
		$tokens = new TokenStore( new Storage() );
		$links = array();
		foreach ( ( new ReviewStore() )->access_records() as $id => $record ) {
			if ( $record['status'] !== 'approved' ) { continue; }
			$actor = $tokens->resume( $record['connection'] );
			if ( ! $actor || ! hash_equals( $record['owner'], Reviews::owner( $actor ) ) ) { continue; }
			$links[] = Reviews::describe( $id, $record );
		}
		if ( ! $links ) { return; }
		?>
		<section class="pom-mcp-panel">
			<h2><?php esc_html_e( 'Your temporary MCP write access', 'pom-framework' ); ?></h2>
			<ul>
				<?php foreach ( $links as $link ) : ?>
					<li>
						<strong><?php echo esc_html( $link['write_access']['client'] ); ?></strong>
						<?php echo esc_html( implode( ', ', $link['write_access']['scopes'] ) . ' · ' . wp_date( 'Y-m-d H:i T', strtotime( $link['expires_at'] ) ) ); ?>
						<a href="<?php echo esc_url( $link['review_url'] ); ?>"><?php esc_html_e( 'Review or revoke access', 'pom-framework' ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	public static function render( array $review, string $nonce ): void {
		$access = $review['write_access'];
		$status = $review['approval_status'];
		?>
		<h1><?php esc_html_e( 'Temporary write access', 'pom-framework' ); ?></h1>
		<p><strong><?php echo esc_html( $access['client'] ); ?></strong> · <?php echo esc_html( wp_get_current_user()->user_login . ' · ' . $review['site_url'] ); ?></p>
		<?php if ( $access['page_id'] ) : ?>
			<p><strong><?php esc_html_e( 'Only this page', 'pom-framework' ); ?></strong> <?php echo esc_html( '#' . $access['page_id'] . ' ' . get_the_title( $access['page_id'] ) ); ?></p>
		<?php else : ?>
			<p><strong><?php esc_html_e( 'Applies across this site', 'pom-framework' ); ?></strong></p>
		<?php endif; ?>
		<ul style="list-style:disc;padding-inline-start:1.5em">
			<?php foreach ( $access['labels'] as $label ) : ?>
				<li><?php echo esc_html( $label ); ?></li>
			<?php endforeach; ?>
		</ul>
		<?php if ( in_array( $status, array( 'pending', 'approved' ), true ) ) : ?>
			<p><?php esc_html_e( 'While access is active, this connection can make the listed changes without asking again, including from other conversations using the same connection. Revoke access here or from your WordPress profile. Revocation stops waiting changes and leaves completed changes in place.', 'pom-framework' ); ?></p>
			<p>
				<strong><?php echo $status === 'pending' ? esc_html__( 'Decide before', 'pom-framework' ) : esc_html__( 'Access expires', 'pom-framework' ); ?></strong>
				<?php echo esc_html( wp_date( 'Y-m-d H:i T', strtotime( $review['expires_at'] ) ) ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( $review['review_url'] ); ?>">
				<?php wp_nonce_field( $nonce ); ?>
				<?php if ( $status === 'pending' ) : ?>
					<p>
						<label for="pom-access-duration"><?php esc_html_e( 'Duration from approval', 'pom-framework' ); ?></label>
						<select name="duration_minutes" id="pom-access-duration">
							<option value="60" <?php selected( $access['duration_minutes'], 60 ); ?>><?php esc_html_e( '1 hour', 'pom-framework' ); ?></option>
							<option value="120" <?php selected( $access['duration_minutes'], 120 ); ?>><?php esc_html_e( '2 hours', 'pom-framework' ); ?></option>
						</select>
					</p>
					<button type="submit" name="decision" value="approved"><?php esc_html_e( 'Authorize temporary access', 'pom-framework' ); ?></button>
					<button type="submit" name="decision" value="rejected"><?php esc_html_e( 'Reject request', 'pom-framework' ); ?></button>
				<?php else : ?>
					<button type="submit" name="decision" value="revoked"><?php esc_html_e( 'Revoke temporary access', 'pom-framework' ); ?></button>
				<?php endif; ?>
			</form>
		<?php else : ?>
			<p><strong><?php echo $status === 'revoked' ? esc_html__( 'Temporary access revoked.', 'pom-framework' ) : esc_html__( 'Request rejected.', 'pom-framework' ); ?></strong></p>
		<?php endif; ?>
		<?php
	}

	public static function unavailable(): WP_Error {
		return new WP_Error( 'pom_mcp_write_access_unavailable', 'Temporary access is unavailable for this scope, page or connection. Check pom_get_write_access and any existing task before continuing.', array( 'status' => 403 ) );
	}
}
