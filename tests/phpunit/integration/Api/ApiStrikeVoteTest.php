<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Test\Integration\Api;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Entities\Election;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Tests\Specials\SpecialPageExecutor;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * @group Database
 * @covers \MediaWiki\Extension\SecurePoll\Api\ApiStrikeVote
 * @covers \MediaWiki\Extension\SecurePoll\Pages\ListPage
 */
class ApiStrikeVoteTest extends ApiTestCase {

	private function createElection(): Election {
		$this->setGroupPermissions( 'sysop', 'securepoll-create-poll', true );
		$this->setGroupPermissions( 'sysop', 'securepoll-edit-poll', true );

		$title = 'Strike test election';
		$now = wfTimestamp();
		$request = new FauxRequest( [
			'wpelection_title' => $title,
			'wpquestions' => [
				[ 'text' => [ 'Question 1' ], 'options' => [ [ 'text' => 'Option 1' ] ] ]
			],
			'wpelection_startdate' => wfTimestamp( TimestampFormat::ISO_8601, $now + 86400 ),
			'wpelection_enddate' => wfTimestamp( TimestampFormat::ISO_8601, $now + 3 * 86400 ),
			'wpelection_type' => 'approval+plurality',
			'wpelection_crypt' => 'none',
			'wpreturn-url' => '',
		], true );
		$request->setVal( 'wpproperty_admins', $this->getTestSysop()->getUser()->getName() );

		( new SpecialPageExecutor() )->executeSpecialPage(
			$this->getServiceContainer()->getSpecialPageFactory()->getPage( 'SecurePoll' ),
			'create',
			$request,
			'en',
			$this->getTestSysop()->getAuthority()
		);

		$election = ( new Context() )->getElectionByTitle( $title );
		$this->assertNotFalse( $election );

		return $election;
	}

	/**
	 * @dataProvider provideStrikeActions
	 */
	public function testStrikeWithAndWithoutTallyActivity(
		string $action,
		int $initialStateBeforeAction,
		int $expectedStateAfterAction
	): void {
		$db = $this->getDb();
		$election = $this->createElection();
		$user = $this->getTestSysop()->getUser();
		$db->newInsertQueryBuilder()->insertInto( 'securepoll_voters' )->row( [
			'voter_election' => $election->getId(),
			'voter_name' => $user->getName(),
			'voter_type' => 'local',
			'voter_domain' => 'localhost:8080',
			'voter_url' => 'http://localhost:8080/wiki/User:' . $user->getName(),
			'voter_properties' => '',
		] )->caller( __METHOD__ )->execute();
		$voterId = $db->insertId();
		$db->newInsertQueryBuilder()->insertInto( 'securepoll_votes' )->row( [
			'vote_election' => $election->getId(),
			'vote_voter' => $voterId,
			'vote_voter_name' => 'Voter',
			'vote_voter_domain' => '',
			'vote_struck' => $initialStateBeforeAction,
			'vote_record' => '',
			'vote_ip' => '',
			'vote_xff' => '',
			'vote_ua' => '',
			'vote_timestamp' => $db->timestamp(),
			'vote_current' => 1,
			'vote_token_match' => 1,
			'vote_cookie_dup' => 0,
		] )->caller( __METHOD__ )->execute();
		$voteId = $db->insertId();
		$params = [ 'action' => 'strikevote', 'option' => $action, 'voteid' => $voteId, 'reason' => 'test' ];
		// The initial action should succeed with no tally history or enqueued job.
		[ $result ] = $this->doApiRequestWithToken( $params );
		$this->assertSame( 'good', $result['strikevote']['status'] );
		$this->assertSame( $expectedStateAfterAction, (int)$db->newSelectQueryBuilder()
			->select( 'vote_struck' )->from( 'securepoll_votes' )
			->where( [ 'vote_id' => $voteId ] )->caller( __METHOD__ )->fetchField() );

		// Attempt to reverse the action after tallying, which could reveal information about the vote.
		$params['option'] = $action === 'strike' ? 'unstrike' : 'strike';
		$election->saveTallyResult( $db, [ 'fake' => 'result' ] );

		// A tally-result record blocks the reversal even when the tally was deleted.
		foreach ( [ false, true ] as $deleted ) {
			if ( $deleted ) {
				$election->deleteTallyResult( $db, 1 );
			}
			try {
				$this->doApiRequestWithToken( $params );
				$this->fail( 'A tally must prevent a strike or unstrike, even after deletion.' );
			} catch ( ApiUsageException $exception ) {
				$this->assertApiErrorCode( 'securepoll-cannot-strike-with-tallies', $exception );
			}
			// A rejected request must not change the vote or add another strike log entry.
			$this->assertSame( $expectedStateAfterAction, (int)$db->newSelectQueryBuilder()
				->select( 'vote_struck' )->from( 'securepoll_votes' )
				->where( [ 'vote_id' => $voteId ] )->caller( __METHOD__ )->fetchField() );
			$this->assertSame( 1, (int)$db->newSelectQueryBuilder()
				->select( 'COUNT(*)' )->from( 'securepoll_strike' )
				->where( [ 'st_vote' => $voteId ] )->caller( __METHOD__ )->fetchField() );
		}

		// The tally-result marker continues to prevent the reversal when a job is enqueued.
		$db->newInsertQueryBuilder()->insertInto( 'securepoll_properties' )->row( [
			'pr_entity' => $election->getId(),
			'pr_key' => 'tally-job-enqueued',
			'pr_value' => '1',
		] )->caller( __METHOD__ )->execute();
		try {
			$this->doApiRequestWithToken( $params );
			$this->fail( 'The tally-result marker must prevent a strike or unstrike.' );
		} catch ( ApiUsageException $exception ) {
			$this->assertApiErrorCode( 'securepoll-cannot-strike-with-tallies', $exception );
		}
		$this->assertSame( $expectedStateAfterAction, (int)$db->newSelectQueryBuilder()
			->select( 'vote_struck' )->from( 'securepoll_votes' )
			->where( [ 'vote_id' => $voteId ] )->caller( __METHOD__ )->fetchField() );
		$this->assertSame( 1, (int)$db->newSelectQueryBuilder()
			->select( 'COUNT(*)' )->from( 'securepoll_strike' )
			->where( [ 'st_vote' => $voteId ] )->caller( __METHOD__ )->fetchField() );
	}

	public static function provideStrikeActions() {
		return [
			'strike' => [
				'action' => 'strike',
				'initialStateBeforeAction' => 0,
				'expectedStateAfterAction' => 1,
			],
			'unstrike' => [
				'action' => 'unstrike',
				'initialStateBeforeAction' => 1,
				'expectedStateAfterAction' => 0,
			],
		];
	}
}
