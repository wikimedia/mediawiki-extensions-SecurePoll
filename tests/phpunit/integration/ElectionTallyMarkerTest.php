<?php

namespace MediaWiki\Extension\SecurePoll\Test\Integration;

use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Entities\Election;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\SecurePoll\Entities\Election
 * @group Database
 */
class ElectionTallyMarkerTest extends MediaWikiIntegrationTestCase {

	private function newElection(): Election {
		return new Election( new Context(), [
			'id' => 1001,
			'title' => 'Test election',
			'ballot' => 'choose',
			'tally' => 'plurality',
			'primaryLang' => 'en',
			'startDate' => '20250101000000',
			'endDate' => '20250102000000',
			'auth' => 'local',
		] );
	}

	public function testNoTally() {
		$election = $this->newElection();
		$this->assertFalse( $election->isStrikingBanned( $this->getDb() ) );
		$this->assertFalse( $election->getTallyFromDb( $this->getDb() ) );
	}

	public function testTallyStartedIsNotATallyResult() {
		$election = $this->newElection();
		$election->markTallyStarted( $this->getDb() );

		$this->assertTrue( $election->isStrikingBanned( $this->getDb() ) );
		$this->assertFalse( $election->getTallyFromDb( $this->getDb() ) );
	}
}
