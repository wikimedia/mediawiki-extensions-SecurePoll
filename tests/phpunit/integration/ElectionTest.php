<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Test\Unit;

use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Entities\Election;
use MediaWiki\Extension\SecurePoll\Exceptions\InvalidDataException;
use MediaWiki\Extension\SecurePoll\User\Voter;
use MediaWiki\User\User;
use MediaWiki\Utils\MWTimestamp;
use MediaWikiIntegrationTestCase;
use Wikimedia\IPUtils;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * @group Database
 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election
 */
class ElectionTest extends MediaWikiIntegrationTestCase {
	private Context $context;

	private User $testAdmin;

	private User $testUser;

	protected function setUp(): void {
		$this->context = Context::newFromXmlFile( dirname( __DIR__ ) . '/data/election-tests.xml' );
		$this->testAdmin = $this->getTestSysop()->getUser();
		$this->testUser = $this->getTestUser()->getUser();

		$this->setGroupPermissions( [
			'sysop' => [
				'securepoll-create-poll' => true,
				'securepoll-edit-poll' => true,
			],
		] );
	}

	/**
	 * Creates and inserts an election into the database.
	 *
	 * @param array $options Configuration options for the election (optional):
	 *   - title: The title of the election
	 *   - ballot: The ballot type to use (e.g. approval)
	 *   - tally: The tally method to use (e.g. plurality)
	 *   - startDate: The start date in MediaWiki timestamp format (e.g. 20250624000000)
	 *   - endDate: The end date in MediaWiki timestamp format (e.g. 20250630000000)
	 * @return Election The created election entity
	 */
	private function createElection( array $options = [] ): Election {
		$context = new Context();
		$dbw = $this->getDb();

		$dbw->newInsertQueryBuilder()
			->insertInto( 'securepoll_entity' )
			->row( [ 'en_type' => 'election' ] )
			->caller( __METHOD__ )
			->execute();
		$electionId = $dbw->insertId();

		$now = MWTimestamp::now( TimestampFormat::MW );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'securepoll_elections' )
			->row( [
				'el_entity' => $electionId,
				'el_title' => $options['title'] ?? 'Test Election',
				'el_owner' => $this->testAdmin->getId(),
				'el_ballot' => $options['ballot'] ?? 'stv',
				'el_tally' => $options['tally'] ?? 'droop-quota',
				'el_primary_lang' => 'en',
				'el_start_date' => $dbw->timestamp( $options['startDate'] ?? $now ),
				'el_end_date' => $dbw->timestamp( $options['endDate'] ?? $now ),
				'el_auth_type' => 'local',
			] )
			->caller( __METHOD__ )
			->execute();

		$dbw->newInsertQueryBuilder()
			->insertInto( 'securepoll_properties' )
			->row( [
				'pr_entity' => $electionId,
				'pr_key' => 'admins',
				'pr_value' => $this->testAdmin->getName(),
			] )
			->caller( __METHOD__ )
			->execute();

		return $context->getElection( $electionId );
	}

	/**
	 * Inserts a new voter into the database.
	 */
	private function createVoter( int $electionId ): Voter {
		$context = new Context();

		return Voter::createVoter( $context, [
			'electionId' => $electionId,
			'name' => 'Voter',
			'type' => 'local',
			'domain' => 'test.example.org',
			'url' => 'http://test.example.org/wiki/User:Voter',
			'properties' => [],
		] );
	}

	/**
	 * Create an election object in which external db lookup methods are mocked
	 * to return pre-configured data.
	 */
	private function createMockElection(
		array $properties,
		string $lookupMethod,
		array $expectedLookupArgs,
		bool $lookupResult
	): Election {
		$election = $this->getMockBuilder( Election::class )
			->setConstructorArgs( [
				new Context(),
				[
					'id' => 999,
					'title' => 'Test Election',
					'ballot' => 'stv',
					'tally' => 'droop-quota',
					'primaryLang' => 'en',
					'startDate' => '',
					'endDate' => '',
					'auth' => 'local',
				],
			] )
			->onlyMethods( [ $lookupMethod ] )
			->getMock();
		$election->properties = $properties;
		$election->expects( $this->once() )
			->method( $lookupMethod )
			->with( ...$expectedLookupArgs )
			->willReturn( $lookupResult );

		return $election;
	}

	/**
	 * Inserts a vote into the database (only works with DB elections).
	 */
	private function addVote( int $electionId, int $voterId, bool $current, bool $struck ): int {
		$context = new Context();

		$dbw = $this->getDb();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'securepoll_votes' )
			->row( [
				'vote_election' => $electionId,
				'vote_voter' => $voterId,
				'vote_voter_name' => "TestVoter{$voterId}",
				'vote_voter_domain' => 'test.example.org',
				'vote_record' => 'test_vote_record',
				'vote_ip' => IPUtils::toHex( '127.0.0.1' ),
				'vote_xff' => '',
				'vote_ua' => 'TestUserAgent',
				'vote_timestamp' => $dbw->timestamp( MWTimestamp::now( TimestampFormat::MW ) ),
				'vote_current' => $current ? 1 : 0,
				'vote_token_match' => 1,
				'vote_struck' => $struck ? 1 : 0,
				'vote_cookie_dup' => 0,
			] )
			->caller( __METHOD__ )
			->execute();
		return $dbw->insertId();
	}

	public function testAllowCrossWikiPartiallyBlockedVoters(): void {
		$election = $this->context->getElection( 100 );
		$params = [
			'properties' => [
				'groups' => [],
				'blocked' => false,
				'isSitewideBlocked' => false,
				'central-block-count' => 1,
				'central-sitewide-block-count' => 0,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testDisallowCrossWikiPartiallyBlockedVoters(): void {
		$election = $this->context->getElection( 101 );
		$params = [
			'properties' => [
				'groups' => [],
				'blocked' => false,
				'isSitewideBlocked' => false,
				'central-block-count' => 1,
				'central-sitewide-block-count' => 0,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-blocked-centrally', $isQualified );
	}

	public function testWithDefaults(): void {
		$election = $this->context->getElection( 102 );
		$params = [
			'properties' => [
				'groups' => [],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testExcludeList(): void {
		$election = $this->context->getElection( 103 );
		$params = [
			'properties' => [
				'groups' => [],
				'lists' => [ 'TestUser' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-in-exclude-list', $isQualified );
	}

	public function testIncludeList(): void {
		// This election has a min edit requirement of 100 that gets bypassed
		// by using the include list.
		$election = $this->context->getElection( 104 );
		$params = [
			'properties' => [
				'groups' => [],
				'lists' => [ 'TestUser' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testAllowAboveEditCount(): void {
		$election = $this->context->getElection( 105 );
		$params = [
			'properties' => [
				'groups' => [],
				'edit-count' => 100,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testDisallowBelowEditCount(): void {
		$election = $this->context->getElection( 105 );
		$params = [
			'properties' => [
				'groups' => [],
				'edit-count' => 99,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-too-few-edits', $isQualified );
	}

	public function testAllowBeforeMaxRegistration(): void {
		$election = $this->context->getElection( 106 );
		$params = [
			'properties' => [
				'groups' => [],
				'registration' => 1737414000,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testDisallowAfterMaxRegistration(): void {
		$election = $this->context->getElection( 106 );
		$params = [
			'properties' => [
				'groups' => [],
				'registration' => 1737415000,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-too-new', $isQualified );
	}

	public function testDisallowSitewideBlock(): void {
		$election = $this->context->getElection( 107 );
		$params = [
			'properties' => [
				'groups' => [],
				'blocked' => true,
				'isSitewideBlocked' => true,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-blocked', $isQualified );
	}

	public function testDisallowPartialBlock(): void {
		$election = $this->context->getElection( 108 );
		$params = [
			'properties' => [
				'groups' => [],
				'blocked' => true,
				'isSitewideBlocked' => false,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-blocked-partial', $isQualified );
	}

	public function testDisallowBots(): void {
		$election = $this->context->getElection( 109 );
		$params = [
			'properties' => [
				'groups' => [],
				'bot' => true,
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-bot', $isQualified );
	}

	public function testAllowIfInGroup(): void {
		$election = $this->context->getElection( 110 );
		$params = [
			'properties' => [
				'groups' => [ 'TestGroup' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testDisallowIfNotInGroup(): void {
		$election = $this->context->getElection( 110 );
		$params = [
			'properties' => [
				'groups' => [],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-not-in-group', $isQualified );
	}

	public function testAllowIfInEligibilityList(): void {
		$election = $this->context->getElection( 111 );
		$params = [
			'properties' => [
				'groups' => [],
				'lists' => [ 'TestUser' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testDisallowIfNotInEligibilityList(): void {
		$election = $this->context->getElection( 111 );
		$params = [
			'properties' => [
				'groups' => [],
				'lists' => [ 'TestUser2' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-not-in-list', $isQualified );
	}

	public function testAllowIfInCentralEligibilityList(): void {
		$election = $this->context->getElection( 112 );
		$params = [
			'properties' => [
				'groups' => [],
				'central-lists' => [ 'TestUser' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusOK( $isQualified );
	}

	public function testDisallowIfNotInCentralEligibilityList(): void {
		$election = $this->context->getElection( 112 );
		$params = [
			'properties' => [
				'groups' => [],
				'central-lists' => [ 'TestUser2' ],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-not-in-list', $isQualified );
	}

	/**
	 * Test for eligibility requirements that involve db lookup.
	 * @dataProvider provideLookupBasedEligibilityRequirements
	 */
	public function testLookupBasedEligibilityRequirements(
		array $electionProperties,
		string $lookupMethod,
		array $expectedLookupArgs,
		bool $lookupResult,
		?string $expectedStatusMessage
	): void {
		$election = $this->createMockElection(
			$electionProperties,
			$lookupMethod,
			$expectedLookupArgs,
			$lookupResult
		);
		$params = [
			'properties' => [
				'groups' => [],
				'id' => 123,
				'wiki' => 'enwiki',
			],
		];

		$isQualified = $election->getQualifiedStatus( $params );

		if ( $expectedStatusMessage === null ) {
			$this->assertStatusOK( $isQualified );
		} else {
			$this->assertStatusNotOK( $isQualified );
			$this->assertStatusMessage( $expectedStatusMessage, $isQualified );
		}
	}

	public static function provideLookupBasedEligibilityRequirements(): iterable {
		yield 'edits-before allows voter when lookup meets requirement' => [
			[
				'edits-before' => '1',
				'edits-before-count' => '10',
				'edits-before-date' => '20250101000000',
			],
			'hasEditsBeforeDate',
			[ 123, 'enwiki', 10, '20250101000000' ],
			true,
			null,
		];

		yield 'edits-before rejects voter when lookup misses requirement' => [
			[
				'edits-before' => '1',
				'edits-before-count' => '10',
				'edits-before-date' => '20250101000000',
			],
			'hasEditsBeforeDate',
			[ 123, 'enwiki', 10, '20250101000000' ],
			false,
			'securepoll-too-few-edits-before-date',
		];

		yield 'edits-between allows voter when lookup meets requirement' => [
			[
				'edits-between' => '1',
				'edits-between-count' => '10',
				'edits-between-startdate' => '20250101000000',
				'edits-between-enddate' => '20250201000000',
			],
			'hasEditsBetweenDates',
			[ 123, 'enwiki', 10, '20250101000000', '20250201000000' ],
			true,
			null,
		];

		yield 'edits-between rejects voter when lookup misses requirement' => [
			[
				'edits-between' => '1',
				'edits-between-count' => '10',
				'edits-between-startdate' => '20250101000000',
				'edits-between-enddate' => '20250201000000',
			],
			'hasEditsBetweenDates',
			[ 123, 'enwiki', 10, '20250101000000', '20250201000000' ],
			false,
			'securepoll-too-few-edits-between-dates',
		];
	}

	public function testCustomErrorMessage(): void {
		$election = $this->context->getElection( 113 );
		$params = [
			'properties' => [
				'groups' => [],
			],
		];
		$isQualified = $election->getQualifiedStatus( $params );
		$this->assertStatusNotOK( $isQualified );
		$this->assertStatusMessage( 'securepoll-not-in-list', $isQualified );

		$customError = $election->getCustomUnqualifiedError();
		$this->assertEquals( 'This is a custom message.', $customError );
	}

	/**
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isStarted
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isFinished
	 */
	public function testIsStartedAndNotFinished(): void {
		$election = $this->context->getElection( 100 );

		$yesterday = MWTimestamp::getInstance( strtotime( '-1 day' ) )->getTimestamp( TimestampFormat::MW );
		$tomorrow = MWTimestamp::getInstance( strtotime( '+1 day' ) )->getTimestamp( TimestampFormat::MW );

		$election->startDate = $yesterday;
		$election->endDate = $tomorrow;

		$this->assertTrue( $election->isStarted() );
		$this->assertFalse( $election->isFinished() );
	}

	/**
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isStarted
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isFinished
	 */
	public function testIsStartedAndFinished(): void {
		$election = $this->context->getElection( 100 );

		$yesterday = MWTimestamp::getInstance( strtotime( '-1 day' ) )->getTimestamp( TimestampFormat::MW );
		$dayBeforeYesterday = MWTimestamp::getInstance( strtotime( '-2 day' ) )->getTimestamp( TimestampFormat::MW );

		$election->startDate = $dayBeforeYesterday;
		$election->endDate = $yesterday;

		$this->assertTrue( $election->isStarted() );
		$this->assertTrue( $election->isFinished() );
	}

	/**
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isStarted
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isFinished
	 */
	public function testIsNotStartedAndNotFinished(): void {
		$election = $this->context->getElection( 100 );

		$tomorrow = MWTimestamp::getInstance( strtotime( '+1 day' ) )->getTimestamp( TimestampFormat::MW );
		$dayAfterTomorrow = MWTimestamp::getInstance( strtotime( '+2 days' ) )->getTimestamp( TimestampFormat::MW );

		$election->startDate = $tomorrow;
		$election->endDate = $dayAfterTomorrow;

		$this->assertFalse( $election->isStarted() );
		$this->assertFalse( $election->isFinished() );
	}

	/**
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::getVotesCount
	 */
	public function testGetVotesCount(): void {
		$election = $this->createElection();
		$electionId = $election->getId();

		// Add 2 non-current votes (should not be counted).
		$this->addVote( $electionId, 1, false, false );
		$this->addVote( $electionId, 2, false, false );

		// Add 2 current, non-struck votes (should be counted).
		$this->addVote( $electionId, 1, true, false );
		$this->addVote( $electionId, 2, true, false );

		// Add 1 struck vote (should not be counted).
		$this->addVote( $electionId, 3, true, true );

		// Test that getVotesCount only returns valid votes.
		$count = $election->getVotesCount();
		$this->assertEquals( 2, $count );
	}

	/**
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::isAdmin
	 */
	public function testIsAdmin(): void {
		$election = $this->createElection();

		$this->assertTrue( $election->isAdmin( $this->testAdmin ) );
		$this->assertFalse( $election->isAdmin( $this->testUser ) );
	}

	/**
	 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election::hasVoted
	 */
	public function testHasVoted(): void {
		$election = $this->createElection();
		$electionId = $election->getId();

		$voter1 = $this->createVoter( $electionId );
		$voter2 = $this->createVoter( $electionId );

		$this->addVote( $electionId, 1, true, false );

		$this->assertTrue( $election->hasVoted( $voter1 ) );
		$this->assertFalse( $election->hasVoted( $voter2 ) );
	}

	public function testIsTalliedForNoTally() {
		$election = $this->createElection();

		$this->assertFalse( $election->isTallied( $this->getDb() ) );
		$this->assertFalse( $election->getTallyFromDb( $this->getDb(), 1 ) );
		$this->assertArrayEquals( [], $election->getTalliesFromDb( $this->getDb() ) );
	}

	/**
	 * @dataProvider provideIsStrikingBanned
	 */
	public function testIsStrikingBanned(
		?string $property,
		string $value,
		bool $expected
	): void {
		$election = $this->createElection();
		$otherElection = $this->createElection( [ 'title' => 'Other Election' ] );
		$otherElection->saveTallyResult( $this->getDb(), [ 'fake' => 'result' ] );

		if ( $property !== null ) {
			$this->getDb()->newInsertQueryBuilder()
				->insertInto( 'securepoll_properties' )
				->row( [
					'pr_entity' => $election->getId(),
					'pr_key' => $property,
					'pr_value' => $value,
				] )
				->caller( __METHOD__ )
				->execute();
		}

		$this->assertSame( $expected, $election->isStrikingBanned( $this->getDb() ) );
		$this->assertTrue( $otherElection->isStrikingBanned( $this->getDb() ) );
	}

	public static function provideIsStrikingBanned() {
		return [
			'never tallied before' => [
				'property' => null,
				'value' => '',
				'expected' => false,
			],
			'one tally' => [
				'property' => 'tally-result',
				'value' => '[{"tallyId":1}]',
				'expected' => true,
			],
			'all tallies were deleted' => [
				'property' => 'tally-result',
				'value' => '[]',
				'expected' => true,
			],
			'tally job is enqueued' => [
				'property' => 'tally-job-enqueued',
				'value' => 'a:1:{}',
				'expected' => false,
			],
		];
	}

	/**
	 * saveTallyResult() must refuse to store a result it cannot JSON-encode
	 * (e.g. one containing invalid UTF-8) rather than silently writing a value
	 * that the DB coerces to "0" and reads back as "no tally" (T427104).
	 */
	public function testSaveTallyResultRejectsUnencodableResult() {
		$election = $this->createElection();

		$this->expectException( InvalidDataException::class );
		// "\xB1" is an invalid UTF-8 byte, so json_encode() returns false on it.
		$election->saveTallyResult( $this->getDb(), [ 'blt' => "\xB1" ] );
	}

	public function testIsTalliedForOneTally() {
		ConvertibleTimestamp::setFakeTime( '20240506070809' );

		$election = $this->createElection();
		$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result' ] );

		$this->assertArrayEquals(
			[ [ 'tallyId' => 1, 'resultTime' => '20240506070809', 'result' => [ 'fake' => 'result' ] ] ],
			$election->getTalliesFromDb( $this->getDb() ),
			false,
			true
		);
		$this->assertTrue( $election->isTallied( $this->getDb() ) );
	}

	public function testIsTalliedAfterMultipleInsertionsAndDeletions() {
		$election = $this->createElection();

		ConvertibleTimestamp::setFakeTime( '20240506070809' );
		$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result 1' ] );
		ConvertibleTimestamp::setFakeTime( '20240506070810' );
		$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result 2' ] );
		ConvertibleTimestamp::setFakeTime( '20240506070811' );
		$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result 3' ] );
		$election->deleteTallyResult( $this->getDb(), 2 );

		$this->assertArrayEquals(
			[
				[ 'tallyId' => 1, 'resultTime' => '20240506070809', 'result' => [ 'fake' => 'result 1' ] ],
				[ 'tallyId' => 3, 'resultTime' => '20240506070811', 'result' => [ 'fake' => 'result 3' ] ],
			],
			$election->getTalliesFromDb( $this->getDb() ),
			false,
			true
		);
		$this->assertTrue( $election->isTallied( $this->getDb() ) );
		$this->assertFalse( $election->getTallyFromDb( $this->getDb(), 123 ) );
		$this->assertSame(
			[ 'tallyId' => 1, 'resultTime' => '20240506070809', 'result' => [ 'fake' => 'result 1' ] ],
			$election->getTallyFromDb( $this->getDb(), 1 )
		);
	}

	public function testIsTalliedAfterAllTalliesDeleted() {
		$election = $this->createElection();

		$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result 1' ] );
		$election->deleteTallyResult( $this->getDb(), 1 );

		$this->assertSame( [], $election->getTalliesFromDb( $this->getDb() ) );
		$this->assertFalse( $election->isTallied( $this->getDb() ) );
	}

	public function testDumpVotesToCallback(): void {
		$election = $this->createElection();
		$electionId = $election->getId();

		// Add 2 non-current votes (should not be counted).
		$this->addVote( $electionId, 1, false, false );
		$this->addVote( $electionId, 2, false, false );

		// Add 2 current, non-struck votes (should be counted).
		$firstVoteId = $this->addVote( $electionId, 1, true, false );
		$secondVoteId = $this->addVote( $electionId, 2, true, false );

		// Add 1 struck vote (should not be counted).
		$this->addVote( $electionId, 3, true, true );

		$seenVoteRows = [];
		$election->dumpVotesToCallback( function ( $actualElection, $vote ) use ( &$seenVoteRows, $election ) {
			$this->assertSame( $actualElection, $election );
			$seenVoteRows[] = $vote;
		} );

		$this->assertArrayEquals(
			[
				$this->getDb()->newSelectQueryBuilder()
					->select( '*' )
					->from( 'securepoll_votes' )
					->where( [ 'vote_id' => $firstVoteId ] )
					->caller( __METHOD__ )
					->fetchRow(),
				$this->getDb()->newSelectQueryBuilder()
					->select( '*' )
					->from( 'securepoll_votes' )
					->where( [ 'vote_id' => $secondVoteId ] )
					->caller( __METHOD__ )
					->fetchRow(),
			],
			$seenVoteRows
		);
	}
}
