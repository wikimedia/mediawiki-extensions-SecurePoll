<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Test\Unit;

use MediaWiki\Extension\SecurePoll\Ballots\Ballot;
use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Crypt\Random;
use MediaWiki\Extension\SecurePoll\Entities\Election;
use MediaWiki\Extension\SecurePoll\Entities\Option;
use MediaWiki\Extension\SecurePoll\Entities\Question;
use MediaWiki\Extension\SecurePoll\Store\Store;
use MediaWiki\Extension\SecurePoll\Talliers\ElectionTallier;
use MediaWiki\Extension\SecurePoll\Talliers\STVTallier;
use MediaWiki\Extension\SecurePoll\Talliers\Tallier;
use MediaWiki\Extension\SecurePoll\VoteRecord;
use MediaWiki\Status\Status;
use MediaWikiUnitTestCase;
use RuntimeException;

/**
 * @covers \MediaWiki\Extension\SecurePoll\Talliers\ElectionTallier
 */
class ElectionTallierTest extends MediaWikiUnitTestCase {

	public function testGetJSONResultAfterAddingSTVRecords(): void {
		// Mock the randomizer and return a different order than the starting order, so that the
		// test isn't flaky.
		$random = $this->createMock( Random::class );
		$random->method( 'open' )->willReturn( Status::newGood() );
		$random->expects( $this->exactly( 2 ) )->method( 'shuffle' )
			->willReturnCallback( static function ( array $items ): array {
				return array_reverse( $items );
			} );

		$context = $this->createMock( Context::class );
		$context->method( 'getRandom' )->willReturn( $random );
		$options = [];
		foreach ( [ 15, 16, 17 ] as $id ) {
			$option = $this->createMock( Option::class );
			$option->method( 'getId' )->willReturn( $id );
			$option->method( 'getMessage' )->willReturn( (string)$id );
			$options[] = $option;
		}

		$question = $this->createMock( Question::class );
		$question->method( 'getId' )->willReturn( 14 );
		$question->method( 'getOptions' )->willReturn( $options );

		$election = $this->createMock( Election::class );
		$election->method( 'getQuestions' )->willReturn( [ $question ] );
		$election->method( 'getTallyType' )->willReturn( 'droop-quota' );

		$tallier = new ElectionTallier( $context, $election );
		$tallier->crypt = false;
		$tallier->talliers[14] = new STVTallier( $context, $tallier, $question );

		$ballot = $this->createMock( Ballot::class );
		$ballot->method( 'unpackRecord' )->willReturnMap( [
			[ 'first', [ 14 => [ 15, 16 ] ] ],
			[ 'second', [ 14 => [ 16, 17 ] ] ],
			[ 'third', [ 14 => [ 15, 16 ] ] ],
		] );
		$tallier->ballot = $ballot;

		$store = $this->createMock( Store::class );
		foreach ( [ 'first', 'second', 'third' ] as $record ) {
			$status = $tallier->addRecord(
				$store,
				VoteRecord::newFromBallotData( $record, "comment $record" )->getBlob()
			);
			$this->assertTrue( $status->isOK() );
		}

		$result = $tallier->getJSONResult();
		$this->assertSame( [ '16_17', '15_16' ], array_keys( $result['results'][14]['rankedVotes'] ) );
		$this->assertSame( 2, $result['results'][14]['rankedVotes']['15_16']['count'] );
		$this->assertSame( [ 'comment third', 'comment second', 'comment first' ], $result['comments'] );
	}

	public function testGetJSONResultRandomizesRankingsAndCommentsIndependently(): void {
		$rankedVotes = [
			'15_16' => [ 'count' => 2, 'rank' => [ 1 => 15, 2 => 16 ] ],
			'16_17' => [ 'count' => 1, 'rank' => [ 1 => 16, 2 => 17 ] ],
			'17_15' => [ 'count' => 1, 'rank' => [ 1 => 17, 2 => 15 ] ],
		];
		$comments = [ 'first', 'second', 'third' ];

		$random = $this->createMock( Random::class );
		$random->expects( $this->once() )->method( 'open' )->willReturn( Status::newGood() );
		$random->expects( $this->exactly( 2 ) )->method( 'shuffle' )
			->willReturnCallback( static function ( array $items ): array {
				if ( $items === [ '15_16', '16_17', '17_15' ] ) {
					return [ '17_15', '15_16', '16_17' ];
				}
				return array_reverse( $items );
			} );
		$random->expects( $this->once() )->method( 'close' );

		$tallier = $this->newElectionTallier( [
			14 => [ 'rankedVotes' => $rankedVotes, 'resultsLog' => [ 'elected' => [ 15 ] ] ],
			20 => [ 'rankedVotes' => [] ],
			30 => [ 'otherResult' => 'unchanged' ],
		], $random );
		$tallier->comments = $comments;
		$result = $tallier->getJSONResult();

		$this->assertSame( [ '17_15', '15_16', '16_17' ], array_keys( $result['results'][14]['rankedVotes'] ) );
		foreach ( $rankedVotes as $key => $vote ) {
			$this->assertSame( $vote, $result['results'][14]['rankedVotes'][$key] );
		}
		$this->assertSame( [ 'third', 'second', 'first' ], $result['comments'] );
		$this->assertSame( [ 'elected' => [ 15 ] ], $result['results'][14]['resultsLog'] );
		$this->assertSame( [], $result['results'][20]['rankedVotes'] );
		$this->assertSame( [ 'otherResult' => 'unchanged' ], $result['results'][30] );
		$this->assertSame( $comments, $tallier->comments );
	}

	public function testGetJSONResultWithoutFieldsToShuffle(): void {
		$random = $this->createMock( Random::class );
		$random->expects( $this->never() )->method( 'open' );

		$tallier = $this->newElectionTallier( [
			14 => [ 'otherResult' => 'unchanged' ],
			20 => [ 'rankedVotes' => [] ],
			30 => [ 'rankedVotes' => [ '15' => [ 'count' => 1, 'rank' => [ 1 => 15 ] ] ] ],
		], $random );

		$result = $tallier->getJSONResult();
		$this->assertArrayNotHasKey( 'comments', $result );
		$this->assertArrayNotHasKey( 'rankedVotes', $result['results'][14] );
		$this->assertSame( [], $result['results'][20]['rankedVotes'] );
		$this->assertSame( [ '15' => [ 'count' => 1, 'rank' => [ 1 => 15 ] ] ],
			$result['results'][30]['rankedVotes'] );

		$tallier->comments = [ 'only comment' ];
		$this->assertSame( [ 'only comment' ], $tallier->getJSONResult()['comments'] );
	}

	public function testRandomizerFailureStopsResultSerialization(): void {
		$random = $this->createMock( Random::class );
		$random->expects( $this->once() )->method( 'open' )
			->willReturn( Status::newFatal( 'securepoll-dump-no-urandom' ) );
		$random->expects( $this->never() )->method( 'shuffle' );

		$tallier = $this->newElectionTallier( [ 14 => [] ], $random );
		$tallier->comments = [ 'first', 'second' ];

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'tally result must be randomized' );
		$tallier->getJSONResult();
	}

	public function testRandomizerIsClosedIfShuffleFails(): void {
		$random = $this->createMock( Random::class );
		$random->method( 'open' )->willReturn( Status::newGood() );
		$random->method( 'shuffle' )->willThrowException( new RuntimeException( 'shuffle failed' ) );
		$random->expects( $this->once() )->method( 'close' );

		$tallier = $this->newElectionTallier( [ 14 => [] ], $random );
		$tallier->comments = [ 'first', 'second' ];

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'shuffle failed' );
		$tallier->getJSONResult();
	}

	/**
	 * @dataProvider provideOneFieldToShuffle
	 */
	public function testGetJSONResultWithOneFieldToShuffle( array $result, array $comments, array $expected ): void {
		$random = $this->createMock( Random::class );
		$random->expects( $this->once() )->method( 'open' )->willReturn( Status::newGood() );
		$random->expects( $this->once() )->method( 'shuffle' )
			->willReturnCallback( static function ( array $items ): array {
				return array_reverse( $items );
			} );
		$random->expects( $this->once() )->method( 'close' );

		$tallier = $this->newElectionTallier( [ 14 => $result ], $random );
		$tallier->comments = $comments;

		$this->assertSame( $expected, $tallier->getJSONResult() );
	}

	public static function provideOneFieldToShuffle(): array {
		$rankedVotes = [
			'15_16' => [ 'count' => 1, 'rank' => [ 1 => 15, 2 => 16 ] ],
			'16_15' => [ 'count' => 1, 'rank' => [ 1 => 16, 2 => 15 ] ],
		];
		return [
			'comments only' => [
				[ 'otherResult' => 1 ],
				[ 'first', 'second' ],
				[ 'type' => 'droop-quota', 'results' => [ 14 => [ 'otherResult' => 1 ] ],
					'comments' => [ 'second', 'first' ] ],
			],
			'rankings only' => [
				[ 'rankedVotes' => $rankedVotes ],
				[],
				[ 'type' => 'droop-quota', 'results' => [
					14 => [ 'rankedVotes' => array_reverse( $rankedVotes, true ) ],
				] ],
			],
		];
	}

	private function newElectionTallier( array $results, Random $random ): ElectionTallier {
		$context = $this->createMock( Context::class );
		$context->method( 'getRandom' )->willReturn( $random );

		$questions = [];
		$talliers = [];
		foreach ( $results as $id => $result ) {
			$question = $this->createMock( Question::class );
			$question->method( 'getId' )->willReturn( $id );
			$questions[] = $question;
			$questionTallier = $this->createMock( Tallier::class );
			$questionTallier->method( 'getJSONResult' )->willReturn( $result );
			$talliers[$id] = $questionTallier;
		}

		$election = $this->createMock( Election::class );
		$election->method( 'getQuestions' )->willReturn( $questions );
		$election->method( 'getTallyType' )->willReturn( 'droop-quota' );

		$tallier = new ElectionTallier( $context, $election );
		$tallier->talliers = $talliers;

		return $tallier;
	}
}
