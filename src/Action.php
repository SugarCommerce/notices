<?php
/**
 * A link that does one thing, then comes back and says so.
 *
 * @package   SugarCommerce\Notices
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Notices;

/**
 * An admin-post link that changes one thing and comes back with a notice.
 *
 * Unlock this address, sign that device out, block this account: a button
 * on a screen that is a form already (a profile), or in a list's row
 * links, where a second form is not allowed. So it is a link to
 * admin-post.php, and every one of them is the same five steps -- read the
 * arguments, check a nonce, check who is asking, do it, go back and say
 * what happened -- written out again each time, and each copy is one
 * place to forget a step.
 *
 * This is the declaration:
 *
 *     $unlock = Action::register( 'myplugin_unlock', [
 *         'context' => 'myplugin',                          // whose notices
 *         'args'    => [ 'user_id' => 'absint', 'address' => null ],
 *         'allowed' => fn( array $args ): bool => current_user_can( 'edit_user', $args['user_id'] ),
 *         'refused' => __( 'You may not lift that lockout.', 'my-plugin' ),
 *         'handler' => fn( array $args ) => myplugin_unlock( $args['address'] ),
 *         'notice'  => 'unlocked',                          // or fn( $result, $args ): string
 *         'back'    => fn( array $args ): string => get_edit_user_link( $args['user_id'] ),
 *     ] );
 *
 *     echo esc_url( $unlock->url( [ 'user_id' => 5, 'address' => '192.0.2.1' ] ) );
 *
 * The nonce is named for the action and every argument's value, in the
 * order the arguments are declared -- `myplugin_unlock_5_192.0.2.1` -- so a
 * link for one record and one change does nothing to another record, or
 * makes another change, however its query is edited. It is checked before
 * `allowed` is asked, and `allowed` before anything is done.
 *
 * @since 1.0.0
 */
final class Action {

	/**
	 * What it was declared with, defaults filled in.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * Declare an action. Not hooked yet: hook() does that.
	 *
	 * Configuration:
	 *
	 * - `context` The notices context the result is said in (register()'s).
	 * - `args`    The query arguments after `action`, by name, in the order
	 *             that names the nonce, each with what cleans it -- a
	 *             callable handed the unslashed string, or null for
	 *             sanitize_text_field().
	 * - `allowed` callable( array $args ): bool. False stops with a 403.
	 * - `refused` What a 403 says. Plain text.
	 * - `handler` callable( array $args ): mixed. Does it.
	 * - `notice`  The notice's key (a string is always a key), or
	 *             callable( mixed $result, array $args ): string, which
	 *             picks it from what the handler returned.
	 * - `back`    callable( array $args ): string. Where to come back to.
	 * - `referer` Come back to the screen the link was on, and to `back`
	 *             only when there is none. Default false.
	 *
	 * @param string               $name   The admin-post action.
	 * @param array<string, mixed> $config Its configuration.
	 * @since 1.0.0
	 */
	public function __construct( private readonly string $name, array $config ) {
		$this->config = array_merge(
			[
				'context' => '',
				'args'    => [],
				'allowed' => static fn(): bool => false,
				'refused' => '',
				'handler' => static fn() => null,
				'notice'  => '',
				'back'    => static fn(): string => admin_url(),
				'referer' => false,
			],
			$config
		);
	}

	/**
	 * Declare one and hook it.
	 *
	 * @param string               $name   The admin-post action.
	 * @param array<string, mixed> $config Its configuration; see the constructor.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public static function register( string $name, array $config ): self {
		return ( new self( $name, $config ) )->hook();
	}

	/**
	 * Answer `admin_post_{name}`.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public function hook(): self {
		add_action( 'admin_post_' . $this->name, [ $this, 'handle' ] );

		return $this;
	}

	/**
	 * The admin-post action.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * The link: admin-post.php with the action, the arguments in their
	 * declared order -- an empty one left out -- and the nonce.
	 *
	 * @param array<string, mixed> $args The arguments, by name.
	 *
	 * @return string As wp_nonce_url() gives it; esc_url() to print.
	 * @since 1.0.0
	 */
	public function url( array $args ): string {
		$query = [ 'action' => $this->name ];

		foreach ( array_keys( $this->config['args'] ) as $arg ) {
			$value = $args[ $arg ] ?? '';

			if ( '' !== $value ) {
				$query[ $arg ] = $value;
			}
		}

		return wp_nonce_url( add_query_arg( $query, admin_url( 'admin-post.php' ) ), $this->nonce( $args ) );
	}

	/**
	 * The nonce's name: the action and each argument's value, joined by
	 * underscores, so it is good for that record and that change only.
	 *
	 * @param array<string, mixed> $args The arguments, by name.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function nonce( array $args ): string {
		$parts = [ $this->name ];

		foreach ( array_keys( $this->config['args'] ) as $arg ) {
			$parts[] = (string) ( $args[ $arg ] ?? '' );
		}

		return implode( '_', $parts );
	}

	/**
	 * The arguments from the request, each cleaned. One that is missing, or
	 * not a single value, is cleaned from ''.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public function read(): array {
		$args = [];

		foreach ( $this->config['args'] as $arg => $clean ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Read to name the nonce, which is checked before anything is done; cleaned by its declared callable.
			$raw = $_GET[ $arg ] ?? '';
			$raw = is_scalar( $raw ) ? wp_unslash( (string) $raw ) : '';

			$args[ $arg ] = is_callable( $clean ) ? $clean( $raw ) : sanitize_text_field( $raw );
		}

		return $args;
	}

	/**
	 * Check, do it, and say where to go: everything handle() does but the
	 * redirect.
	 *
	 * @return string Where to go, with the notice.
	 * @since 1.0.0
	 */
	public function run(): string {
		$args = $this->read();

		check_admin_referer( $this->nonce( $args ) );

		if ( ! ( $this->config['allowed'] )( $args ) ) {
			wp_die( esc_html( (string) $this->config['refused'] ), 403 );
		}

		$result = ( $this->config['handler'] )( $args );
		// A string is a key, never a function's name: `date` is a fine key.
		$notice = is_string( $this->config['notice'] ) ? $this->config['notice'] : ( $this->config['notice'] )( $result, $args );

		return Notices::url( (string) $this->config['context'], (string) $notice, $this->back( $args ) );
	}

	/**
	 * The admin-post handler.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function handle(): void {
		wp_safe_redirect( $this->run() );
		exit;
	}

	/**
	 * Where to come back to.
	 *
	 * @param array<string, mixed> $args The arguments.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private function back( array $args ): string {
		$referer = $this->config['referer'] ? wp_get_referer() : false;

		return is_string( $referer ) && '' !== $referer ? $referer : (string) ( $this->config['back'] )( $args );
	}
}
