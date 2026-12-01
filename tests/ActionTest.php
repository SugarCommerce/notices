<?php
/**
 * Action tests.
 *
 * @package SugarCommerce\Notices
 */

declare( strict_types=1 );

namespace SugarCommerce\Notices\Tests;

use NoticesDied;
use PHPUnit\Framework\TestCase;
use SugarCommerce\Notices\Action;

/**
 * A link that does one thing and comes back saying so.
 *
 * What it is for is the order of the checks: the nonce is good for one
 * record and one change, it is checked before anything else, who is asking
 * is asked before anything is done, and what comes back says what happened.
 * Each of those is a test here that fails when the step is taken out.
 */
final class ActionTest extends TestCase {

	/**
	 * What the handler was handed, each time it ran.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $done = [];

	/**
	 * Forget the last test's notices, request and handler calls.
	 */
	protected function setUp(): void {
		notices_reset_globals();

		$this->done = [];
	}

	/**
	 * An action like a row link that blocks or allows an account.
	 *
	 * @param array<string, mixed> $config Over the defaults here.
	 *
	 * @return Action
	 */
	private function action( array $config = [] ): Action {
		return new Action(
			'myplugin_access',
			array_merge(
				[
					'context' => 'myplugin',
					'args'    => [
						'user_id' => 'absint',
						'change'  => 'sanitize_key',
					],
					'allowed' => static fn( array $args ): bool => $args['user_id'] > 0,
					'refused' => 'You may not change that.',
					'handler' => function ( array $args ): bool {
						$this->done[] = $args;

						return 'block' === $args['change'];
					},
					'notice'  => static fn( bool $blocked, array $args ): string => $blocked ? 'blocked' : 'not_' . $args['change'],
					'back'    => static fn( array $args ): string => 'https://example.test/wp-admin/user-edit.php?user_id=' . $args['user_id'] . '#access',
				],
				$config
			)
		);
	}

	/**
	 * Ask for a link's request, with a nonce.
	 *
	 * @param array<string, string> $query The query.
	 * @param string                $nonce The nonce's name it carries.
	 *
	 * @return void
	 */
	private function request( array $query, string $nonce ): void {
		$_GET                 = $query;
		$_REQUEST             = $query;
		$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce );
	}

	/**
	 * Run it, expecting it to stop.
	 *
	 * @param Action $action The action.
	 *
	 * @return NoticesDied
	 */
	private function dies( Action $action ): NoticesDied {
		try {
			$action->run();
		} catch ( NoticesDied $died ) {
			return $died;
		}

		$this->fail( 'It did not stop.' );
	}

	public function test_the_link_carries_the_action_its_arguments_in_order_and_a_nonce_for_them(): void {
		$this->assertSame(
			'https://example.test/wp-admin/admin-post.php?action=myplugin_access&user_id=5&change=block&_wpnonce=nonce-myplugin_access_5_block',
			$this->action()->url(
				[
					'change'  => 'block',
					'user_id' => 5,
					'other'   => 'not declared',
				]
			)
		);
	}

	public function test_an_empty_argument_is_left_out_of_the_link_but_still_names_the_nonce(): void {
		$this->assertSame(
			'https://example.test/wp-admin/admin-post.php?action=myplugin_access&user_id=5&_wpnonce=nonce-myplugin_access_5_',
			$this->action()->url( [ 'user_id' => 5 ] )
		);
	}

	public function test_the_nonce_is_for_one_record_and_one_change(): void {
		$action = $this->action();
		$nonce  = $action->nonce(
			[
				'user_id' => 5,
				'change'  => 'block',
			]
		);

		$this->assertSame( 'myplugin_access_5_block', $nonce );
		$this->assertNotSame(
			$nonce,
			$action->nonce(
				[
					'user_id' => 6,
					'change'  => 'block',
				]
			)
		);
		$this->assertNotSame(
			$nonce,
			$action->nonce(
				[
					'user_id' => 5,
					'change'  => 'allow',
				]
			)
		);
	}

	public function test_a_link_for_another_record_or_change_does_nothing(): void {
		$query = [
			'user_id' => '6',
			'change'  => 'block',
		];

		// Account 5's block, its query edited to name account 6.
		$this->request( $query, 'myplugin_access_5_block' );
		$this->assertSame( 403, $this->dies( $this->action() )->getCode() );

		// Account 6's allow, edited to block.
		$this->request( $query, 'myplugin_access_6_allow' );
		$this->dies( $this->action() );

		$this->assertSame( [], $this->done, 'Nothing was done.' );
	}

	public function test_somebody_not_allowed_is_refused_before_anything_is_done(): void {
		$seen = [];

		$action = $this->action(
			[
				'allowed' => static function ( array $args ) use ( &$seen ): bool {
					$seen[] = $args;

					return false;
				},
			]
		);

		$this->request(
			[
				'user_id' => '5',
				'change'  => 'block',
			],
			'myplugin_access_5_block'
		);

		$died = $this->dies( $action );

		$this->assertSame( 403, $died->getCode() );
		$this->assertSame( 'You may not change that.', $died->getMessage() );
		$this->assertSame(
			[
				[
					'user_id' => 5,
					'change'  => 'block',
				],
			],
			$seen,
			'Asked about the cleaned arguments.'
		);
		$this->assertSame( [], $this->done );
	}

	public function test_the_refusal_is_escaped(): void {
		$action = $this->action(
			[
				'allowed' => static fn(): bool => false,
				'refused' => '<b>No</b>',
			]
		);

		$this->request( [ 'user_id' => '5' ], 'myplugin_access_5_' );

		$this->assertSame( '&lt;b&gt;No&lt;/b&gt;', $this->dies( $action )->getMessage() );
	}

	public function test_it_does_it_and_the_notice_says_what_happened(): void {
		$this->request(
			[
				'user_id' => '5',
				'change'  => 'block',
			],
			'myplugin_access_5_block'
		);

		$this->assertSame(
			'https://example.test/wp-admin/user-edit.php?user_id=5&myplugin_notice=blocked#access',
			$this->action()->run()
		);
		$this->assertSame(
			[
				[
					'user_id' => 5,
					'change'  => 'block',
				],
			],
			$this->done
		);

		$this->request(
			[
				'user_id' => '5',
				'change'  => 'allow',
			],
			'myplugin_access_5_allow'
		);

		$this->assertStringContainsString( 'myplugin_notice=not_allow', $this->action()->run(), 'Another result, another notice.' );
	}

	public function test_a_notice_named_by_a_string_is_a_key_never_a_function(): void {
		$this->request( [ 'user_id' => '5' ], 'myplugin_access_5_' );

		$this->assertStringContainsString( 'myplugin_notice=date', $this->action( [ 'notice' => 'date' ] )->run() );
	}

	public function test_it_comes_back_to_the_screen_it_was_on_when_asked_to(): void {
		$this->request( [ 'user_id' => '5' ], 'myplugin_access_5_' );

		$GLOBALS['notices_referer'] = 'https://example.test/wp-admin/users.php?paged=2';

		$this->assertSame( 'https://example.test/wp-admin/users.php?paged=2&myplugin_notice=not_', $this->action( [ 'referer' => true ] )->run() );
		$this->assertStringStartsWith( 'https://example.test/wp-admin/user-edit.php?user_id=5', $this->action()->run(), 'Not asked to: back.' );

		$GLOBALS['notices_referer'] = false;

		$this->assertStringStartsWith( 'https://example.test/wp-admin/user-edit.php?user_id=5', $this->action( [ 'referer' => true ] )->run(), 'No referer: back.' );
	}

	public function test_arguments_are_cleaned_by_what_they_were_declared_with(): void {
		$_GET = [
			'user_id' => '7abc',
			'change'  => 'Block<script>',
		];

		$this->assertSame(
			[
				'user_id' => 7,
				'change'  => 'blockscript',
			],
			$this->action()->read()
		);

		$_GET = [
			'user_id' => [ '1' ],
			'note'    => " <b>hi</b>\\'s ",
		];

		$this->assertSame(
			[
				'user_id' => 0,
				'note'    => "hi's",
			],
			$this->action(
				[
					'args' => [
						'user_id' => 'absint',
						'note'    => null,
					],
				]
			)->read(),
			'Not a single value: as if missing. No callable: sanitize_text_field(), after unslashing.'
		);
	}

	public function test_registering_answers_admin_post(): void {
		$action = Action::register( 'myplugin_access', [] );

		$this->assertSame( 'myplugin_access', $action->name() );
		$this->assertSame( [ [ $action, 'handle' ] ], $GLOBALS['notices_hooks']['admin_post_myplugin_access'] );
	}
}
