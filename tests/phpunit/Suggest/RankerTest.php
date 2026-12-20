<?php
/**
 * Tests for the ranker.
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Tests\Suggest;

use Performant\InternalLinking\Index\Indexer;
use Performant\InternalLinking\Index\Links;
use Performant\InternalLinking\Index\Phrases;
use Performant\InternalLinking\Lifecycle;
use Performant\InternalLinking\Settings;
use Performant\InternalLinking\Suggest\Ranker;
use Performant\InternalLinking\Tests\Fixtures\LargeFixture;
use Performant\InternalLinking\Tests\Fixtures\LinkingFixture;
use Performant\InternalLinking\Text\Extractor;
use Performant\InternalLinking\Text\Normalizer;
use WP_UnitTestCase;

/**
 * Covers Suggest\Ranker.
 */
class RankerTest extends WP_UnitTestCase {

	const CONTEXT = 60;

	/**
	 * Fixture ids keyed A to I.
	 *
	 * @var array<string,int>
	 */
	private $ids = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
		global $wpdb;
		foreach ( Lifecycle::TABLES as $name ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		Links::reset_memo();
		Settings::flush();
		delete_option( Settings::OPTION );
	}

	public function tear_down() {
		Settings::flush();
		remove_all_filters( 'perflinking_suggestions' );
		remove_all_filters( 'perflinking_max_suggestions' );
		parent::tear_down();
	}

	private function fixture(): void {
		global $wpdb;
		update_option( 'home', 'http://garden.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = LinkingFixture::create();
		foreach ( $this->ids as $id ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table( 'posts' ),
				array(
					'post_id'   => $id,
					'post_type' => get_post_type( $id ),
					'modified'  => '2026-01-01 00:00:00',
					'state'     => 'new',
					'queued'    => 1,
				)
			);
			( new Indexer( new Extractor(), new Normalizer( 'en_US' ) ) )->read( $id );
		}
	}

	private function suggest( ?string $html = null ): array {
		$source = get_post( $this->ids['E'] );
		$texts  = array( '' => $html ?? $source->post_content );
		return ( new Ranker( new Normalizer( 'en_US' ) ) )->suggest( $source, $texts );
	}

	private function letters( array $result ): array {
		$flip = array_flip( $this->ids );
		return array_map(
			static function ( $s ) use ( $flip ) {
				return $flip[ $s['target_id'] ];
			},
			$result['suggestions']
		);
	}

	public function test_fixture_order(): void {
		$this->fixture();
		$result = $this->suggest();
		$this->assertSame( 'ok', $result['state'] );
		$this->assertSame( array( 'A', 'C', 'D', 'B' ), $this->letters( $result ) );
		$got = array();
		foreach ( $result['suggestions'] as $s ) {
			$got[] = array( $s['source'], $s['score'], $s['anchor'] );
		}
		$this->assertSame(
			array(
				array( 'keyword', 100, 'pruning of roses' ),
				array( 'seo', 90, 'compost heap' ),
				array( 'title', 80, 'shipping policy' ),
				array( 'title', 60, 'choose the best secateurs' ),
			),
			$got
		);
		$this->assertSame( 'Good ', $result['suggestions'][0]['before'] );
		$this->assertStringStartsWith( ' starts with sharp tools.', $result['suggestions'][0]['after'] );
		$this->assertSame( self::CONTEXT, mb_strlen( $result['suggestions'][0]['after'] ) );
		$this->assertSame( get_permalink( $this->ids['A'] ), $result['suggestions'][0]['url'] );
	}

	public function test_dismissed_ignored_and_left_out(): void {
		$this->fixture();
		update_post_meta( $this->ids['E'], '_perflinking_dismissed', array( $this->ids['D'] ) );
		$this->assertCount( 3, $this->suggest()['suggestions'] );
		delete_post_meta( $this->ids['E'], '_perflinking_dismissed' );

		update_option( Settings::OPTION, array( 'ignored' => array( 'Shipping Policy' ) ) );
		Settings::flush();
		$this->assertNotContains( 'D', $this->letters( $this->suggest() ) );
		update_option( Settings::OPTION, array( 'ignored' => array( 'choose the best secateurs' ) ) );
		Settings::flush();
		$this->assertNotContains( 'B', $this->letters( $this->suggest() ) );
		delete_option( Settings::OPTION );
		Settings::flush();

		global $wpdb;
		$wpdb->update( Lifecycle::table( 'posts' ), array( 'left_out' => 1 ), array( 'post_id' => $this->ids['A'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( 'A', $this->letters( $this->suggest() ) );
	}

	public function test_limit_and_left_out_source(): void {
		$this->fixture();
		update_option( Settings::OPTION, array( 'link_limit' => 1 ) );
		Settings::flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		$result = $this->suggest( '<p>One <a href="http://garden.test/x/">link</a> and pruning of roses.</p>' );
		$this->assertSame( array( 'at_limit', 1, 1, array() ), array( $result['state'], $result['links'], $result['limit'], $result['suggestions'] ) );
		$this->assertLessThan( 3, $wpdb->num_queries - $before );
		delete_option( Settings::OPTION );
		Settings::flush();
		update_post_meta( $this->ids['E'], '_perflinking_left_out', '1' );
		$this->assertSame( 'left_out', $this->suggest()['state'] );
	}

	public function test_existing_link_self_and_shared_keyword(): void {
		$this->fixture();
		$d = get_permalink( $this->ids['D'] );
		$this->assertSame( 'http://garden.test/shipping-policy/', $d );
		$html = '<p>See <a href="http://garden.test/shipping-policy?x=1#y">it</a>. Our shipping policy.</p>';
		$this->assertNotContains( 'D', $this->letters( $this->suggest( $html ) ) );

		$self = ( new Ranker( new Normalizer( 'en_US' ) ) )->suggest( get_post( $this->ids['A'] ), array( '' => '<p>pruning of roses and rose pruning guide</p>' ) );
		$this->assertNotContains( $this->ids['A'], array_column( $self['suggestions'], 'target_id' ) );

		$other = self::factory()->post->create( array( 'post_title' => 'Pruning of Roses' ) );
		Phrases::replace( $other, Phrases::build( get_post( $other ), array(), new Normalizer( 'en_US' ) ) );
		$this->add_row( $other );
		$result = $this->suggest( '<p>Learn pruning of roses today.</p>' );
		$this->assertSame( array( $this->ids['A'], $other ), array_column( $result['suggestions'], 'target_id' ) );
	}

	private function add_row( int $id ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'posts' ),
			array(
				'post_id'   => $id,
				'post_type' => 'post',
				'modified'  => '2026-02-01 00:00:00',
				'state'     => 'indexed',
			)
		);
	}

	public function test_max_suggestions_and_filter(): void {
		$source = self::factory()->post->create( array( 'post_title' => 'Source Post' ) );
		$words  = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$word    = 'zq' . chr( 97 + intdiv( $i, 26 ) ) . chr( 97 + $i % 26 ) . 'x';
			$words[] = $word;
			$id      = self::factory()->post->create( array( 'post_title' => ucfirst( $word ) . ' ' . $word . 'y' ) );
			update_post_meta( $id, '_perflinking_keywords', array( $word . ' ' . $word . 'y' ) );
			Phrases::replace( $id, Phrases::build( get_post( $id ), array(), new Normalizer( 'en_US' ) ) );
			$this->add_row( $id );
		}
		$html = '<p>';
		foreach ( $words as $i => $word ) {
			$html .= $word . ' ' . $word . 'y. ';
		}
		$html  .= '</p>';
		$ranker = new Ranker( new Normalizer( 'en_US' ) );
		$post   = get_post( $source );
		$this->assertCount( 10, $ranker->suggest( $post, array( '' => $html ) )['suggestions'] );
		add_filter(
			'perflinking_max_suggestions',
			static function () {
				return 60;
			}
		);
		$this->assertCount( 50, $ranker->suggest( $post, array( '' => $html ) )['suggestions'] );
		remove_all_filters( 'perflinking_max_suggestions' );
		add_filter(
			'perflinking_suggestions',
			static function ( $items ) {
				$items[] = array_merge( $items[0], array( 'target_id' => 999999 ) );
				return $items;
			}
		);
		$this->assertCount( 10, $ranker->suggest( $post, array( '' => $html ) )['suggestions'] );
	}

	public function test_large_fixture_query_budget(): void {
		global $wpdb;
		$ids = LargeFixture::create();
		Settings::flush();
		$post   = get_post( $ids['long_id'] );
		$before = $wpdb->num_queries;
		( new Ranker( new Normalizer( 'en_US' ) ) )->suggest( $post, array( '' => $post->post_content ) );
		$this->assertLessThanOrEqual( 20, $wpdb->num_queries - $before );
		LargeFixture::remove();
	}
}
