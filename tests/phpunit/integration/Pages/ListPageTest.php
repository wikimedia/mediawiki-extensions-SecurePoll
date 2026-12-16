<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Test\Integration\Pages;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Entities\Election;
use MediaWiki\Extension\SecurePoll\Exceptions\InvalidDataException;
use MediaWiki\Extension\SecurePoll\Pages\ActionPage;
use MediaWiki\Extension\SecurePoll\Pages\TallyListPage;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * @group Database
 * @covers \MediaWiki\Extension\SecurePoll\Pages\ListPage
 * @covers \MediaWiki\Extension\SecurePoll\Pages\ListPager
 * @covers \MediaWiki\Extension\SecurePoll\Pages\ActionPage
 */
class ListPageTest extends SpecialPageTestBase {
	private Context $context;

	protected function setUp(): void {
		parent::setUp();

		$this->setGroupPermissions( [
			'sysop' => [
				'securepoll-create-poll' => true,
				'securepoll-edit-poll' => true,
			],
		] );

		$this->context = new Context();
	}

	private function createElection(): Election {
		$now = wfTimestamp();
		$tomorrow = wfTimestamp( TimestampFormat::ISO_8601, $now + 86400 );
		$threeDaysLater = wfTimestamp( TimestampFormat::ISO_8601, $now + 3 * 86400 );
		$params = [
			'wpelection_title' => 'Test Election',
			'wpquestions' => [
				[ 'text' => [ 'Question 1' ], 'options' => [ [ 'text' => 'Option 1' ] ] ]
			],
			'wpelection_startdate' => $tomorrow,
			'wpelection_enddate' => $threeDaysLater,
			// Approval vote
			'wpelection_type' => 'approval+plurality',
			'wpelection_crypt' => 'none',
			'wpreturn-url' => '',
		];

		$request = new FauxRequest( $params, true );
		$request->setVal( 'wpproperty_admins', $this->getTestSysop()->getUser()->getName() );
		[ $html ] = $this->executeSpecialPage(
			'create', $request, null, $this->getTestSysop()->getAuthority()
		);

		$election = $this->context->getElectionByTitle( $params['wpelection_title'] );
		$questions = $election->getQuestions();

		$this->assertStringContainsString( '(securepoll-create-created-text)', $html );
		$this->assertSame( $params['wpelection_title'], $election->title );
		$this->assertCount( 1, $questions );
		$this->assertTrue( $election->isAdmin( $this->getTestSysop()->getUser() ) );

		return $election;
	}

	/**
	 * Put a vote in the database
	 */
	private function vote( Election $election, ?UserIdentity $voter = null, bool $current = true, bool $struck = false ): int {
		$voter ??= $this->getTestSysop()->getUserIdentity();
		$voterId = $this->newSelectQueryBuilder()
			->select( 'voter_id' )
			->from( 'securepoll_voters' )
			->where( [ 'voter_name' => $voter->getName() ] )
			->caller( __METHOD__ )
			->fetchField();
		if ( $voterId === false ) {
			$this->getDb()->newInsertQueryBuilder()
				->insertInto( 'securepoll_voters' )
				->row( [
					'voter_election' => $election->getId(),
					'voter_name' => $voter->getName(),
					'voter_type' => 'local',
					'voter_domain' => 'localhost:8080',
					'voter_url' => 'http://localhost:8080/wiki/User' . $voter->getName(),
					// blank since this is complicated to generate and not needed for these tests
					'voter_properties' => '',
				] )
				->caller( __METHOD__ )->execute();
			$voterId = $this->getDb()->insertId();
		}
		$dbw = $this->getDb();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'securepoll_votes' )
			->row( [
				'vote_election' => $election->getId(),
				'vote_voter' => $voterId,
				'vote_voter_name' => $voter->getName(),
				'vote_voter_domain' => '',
				'vote_struck' => $struck ? 1 : 0,
				// blank since this is complicated to generate and not needed for these tests
				'vote_record' => '',
				// AC120001 is hex for 172.18.0.1
				'vote_ip' => 'AC120001',
				'vote_xff' => '',
				'vote_ua' => '',
				'vote_timestamp' => $dbw->timestamp(),
				'vote_current' => $current ? 1 : 0,
				'vote_token_match' => 1,
				'vote_cookie_dup' => 0,
			] )
			->caller( __METHOD__ )->execute();
		return $dbw->insertId();
	}

	/**
	 * Clear any existing Special:SecurePollLog entries for this election
	 */
	private function clearSecurePollLogs( Election $election ) {
		$this->getDb()->newDeleteQueryBuilder()
			->deleteFrom( 'securepoll_log' )
			->where( '1=1' )
			->caller( __METHOD__ )
			->execute();
		$log = $this->getDb()->newSelectQueryBuilder()
			->select( '*' )
			->from( 'securepoll_log' )
			->where( [
				'spl_election_id' => $election->getId(),
			] )
			->caller( __METHOD__ )->fetchResultSet();
		$this->assertSame( 0, $log->numRows(), 'securepoll_log table is empty' );
	}

	protected function newSpecialPage() {
		return $this->getServiceContainer()
			->getSpecialPageFactory()
			->getPage( 'SecurePoll' );
	}

	public static function provideVisitingListPageIsLogged() {
		return [
			'logging turned off, not logged in' => [
				'logConfigVarTurnedOn' => false,
				'isLoggedInAsAdmin' => false,
				'piiOnListPageExpected' => false,
				'logEntryExpected' => false,
			],
			'logging turned off, logged in, election admin for this election, non-scrutineer' => [
				'logConfigVarTurnedOn' => false,
				'isLoggedInAsAdmin' => true,
				'piiOnListPageExpected' => false,
				'logEntryExpected' => false,
			],
			'logging turned off, logged in, election admin for this election, scrutineer' => [
				'logConfigVarTurnedOn' => false,
				'isLoggedInAsAdmin' => true,
				'piiOnListPageExpected' => true,
				'logEntryExpected' => false,
			],
			'logging turned on, not logged in' => [
				'logConfigVarTurnedOn' => true,
				'isLoggedInAsAdmin' => false,
				'piiOnListPageExpected' => false,
				'logEntryExpected' => false,
			],
			'logging turned on, logged in, election admin for this election, non-scrutineer' => [
				'logConfigVarTurnedOn' => true,
				'isLoggedInAsAdmin' => true,
				'piiOnListPageExpected' => false,
				'logEntryExpected' => false,
			],
			'logging turned on, logged in, election admin for this election, scrutineer' => [
				'logConfigVarTurnedOn' => true,
				'isLoggedInAsAdmin' => true,
				'piiOnListPageExpected' => true,
				'logEntryExpected' => true,
			],
		];
	}

	/**
	 * @dataProvider provideVisitingListPageIsLogged
	 */
	public function testVisitingListPageIsLogged( $logConfigVarTurnedOn, $isLoggedInAsAdmin, $piiOnListPageExpected, $logEntryExpected ) {
		$election = $this->createElection();

		// Set time to after the election has started
		$twoDaysLater = wfTimestamp( TimestampFormat::ISO_8601, wfTimestamp() + 2 * 86400 );
		ConvertibleTimestamp::setFakeTime( $twoDaysLater );

		$this->vote( $election );

		// Set time to after the election ends
		$fourDaysLater = wfTimestamp( TimestampFormat::ISO_8601, wfTimestamp() + 4 * 86400 );
		ConvertibleTimestamp::setFakeTime( $fourDaysLater );

		$this->clearSecurePollLogs( $election );

		$this->setMwGlobals( 'wgSecurePollUseLogging', $logConfigVarTurnedOn );

		// set scrutineer user right
		$this->setGroupPermissions( 'sysop', 'securepoll-view-voter-pii', $piiOnListPageExpected );

		// Log in as admin using RequestContext. Passing an admin user to executeSpecialPage() is
		// not sufficient.
		if ( $isLoggedInAsAdmin ) {
			RequestContext::getMain()->setUser( $this->getTestSysop()->getUser() );
		}
		// This line must be after RequestContext::getMain()->setUser(). I guess setUser() wipes
		// the user language.
		RequestContext::getMain()->setLanguage( 'qqx' );

		// visit list page
		$webRequest = new WebRequest();
		$authority = $isLoggedInAsAdmin ? $this->getTestSysop()->getAuthority() : null;
		[ $html ] = $this->executeSpecialPage(
			'list/' . $election->getId(), $webRequest, null, $authority
		);
		$this->assertStringContainsString( 'securepoll-voter-name-local', $html,
			'list page contains voters' );
		if ( $piiOnListPageExpected ) {
			$this->assertStringContainsString( 'securepoll-header-ip', $html,
				'list page contains PII' );
		} else {
			$this->assertStringNotContainsString( 'securepoll-header-ip', $html,
				'list page did not contain PII' );
		}

		// check for a Special:SecurePollLog entry
		$this->runJobs( [ 'minJobs' => 0 ], [ 'type' => 'securePollLogAdminAction' ] );
		$log = $this->getDb()->newSelectQueryBuilder()
			->select( '*' )
			->from( 'securepoll_log' )
			->where( [
				'spl_election_id' => $election->getId(),
			] )
			->caller( __METHOD__ )->fetchResultSet();
		if ( $logEntryExpected ) {
			$this->assertSame( 1, $log->numRows(), 'log entry created' );
			$this->assertSame( ActionPage::LOG_TYPE_VIEWVOTES, (int)$log->current()->spl_type,
				'log entry is the correct type' );
		} else {
			$this->assertSame( 0, $log->numRows(), 'no log entry created' );
		}
	}

	public function testStrikeColumnIsSortableForAdmins() {
		$election = $this->createElection();

		// Set time to after the election has started
		$twoDaysLater = wfTimestamp( TimestampFormat::ISO_8601, wfTimestamp() + 2 * 86400 );
		ConvertibleTimestamp::setFakeTime( $twoDaysLater );

		$this->vote( $election );

		// Set time to after the election ends
		$fourDaysLater = wfTimestamp( TimestampFormat::ISO_8601, wfTimestamp() + 4 * 86400 );
		ConvertibleTimestamp::setFakeTime( $fourDaysLater );

		// Visit list page sorted by 'strike' column
		$request = new FauxRequest( [ 'sort' => 'strike' ] );
		RequestContext::getMain()->setUser( $this->getTestSysop()->getUser() );
		RequestContext::getMain()->setLanguage( 'qqx' );

		[ $html ] = $this->executeSpecialPage(
			'list/' . $election->getId(), $request, null,
			$this->getTestSysop()->getAuthority()
		);

		// The page should render without errors and contain the strike header
		$this->assertStringContainsString( 'securepoll-header-strike', $html );
		// The page should still show voter data
		$this->assertStringContainsString( 'securepoll-voter-name-local', $html );
	}

	/**
	 * @dataProvider provideExistingTallyResult
	 */
	public function testStartingTallyRecordsMarker( ?string $existingResult, string $expectedResult ): void {
		$election = $this->createElection();
		$dbw = $this->getDb();
		if ( $existingResult !== null ) {
			$dbw->newInsertQueryBuilder()
				->insertInto( 'securepoll_properties' )
				->row( [
					'pr_entity' => $election->getId(),
					'pr_key' => 'tally-result',
					'pr_value' => $existingResult,
				] )
				->caller( __METHOD__ )
				->execute();
		}

		$caller = __METHOD__;
		$jobs = $this->createMock( JobQueueGroup::class );
		$jobs->expects( $this->once() )->method( 'push' )->willReturnCallback(
			function () use ( $dbw, $election, $expectedResult, $caller ) {
				$this->assertSame( $expectedResult, $dbw->newSelectQueryBuilder()
					->select( 'pr_value' )->from( 'securepoll_properties' )
					->where( [ 'pr_entity' => $election->getId(), 'pr_key' => 'tally-result' ] )
					->caller( $caller )->fetchField() );
				$this->assertTrue( $election->isStrikingBanned( $dbw ) );
				$this->assertSame( $expectedResult !== '[]', $election->isTallied( $dbw ) );
				$this->assertNotFalse( $dbw->newSelectQueryBuilder()
					->select( 'pr_value' )->from( 'securepoll_properties' )
					->where( [ 'pr_entity' => $election->getId(), 'pr_key' => 'tally-job-enqueued' ] )
					->caller( $caller )->fetchField() );
			}
		);
		$services = $this->getServiceContainer();
		$page = new TallyListPage(
			$this->newSpecialPage(),
			$services->getLinkRenderer(),
			$services->getConnectionProvider(),
			$jobs
		);
		$page->election = $election;
		$this->assertTrue( $page->submitForm( [] ) );
	}

	public static function provideExistingTallyResult(): array {
		return [
			'first tally' => [ null, '[]' ],
			'marker already exists' => [ '[]', '[]' ],
			'existing tally' => [ '[{"tallyId":1}]', '[{"tallyId":1}]' ],
		];
	}

	/**
	 * @dataProvider provideStrikeButtons
	 */
	public function testStrikeButtons( string $tallyState, bool $disabled ): void {
		$election = $this->createElection();
		// Include both an unstruck and a struck vote to check each button.
		$strikeId = $this->vote( $election );
		$unstrikeId = $this->vote( $election, null, true, true );
		if ( $tallyState !== 'none' ) {
			if ( $tallyState === 'enqueued' ) {
				$election->markTallyStarted( $this->getDb() );
				$this->getDb()->newInsertQueryBuilder()
					->insertInto( 'securepoll_properties' )
					->row( [
						'pr_entity' => $election->getId(),
						'pr_key' => 'tally-job-enqueued',
						'pr_value' => 'a:1:{}',
					] )
					->caller( __METHOD__ )
					->execute();
			} else {
				$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result' ] );
			}
			if ( $tallyState === 'deleted' ) {
				// The persisted tally-result row must keep the buttons disabled after deletion.
				$election->deleteTallyResult( $this->getDb(), 1 );
			}
		}

		RequestContext::getMain()->setUser( $this->getTestSysop()->getUser() );
		[ $html ] = $this->executeSpecialPage(
			'list/' . $election->getId(), null, null, $this->getTestSysop()->getAuthority()
		);
		$document = DOMUtils::parseHTML( $html );
		// Check the action and disabled state rendered for each vote.
		foreach ( [ $strikeId => 'strike', $unstrikeId => 'unstrike' ] as $id => $action ) {
			$button = DOMCompat::querySelector( $document, '#securepoll-popup-' . $id );
			$this->assertNotNull( $button );
			$this->assertSame( $action, $button->getAttribute( 'data-action' ) );
			$this->assertSame( $disabled, str_contains( $button->getAttribute( 'class' ), 'oo-ui-widget-disabled' ) );
			$buttonElement = DOMCompat::querySelector(
				$document,
				'#securepoll-popup-' . $id . ' .oo-ui-buttonElement-button'
			);
			$this->assertNotNull( $buttonElement );
			$this->assertSame(
				$disabled ? wfMessage( 'securepoll-cannot-strike-with-tallies' )->text() : null,
				$buttonElement->hasAttribute( 'title' ) ? $buttonElement->getAttribute( 'title' ) : null
			);
		}
	}

	public static function provideStrikeButtons() {
		return [
			'no tallies' => [
				'tallyState' => 'none',
				'disabled' => false,
			],
			'tally exists' => [
				'tallyState' => 'exists',
				'disabled' => true,
			],
			'last tally deleted' => [
				'tallyState' => 'deleted',
				'disabled' => true,
			],
			'tally job enqueued' => [
				'tallyState' => 'enqueued',
				'disabled' => true,
			],
		];
	}

	/**
	 * @dataProvider provideStrikeActions
	 */
	public function testStrikeBackendEnforcesTallyState(
		string $action,
		bool $struckBeforeAction,
		bool $struckAfterAction,
		?string $tallyState
	): void {
		$election = $this->createElection();
		$voteId = $this->vote( $election, null, true, $struckBeforeAction );
		if ( $tallyState === 'enqueued' ) {
			$election->markTallyStarted( $this->getDb() );
			$this->getDb()->newInsertQueryBuilder()
				->insertInto( 'securepoll_properties' )
				->row( [
					'pr_entity' => $election->getId(),
					'pr_key' => 'tally-job-enqueued',
					'pr_value' => 'a:1:{}',
				] )
				->caller( __METHOD__ )
				->execute();
		} elseif ( $tallyState !== null ) {
			$election->saveTallyResult( $this->getDb(), [ 'fake' => 'result' ] );
		}
		if ( $tallyState === 'deleted' ) {
			$election->deleteTallyResult( $this->getDb(), 1 );
		}
		RequestContext::getMain()->setUser( $this->getTestSysop()->getUser() );
		$page = $this->newSpecialPage()->getSubpage( 'list' );
		$page->election = $election;

		// Bypass the UI to verify that the backend enforces the tally state.
		$status = $page->strike( $action, $voteId, 'test' );
		if ( $tallyState === null ) {
			$this->assertTrue( $status->isGood() );
		} else {
			$this->assertFalse( $status->isGood() );
			$this->assertSame( 'securepoll-cannot-strike-with-tallies', $status->getMessage()->getKey() );
		}
		$this->assertSame( (int)$struckAfterAction, (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'vote_struck' )->from( 'securepoll_votes' )
			->where( [ 'vote_id' => $voteId ] )->caller( __METHOD__ )->fetchField() );
		$this->assertSame( (int)( $tallyState === null ), (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )->from( 'securepoll_strike' )
			->where( [ 'st_vote' => $voteId ] )->caller( __METHOD__ )->fetchField() );
	}

	public static function provideStrikeActions() {
		return [
			'strike with tally' => [
				'action' => 'strike',
				'struckBeforeAction' => false,
				'struckAfterAction' => false,
				'tallyState' => 'exists',
			],
			'unstrike with tally' => [
				'action' => 'unstrike',
				'struckBeforeAction' => true,
				'struckAfterAction' => true,
				'tallyState' => 'exists',
			],
			'strike after deletion' => [
				'action' => 'strike',
				'struckBeforeAction' => false,
				'struckAfterAction' => false,
				'tallyState' => 'deleted',
			],
			'unstrike after deletion' => [
				'action' => 'unstrike',
				'struckBeforeAction' => true,
				'struckAfterAction' => true,
				'tallyState' => 'deleted',
			],
			'strike with enqueued job' => [
				'action' => 'strike',
				'struckBeforeAction' => false,
				'struckAfterAction' => false,
				'tallyState' => 'enqueued',
			],
			'unstrike with enqueued job' => [
				'action' => 'unstrike',
				'struckBeforeAction' => true,
				'struckAfterAction' => true,
				'tallyState' => 'enqueued',
			],
			'strike before tallying' => [
				'action' => 'strike',
				'struckBeforeAction' => false,
				'struckAfterAction' => true,
				'tallyState' => null,
			],
			'unstrike before tallying' => [
				'action' => 'unstrike',
				'struckBeforeAction' => true,
				'struckAfterAction' => false,
				'tallyState' => null,
			],
		];
	}

	public function testVoteStatsAreAsExpected(): void {
		$election = $this->createElection();

		$this->vote( $election, new UserIdentityValue( 12, 'TestUser' ) );
		$this->vote( $election, new UserIdentityValue( 13, 'TestUser2' ) );
		$this->vote( $election, new UserIdentityValue( 14, 'TestUser3' ), false );
		$this->vote( $election, new UserIdentityValue( 14, 'TestUser3' ) );
		$this->vote( $election, new UserIdentityValue( 15, 'TestUser4' ), true, true );

		[ $html ] = $this->executeSpecialPage(
			'list/' . $election->getId(),
			null,
			null,
			$this->getTestSysop()->getAuthority()
		);

		// The page should render with the vote stats
		$specialPageDocument = DOMUtils::parseHTML( $html );
		$element = DOMCompat::querySelector( $specialPageDocument, '#mw-poll-stats' );
		$this->assertNotNull( $element );

		$voteStatsHtml = DOMCompat::getInnerHTML( $element );

		// 5 total votes, 1 not current, 1 struck
		$this->assertStringContainsString( '(securepoll-vote-stats: 5, 1, 1)', $voteStatsHtml );

		// Three voters have made non-struck current votes
		$this->assertStringContainsString( '(securepoll-voter-stats: 3)', $voteStatsHtml );
	}

	public function testVisitingListPageWhenElectionHasJumpUrlSet() {
		$election = $this->createElection();

		// Make our test election a "redirect poll" by setting a jump URL and ID.
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'securepoll_properties' )
			->rows( [
				[
					'pr_entity' => $election->getId(), 'pr_key' => 'jump-url',
					'pr_value' => '//example.com/wiki/Special:SecurePoll',
				],
				[ 'pr_entity' => $election->getId(), 'pr_key' => 'jump-id', 'pr_value' => 123 ],
			] )
			->caller( __METHOD__ )
			->execute();

		[ $html ] = $this->executeSpecialPage(
			'list/' . $election->getId(), null, null, $this->getTestSysop()->getAuthority()
		);

		$this->assertStringContainsString( '(securepoll-list-redirect', $html );
		$this->assertStringContainsString( '//example.com/wiki/Special:SecurePoll/list/123', $html );
		$this->assertStringContainsString( '(securepoll-edit-redirect-otherwiki)', $html );
	}

	public function testVisitingListPageWhenElectionHasJumpUrlSetButMissingJumpId() {
		$election = $this->createElection();

		// Make our test election a "redirect poll" by setting a jump URL and ID.
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'securepoll_properties' )
			->row( [
				'pr_entity' => $election->getId(), 'pr_key' => 'jump-url',
				'pr_value' => '//example.com/wiki/Special:SecurePoll',
			] )
			->caller( __METHOD__ )
			->execute();

		$this->expectException( InvalidDataException::class );
		$this->expectExceptionMessage( 'Configuration error: no jump-id' );
		$this->executeSpecialPage(
			'list/' . $election->getId(), null, null, $this->getTestSysop()->getAuthority()
		);
	}
}
