<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Test\Integration;

use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Crypt\Random;
use MediaWiki\Status\Status;
use MediaWikiIntegrationTestCase;

/**
 * @group Database
 * @covers \MediaWiki\Extension\SecurePoll\Talliers\ElectionTallier
 */
class ElectionTallierTest extends MediaWikiIntegrationTestCase {

	public function testSavedTallyRandomizesRankingsAndComments(): void {
		// Load a test election that contains some votes.
		$context = Context::newFromXmlFile( dirname( __DIR__ ) . '/data/stv-comments-test.xml' );
		$this->assertNotFalse( $context );
		$election = $context->getElection( 70 );

		// Mock the randomizer and return a different order than the starting order, so that the
		// test isn't flaky.
		$random = $this->createMock( Random::class );
		$random->method( 'open' )->willReturn( Status::newGood() );
		$random->method( 'shuffle' )->willReturnCallback( static function ( array $items ): array {
			return array_reverse( $items );
		} );
		$context->random = $random;

		// Tally the election.
		$status = $election->tally();
		$this->assertTrue( $status->isOK() );
		$election->saveTallyResult( $this->getDb(), $status->value->getJSONResult() );
		$result = $election->getTalliesFromDb( $this->getDb() )[0]['result'];

		$this->assertSame( [ '74_72', '73_74', '72_73' ], array_keys( $result['results'][71]['rankedVotes'] ) );
		$this->assertSame( [ 'third', 'second', 'first' ], $result['comments'] );
		$this->assertSame( [ 1 => 74, 2 => 72 ], $result['results'][71]['rankedVotes']['74_72']['rank'] );
	}
}
