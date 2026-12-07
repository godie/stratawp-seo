<?php
/**
 * Tests for SWPS_Visibility_Funnel::reduce_crawl_rows() — the last-bot
 * attribution rule for the crawl→visit funnel.
 *
 * Pure-PHP, no WordPress. Regression test: last_bot must be the bot of the
 * most recent hit, not the lexicographically greatest bot key (the previous
 * implementation used SQL MAX(bot_key), which mis-attributed the last crawl
 * whenever a post was hit by more than one AI bot).
 *
 * @package StrataWP_SEO
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

require_once __DIR__ . '/../../includes/class-visibility-funnel.php';

/**
 * @covers SWPS_Visibility_Funnel::reduce_crawl_rows
 */
class VisibilityFunnelLastBotTest extends TestCase {

	/**
	 * The bug: MAX(bot_key) picked 'perplexitybot' (lexicographically greater
	 * than 'claudebot') even though ClaudeBot made the most recent hit.
	 */
	public function test_last_bot_is_bot_of_most_recent_hit_not_greatest_key(): void {
		$rows = array(
			array( 'post_id' => 7, 'hits' => 1, 'last_seen' => '2026-01-01 10:00:00', 'bot_key' => 'perplexitybot' ),
			array( 'post_id' => 7, 'hits' => 1, 'last_seen' => '2026-01-02 09:00:00', 'bot_key' => 'claudebot' ),
		);

		$out = SWPS_Visibility_Funnel::reduce_crawl_rows( $rows );

		$this->assertSame( 7, $out[7]['post_id'] );
		$this->assertSame( 2, $out[7]['hits'] );
		$this->assertSame( '2026-01-02 09:00:00', $out[7]['last_crawl_at'] );
		$this->assertSame( 'claudebot', $out[7]['last_bot'] );
	}

	/**
	 * Hits from both the raw table and the daily rollup are summed.
	 */
	public function test_hits_are_summed_across_sources(): void {
		$rows = array(
			array( 'post_id' => 3, 'hits' => 1, 'last_seen' => '2026-01-05 08:00:00', 'bot_key' => 'gptbot' ),
			array( 'post_id' => 3, 'hits' => 14, 'last_seen' => '2026-01-04 00:00:00', 'bot_key' => 'gptbot' ),
		);

		$out = SWPS_Visibility_Funnel::reduce_crawl_rows( $rows );

		$this->assertSame( 15, $out[3]['hits'] );
		$this->assertSame( '2026-01-05 08:00:00', $out[3]['last_crawl_at'] );
		$this->assertSame( 'gptbot', $out[3]['last_bot'] );
	}

	/**
	 * Rows are expected newest-first; on an exact timestamp tie the first row
	 * seen wins (raw-table rows come before rollup rows in the query).
	 */
	public function test_tie_keeps_first_seen_row(): void {
		$rows = array(
			array( 'post_id' => 4, 'hits' => 1, 'last_seen' => '2026-01-03 12:00:00', 'bot_key' => 'claudebot' ),
			array( 'post_id' => 4, 'hits' => 1, 'last_seen' => '2026-01-03 12:00:00', 'bot_key' => 'gptbot' ),
		);

		$out = SWPS_Visibility_Funnel::reduce_crawl_rows( $rows );

		$this->assertSame( 2, $out[4]['hits'] );
		$this->assertSame( 'claudebot', $out[4]['last_bot'] );
	}

	/**
	 * A newer row without a bot key must not erase a known last_bot, but must
	 * still advance last_crawl_at.
	 */
	public function test_missing_bot_key_does_not_overwrite_known_bot(): void {
		$rows = array(
			array( 'post_id' => 5, 'hits' => 1, 'last_seen' => '2026-01-01 09:00:00', 'bot_key' => 'gptbot' ),
			array( 'post_id' => 5, 'hits' => 1, 'last_seen' => '2026-01-02 09:00:00', 'bot_key' => '' ),
		);

		$out = SWPS_Visibility_Funnel::reduce_crawl_rows( $rows );

		$this->assertSame( '2026-01-02 09:00:00', $out[5]['last_crawl_at'] );
		$this->assertSame( 'gptbot', $out[5]['last_bot'] );
	}

	/**
	 * Multiple posts are reduced independently and keyed by post_id.
	 */
	public function test_multiple_posts_reduced_independently(): void {
		$rows = array(
			array( 'post_id' => 2, 'hits' => 1, 'last_seen' => '2026-01-02 09:00:00', 'bot_key' => 'claudebot' ),
			array( 'post_id' => 1, 'hits' => 1, 'last_seen' => '2026-01-01 09:00:00', 'bot_key' => 'perplexitybot' ),
			array( 'post_id' => 1, 'hits' => 1, 'last_seen' => '2026-01-03 09:00:00', 'bot_key' => 'gptbot' ),
		);

		$out = SWPS_Visibility_Funnel::reduce_crawl_rows( $rows );

		$this->assertSame( 'gptbot', $out[1]['last_bot'] );
		$this->assertSame( 'claudebot', $out[2]['last_bot'] );
		$this->assertSame( array( 1, 2 ), array_keys( $out ) );
	}

	public function test_empty_rows_return_empty_array(): void {
		$this->assertSame( array(), SWPS_Visibility_Funnel::reduce_crawl_rows( array() ) );
	}

	public function test_zero_post_ids_are_skipped(): void {
		$rows = array(
			array( 'post_id' => 0, 'hits' => 1, 'last_seen' => '2026-01-01 09:00:00', 'bot_key' => 'gptbot' ),
			array( 'post_id' => 9, 'hits' => 1, 'last_seen' => '2026-01-01 09:00:00', 'bot_key' => 'gptbot' ),
		);

		$out = SWPS_Visibility_Funnel::reduce_crawl_rows( $rows );

		$this->assertSame( array( 9 => array(
			'post_id'       => 9,
			'hits'          => 1,
			'last_crawl_at' => '2026-01-01 09:00:00',
			'last_bot'      => 'gptbot',
		) ), $out );
	}
}
