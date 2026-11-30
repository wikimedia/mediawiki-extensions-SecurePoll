<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Entities;

use InvalidArgumentException;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\SecurePoll\Ballots\Ballot;
use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Crypt\Crypt;
use MediaWiki\Extension\SecurePoll\Exceptions\InvalidDataException;
use MediaWiki\Extension\SecurePoll\User\Auth;
use MediaWiki\Extension\SecurePoll\User\Voter;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Status\Status;
use MediaWiki\Utils\MWTimestamp;
use MediaWiki\Xml\Xml;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Class representing an *election*. The term is intended to include straw polls,
 * surveys, etc. An election has one or more *questions* which voters answer.
 * The *voters* submit their *votes*, which are later tallied to provide a result.
 * An election runs only once and produces a single result.
 *
 * Each election has its own independent set of voters. Voters are created
 * when the underlying user attempts to vote. A voter may vote more than once,
 * unless the election disallows this, but only one of their votes is counted.
 *
 * Elections have a list of key/value pairs called properties, which are defined
 * and used by various modules in order to configure the election. The properties,
 * in order of the module that defines them, are as follows:
 *
 *      Election
 *          min-edits
 *              Minimum number of edits needed to be qualified
 *          max-registration
 *              Latest acceptable registration date
 *          not-sitewide-blocked
 *              True if voters need to not have a sitewide block
 *          not-partial-blocked
 *              True if voters need to not have a partial block
 *          not-bot
 *              True if voters need to not have the bot permission
 *          need-group
 *              The name of the MW group(s) voters need to be in
 *          need-list
 *              The name of a SecurePoll list voters need to be in. If used with
 *              need-central-list, voters must be in both lists.
 *          need-central-list
 *              The name of a list in the CentralAuth database which is linked
 *              to globaluser.gu_id. If used with need-list, voters must be in both lists.
 *          include-list
 *              The name of a SecurePoll list of voters who can vote regardless of the above
 *          exclude-list
 *              The name of a SecurePoll list of voters who may not vote regardless of the above
 *          admins
 *              A list of admin names, pipe separated
 *          disallow-change
 *              True if a voter is not allowed to change their vote
 *          encrypt-type
 *              The encryption module name
 *          not-centrally-blocked
 *              True if voters need to not be blocked on more than X projects
 *          central-block-threshold
 *              Number of blocks across projects that disqualify a user from voting.
 *          voter-privacy
 *              True to disable transparency features (public voter list and
 *              public encrypted record dump) in favour of preserving voter
 *              privacy.
 *
 *      See the other module for documentation of the following.
 *
 *      RemoteMWAuth
 *          remote-mw-script-path
 *
 *      Ballot
 *          shuffle-questions
 *          shuffle-options
 *
 *      OpenSslCrypt
 *          openssl-encrypt-key
 *          openssl-sign-key
 *          openssl-decrypt-key
 *          openssl-verify-key
 *
 *      VotePage
 *          jump-url
 *          jump-id
 *          return-url
 */
class Election extends Entity {
	/** @var Question[]|null */
	public $questions;
	/** @var Auth|null */
	public $auth;
	/** @var Ballot|null */
	public $ballot;
	/** @var string */
	public $id;
	/** @var string */
	public $title;
	/** @var string */
	public $ballotType;
	/** @var string */
	public $tallyType;
	/** @var string */
	public $primaryLang;
	/** @var string */
	public $startDate;
	/** @var string */
	public $endDate;
	/** @var string */
	public $authType;
	/** @var int */
	public $owner = 0;

	/**
	 * Constructor.
	 *
	 * Do not use this constructor directly, instead use
	 * Context::getElection().
	 * @param Context $context
	 * @param array $info
	 */
	public function __construct( $context, $info ) {
		parent::__construct( $context, 'election', $info );
		$this->id = $info['id'];
		$this->title = $info['title'];
		$this->ballotType = $info['ballot'];
		$this->tallyType = $info['tally'];
		$this->primaryLang = $info['primaryLang'];
		$this->startDate = $info['startDate'];
		$this->endDate = $info['endDate'];
		$this->authType = $info['auth'];
		if ( isset( $info['owner'] ) ) {
			$this->owner = $info['owner'];
		}
	}

	/** @inheritDoc */
	public function getMessageNames() {
		return [
			'title',
			'intro',
			'jump-text',
			'return-text',
			'unqualified-error',
			'comment-prompt'
		];
	}

	/**
	 * Get the election's parent election... hmm...
	 * @return Election
	 */
	public function getElection() {
		return $this;
	}

	/** @inheritDoc */
	public function getChildren() {
		return $this->getQuestions();
	}

	/**
	 * Get the start date in MW internal form.
	 * @return string
	 */
	public function getStartDate() {
		return $this->startDate;
	}

	/**
	 * Get the end date in MW internal form.
	 * @return string
	 */
	public function getEndDate() {
		return $this->endDate;
	}

	/**
	 * Returns true if the election has started.
	 * @param string|bool $ts The reference timestamp, or false for now.
	 * @return bool
	 */
	public function isStarted( $ts = false ) {
		if ( $ts === false ) {
			$ts = wfTimestampNow();
		}

		return !$this->startDate || $ts >= $this->startDate;
	}

	/**
	 * Returns true if the election has finished.
	 * @param string|bool $ts The reference timestamp, or false for now.
	 * @return bool
	 */
	public function isFinished( $ts = false ) {
		if ( $ts === false ) {
			$ts = wfTimestampNow();
		}

		return $this->endDate && $ts >= $this->endDate;
	}

	/**
	 * Returns number of votes from an election.
	 * @return string
	 */
	public function getVotesCount() {
		$dbr = $this->context->getReplicaDB();

		return $dbr->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'securepoll_votes' )
			->where( [
				'vote_election' => $this->getId(),
				'vote_current' => 1,
				'vote_struck' => 0,
			] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * Get the ballot object for this election.
	 * @return Ballot
	 */
	public function getBallot() {
		if ( !$this->ballot ) {
			$this->ballot = $this->context->newBallot( $this->ballotType, $this );
		}

		return $this->ballot;
	}

	/**
	 * Determine whether a voter would be qualified to vote in this election,
	 * based on the given associative array of parameters.
	 * @param array $params Associative array
	 * @return Status
	 */
	public function getQualifiedStatus( $params ) {
		$lang = RequestContext::getMain()->getLanguage();
		$props = $params['properties'];
		$status = Status::newGood();

		$lists = $props['lists'] ?? [];
		$centralLists = $props['central-lists'] ?? [];
		$includeList = $this->getProperty( 'include-list' );
		$excludeList = $this->getProperty( 'exclude-list' );

		$includeUserGroups = explode( '|', $this->getProperty( 'allow-usergroups', '' ) );
		$inAllowedUserGroups = array_intersect( $includeUserGroups, $props['groups'] );

		if ( $excludeList && in_array( $excludeList, $lists ) ) {
			$status->fatal( 'securepoll-in-exclude-list' );
		} elseif ( ( $includeList && in_array( $includeList, $lists ) ) ||
			$inAllowedUserGroups ) {
			// Good
		} else {
			// Edits
			$minEdits = $this->getProperty( 'min-edits' );
			$edits = $props['edit-count'] ?? 0;
			if ( $minEdits && $edits < $minEdits ) {
				$status->fatal(
					'securepoll-too-few-edits',
					$lang->formatNum( $minEdits ),
					$lang->formatNum( $edits )
				);
			}

			// Registration date
			$maxDate = $this->getProperty( 'max-registration' );
			$date = $props['registration'] ?? 0;
			if ( $maxDate && $date > $maxDate ) {
				$status->fatal(
					'securepoll-too-new',
					$lang->date( $maxDate ),
					$lang->date( $date ),
					$lang->time( $maxDate ),
					$lang->time( $date )
				);
			}

			// Blocked
			$notAllowedSitewideBlocked = $this->getProperty( 'not-sitewide-blocked' );
			$notPartialBlocked = $this->getProperty( 'not-partial-blocked' );
			$isBlocked = !empty( $props['blocked'] );
			$isSitewideBlocked = $props['isSitewideBlocked'] ?? false;
			if ( $notAllowedSitewideBlocked && $isBlocked && $isSitewideBlocked ) {
				$status->fatal( 'securepoll-blocked' );
			} elseif ( $notPartialBlocked && $isBlocked && !$isSitewideBlocked ) {
				$status->fatal( 'securepoll-blocked-partial' );
			}

			// Centrally blocked on more than X projects
			$notCentrallyBlocked = $this->getProperty( 'not-centrally-blocked' );
			if ( $notPartialBlocked ) {
				$centralBlockCount = $props['central-block-count'] ?? 0;
			} else {
				$centralBlockCount = $props['central-sitewide-block-count'] ?? 0;
			}
			$centralBlockThreshold = $this->getProperty( 'central-block-threshold', 1 );
			if ( $notCentrallyBlocked && $centralBlockCount >= $centralBlockThreshold ) {
				$status->fatal(
					'securepoll-blocked-centrally',
					$lang->formatNum( $centralBlockThreshold )
				);
			}

			// Bot
			$notBot = $this->getProperty( 'not-bot' );
			$isBot = !empty( $props['bot'] );
			if ( $notBot && $isBot ) {
				$status->fatal( 'securepoll-bot' );
			}

			// Groups
			if ( $this->getProperty( 'need-group' ) ) {
				$neededGroups = explode( '|', $this->getProperty( 'need-group' ) );
				$groups = $props['groups'] ?? [];
				$lang = RequestContext::getMain()->getLanguage();
				if ( !array_intersect( $neededGroups, $groups ) ) {
					$groupNames = array_map(
						$lang->getGroupName( ... ),
						$neededGroups
					);
					$status->fatal( 'securepoll-not-in-group', $lang->commaList( $groupNames ) );
				}
			}

			// Edits before date
			if ( $this->getProperty( 'edits-before' ) ) {
				$requiredEdits = intval( $this->getProperty( 'edits-before-count' ) );
				$beforeDateStr = $this->getProperty( 'edits-before-date' );
				$beforeDate = gmdate( 'YmdHis', (int)wfTimestamp( TS_UNIX, $beforeDateStr ) );
				if ( !$this->hasEditsBeforeDate( $props['id'], $props['wiki'], $requiredEdits, $beforeDate ) ) {
					$status->fatal( 'securepoll-too-few-edits-before-date', $requiredEdits,
						$lang->date( $beforeDate ) );
				}
			}

			// Edits between two dates
			if ( $this->getProperty( 'edits-between' ) ) {
				$requiredEdits = intval( $this->getProperty( 'edits-between-count' ) );
				$beforeDateStr = $this->getProperty( 'edits-between-enddate' );
				$beforeDate = gmdate( 'YmdHis', (int)wfTimestamp( TS_UNIX, $beforeDateStr ) );
				$afterDateStr = $this->getProperty( 'edits-between-startdate' );
				$afterDate = gmdate( 'YmdHis', (int)wfTimestamp( TS_UNIX, $afterDateStr ) );
				if ( !$this->hasEditsBetweenDates( $props['id'], $props['wiki'], $requiredEdits,
					$afterDate, $beforeDate ) ) {
					$status->fatal( 'securepoll-too-few-edits-between-dates', $requiredEdits,
						$lang->date( $afterDate ), $lang->date( $beforeDate ) );
				}
			}

			// Lists
			$needList = $this->getProperty( 'need-list' );
			if ( $needList && !in_array( $needList, $lists ) ) {
				$status->fatal( 'securepoll-not-in-list' );
			}

			$needCentralList = $this->getProperty( 'need-central-list' );
			if ( $needCentralList && !in_array( $needCentralList, $centralLists ) ) {
				$status->fatal( 'securepoll-not-in-list' );
			}
		}

		return $status;
	}

	protected function hasEditsBeforeDate(
		int $userId,
		string $wiki,
		int $edits,
		string $beforeDate
	): bool {
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase( $wiki );
		$numEdits = $dbr->newSelectQueryBuilder()
			->from( 'revision' )
			->join( 'actor', null, 'actor_id = rev_actor' )
			->where( [
				'actor_user' => $userId,
				$dbr->expr( 'rev_timestamp', '<', $dbr->timestamp( $beforeDate ) ),
			] )
			->limit( $edits )
			->caller( __METHOD__ )
			->fetchRowCount();
		return $numEdits === $edits;
	}

	protected function hasEditsBetweenDates(
		int $userId,
		string $wiki,
		int $edits,
		string $afterDate,
		string $beforeDate
	): bool {
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase( $wiki );
		$numEdits = $dbr->newSelectQueryBuilder()
			->from( 'revision' )
			->join( 'actor', null, 'actor_id = rev_actor' )
			->where( [
				'actor_user' => $userId,
				$dbr->expr( 'rev_timestamp', '>=', $dbr->timestamp( $afterDate ) ),
				$dbr->expr( 'rev_timestamp', '<', $dbr->timestamp( $beforeDate ) ),
			] )
			->limit( $edits )
			->caller( __METHOD__ )
			->fetchRowCount();
		return $numEdits === $edits;
	}

	/**
	 * Get the custom unqualified-error message for this election, if set.
	 *
	 * This message is displayed separately from the Status object returned
	 * by getQualifiedStatus(), so that it appears outside the bulleted list
	 * of specific qualification failure reasons. See T397835.
	 *
	 * @return string|null The custom error message text, or null if not set.
	 */
	public function getCustomUnqualifiedError(): ?string {
		$text = $this->getMessage( 'unqualified-error' );
		if ( $text !== '[unqualified-error]' && $text !== '' ) {
			return $text;
		}
		return null;
	}

	/**
	 * Returns true if the user is an admin of the current election.
	 * @param Authority $authority
	 * @return bool
	 */
	public function isAdmin( Authority $authority ) {
		$admins = array_map( 'trim', explode( '|', $this->getProperty( 'admins' ) ) );

		return in_array( $authority->getUser()->getName(), $admins )
			&& $authority->isAllowed( 'securepoll-edit-poll' );
	}

	/**
	 * Returns true if the voter has voted already.
	 * @param Voter $voter
	 * @return bool
	 */
	public function hasVoted( $voter ) {
		$db = $this->context->getPrimaryDB();
		$row = $db->newSelectQueryBuilder()
			->select( '1' )
			->from( 'securepoll_votes' )
			->where( [
				'vote_election' => $this->getId(),
				'vote_voter' => $voter->getId(),
			] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row !== false;
	}

	/**
	 * Returns true if the election allows voters to change their vote after it
	 * is initially cast.
	 * @return bool
	 */
	public function allowChange() {
		return !$this->getProperty( 'disallow-change' );
	}

	/**
	 * Get the questions in this election
	 * @return Question[]
	 */
	public function getQuestions() {
		if ( $this->questions === null ) {
			$this->questions = [];
			// T400907: If this is a jump poll, avoid lookup of securepoll_questions and securepoll_options.
			// These tables may not exist on wikis which only have jump polls (T395928).
			if ( !$this->getProperty( 'jump-url' ) ) {
				$info = $this->context->getStore()->getQuestionInfo( $this->getId() );
				foreach ( $info as $questionInfo ) {
					$this->questions[] = $this->context->newQuestion( $questionInfo );
				}
			}
		}

		return $this->questions;
	}

	/**
	 * Get the authorization object.
	 * @return Auth
	 */
	public function getAuth() {
		if ( !$this->auth ) {
			$this->auth = $this->context->newAuth( $this->authType );
		}

		return $this->auth;
	}

	/**
	 * Get the primary language for this election. This language will be used as
	 * a default in the relevant places.
	 * @return string
	 */
	public function getLanguage() {
		return $this->primaryLang;
	}

	/**
	 * Get the cryptography module for this election, or false if none is
	 * defined.
	 * @return Crypt|false
	 * @throws InvalidDataException
	 */
	public function getCrypt() {
		$type = $this->getProperty( 'encrypt-type', 'none' );
		try {
			return $this->context->newCrypt( $type, $this );
		} catch ( InvalidArgumentException ) {
			throw new InvalidDataException( 'Invalid encryption type' );
		}
	}

	/**
	 * Get the tally type
	 * @return string
	 */
	public function getTallyType() {
		return $this->tallyType;
	}

	/**
	 * Call a callback function for each valid vote record, in random order.
	 * @param callable $callback
	 * @return Status
	 */
	public function dumpVotesToCallback( $callback ) {
		$random = $this->context->getRandom();
		$status = $random->open();
		if ( !$status->isOK() ) {
			return $status;
		}
		$db = $this->context->getReplicaDB();
		$res = $db->newSelectQueryBuilder()
			->select( '*' )
			->from( 'securepoll_votes' )
			->where( [
				'vote_election' => $this->getId(),
				'vote_current' => 1,
				'vote_struck' => 0
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		if ( $res->numRows() ) {
			$order = $random->shuffle( range( 0, $res->numRows() - 1 ) );
			foreach ( $order as $i ) {
				$res->seek( $i );
				$callback( $this, $res->fetchObject() );
			}
		}
		$random->close();

		return Status::newGood();
	}

	/**
	 * Get an XML snippet describing the configuration of this object
	 * @param array $params
	 * @return string
	 */
	public function getConfXml( $params = [] ) {
		$s = "<configuration>\n" . Xml::element( 'title', [], $this->title ) . "\n" . Xml::element(
				'ballot',
				[],
				$this->ballotType
			) . "\n" . Xml::element( 'tally', [], $this->tallyType ) . "\n" . Xml::element(
				'primaryLang',
				[],
				$this->primaryLang
			) . "\n" . Xml::element(
				'startDate',
				[],
				wfTimestamp( TS_ISO_8601, $this->startDate )
			) . "\n" . Xml::element(
				'endDate',
				[],
				wfTimestamp( TS_ISO_8601, $this->endDate )
			) . "\n" . $this->getConfXmlEntityStuff( $params );

		// If we're making a jump dump, we need to add some extra properties, and
		// override the auth type
		if ( !empty( $params['jump'] ) ) {
			$s .= Xml::element( 'auth', [], 'local' ) . "\n" . Xml::element(
					'property',
					[ 'name' => 'jump-url' ],
					$this->context->getSpecialTitle()->getCanonicalURL()
				) . "\n" . Xml::element(
					'property',
					[ 'name' => 'jump-id' ],
					(string)$this->getId()
				) . "\n";
		} else {
			$s .= Xml::element( 'auth', [], $this->authType ) . "\n";
		}

		foreach ( $this->getQuestions() as $question ) {
			$s .= $question->getConfXml( $params );
		}
		$s .= "</configuration>\n";

		return $s;
	}

	/** @inheritDoc */
	public function getPropertyDumpExclusion( $params = [] ) {
		if ( empty( $params['private'] ) ) {
			return [
				'gpg-encrypt-key',
				'gpg-sign-key',
				'gpg-decrypt-key',
				'openssl-encrypt-key',
				'openssl-sign-key',
				'openssl-decrypt-key'
			];
		} else {
			return [];
		}
	}

	/**
	 * Tally the valid votes for this election.
	 * Returns a Status object. On success, the value property will contain a
	 * ElectionTallier object.
	 * @return Status
	 */
	public function tally() {
		$tallier = $this->context->newElectionTallier( $this );
		$status = $tallier->execute();
		if ( $status->isOK() ) {
			return Status::newGood( $tallier );
		} else {
			return $status;
		}
	}

	/**
	 * Are users banned from striking votes right now?
	 *
	 * T393057: This is a security precaution so that you can't strike, read vote in
	 * dump/tally, unstrike, read vote in dump/tally to figure out how people voted.
	 *
	 * Never let the user strike and read dumps/tallies at the same time. Only one for
	 * the first half (striking), then switch to the other (dumps/tallies).
	 *
	 * The switchover happens once the first tally has started, and is marked by creating
	 * the 'tally-result' property in the database.
	 *
	 * @param IReadableDatabase $dbr
	 * @return bool
	 */
	public function isStrikingBanned( $dbr ) {
		return $dbr->newSelectQueryBuilder()
			->select( 'pr_entity' )
			->from( 'securepoll_properties' )
			->where( [
				'pr_entity' => $this->getId(),
				'pr_key' => 'tally-result',
			] )
			->caller( __METHOD__ )
			->fetchField() !== false;
	}

	/**
	 * Record that tallying has started without overwriting existing results.
	 *
	 * Intentionally do not clean this up when the tally finishes or the tally fails.
	 * It is a marker that prevents striking from the first time a tally is attempted,
	 * which is an important security feature.
	 *
	 * @param IDatabase $dbw
	 */
	public function markTallyStarted( $dbw ) {
		$dbw->newInsertQueryBuilder()
			->insertInto( 'securepoll_properties' )
			->row( [
				'pr_entity' => $this->getId(),
				'pr_key' => 'tally-result',
				'pr_value' => '[]',
			] )
			->ignore()
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Get all stored tally results for the election.
	 *
	 * @param IReadableDatabase $dbr
	 * @return array
	 */
	public function getTalliesFromDb( $dbr ) {
		$result = $dbr->newSelectQueryBuilder()
			->select( 'pr_value' )
			->from( 'securepoll_properties' )
			->where( [ 'pr_entity' => $this->getId(), 'pr_key' => 'tally-result' ] )
			->caller( __METHOD__ )
			->fetchField();
		if ( !$result ) {
			return [];
		}

		$tallies = json_decode( $result, true );
		if ( !array_is_list( $tallies ) ) {
			// Pretend like we didn't find anything as anything hitting this will have been a tally
			// created pre-migration (see T387701). Creating a new tally through the new workflow will
			// overwrite this old value and migrate this election to the new system.
			return [];
		}

		return $tallies;
	}

	/**
	 * Get the stored tally results for the requested tally. The caller can use
	 * the returned tallier to format the results in the desired way.
	 *
	 * @param IReadableDatabase $dbr
	 * @param int $tallyId
	 * @return array|bool
	 */
	public function getTallyFromDb( $dbr, $tallyId ) {
		foreach ( $this->getTalliesFromDb( $dbr ) as $tally ) {
			if ( isset( $tally['tallyId'] ) && $tally['tallyId'] === $tallyId ) {
				return $tally;
			}
		}

		return false;
	}

	/**
	 * Saves the result of a tally to the database.
	 *
	 * @param IDatabase $dbw
	 * @param array $result
	 */
	public function saveTallyResult( $dbw, $result ) {
		$tallies = $this->getTalliesFromDb( $dbw );

		$highestTallyId = 0;
		foreach ( $tallies as $tally ) {
			$highestTallyId = max( $highestTallyId, $tally['tallyId'] );
		}

		$tallies[] = [
			'tallyId' => $highestTallyId + 1,
			'resultTime' => MWTimestamp::now( TS_MW ),
			'result' => $result,
		];

		$json = json_encode( $tallies );
		if ( $json === false ) {
			// Refuse to store an unencodable result. Otherwise json_encode()
			// returns false, which the DB layer coerces to "0", and the tally
			// reads back as "no result" with no indication of failure (T427104).
			throw new InvalidDataException(
				'Unable to JSON-encode the tally result: ' . json_last_error_msg()
			);
		}

		$dbw->newReplaceQueryBuilder()
			->replaceInto( 'securepoll_properties' )
			->uniqueIndexFields( [ 'pr_entity', 'pr_key' ] )
			->row( [
				'pr_entity' => $this->getId(),
				'pr_key' => 'tally-result',
				'pr_value' => $json,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Deletes an election's tally result from the database.
	 *
	 * @param IDatabase $dbw
	 * @param int $tallyId
	 */
	public function deleteTallyResult( $dbw, $tallyId ) {
		$tallies = array_values(
			array_filter(
				$this->getTalliesFromDb( $dbw ),
				static function ( $tally ) use ( $tallyId ) {
					return $tally['tallyId'] !== $tallyId;
				}
			)
		);

		$dbw->newReplaceQueryBuilder()
			->replaceInto( 'securepoll_properties' )
			->uniqueIndexFields( [ 'pr_entity', 'pr_key' ] )
			->row( [
				'pr_entity' => $this->getId(),
				'pr_key' => 'tally-result',
				'pr_value' => json_encode( $tallies ),
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Checks if any tallies have been completed for an election yet. If a
	 * tally has not been done yet then this function will return 'false'.
	 *
	 * @param IReadableDatabase $dbr
	 * @return bool
	 */
	public function isTallied( $dbr ) {
		$result = $dbr->newSelectQueryBuilder()
			->select( 'pr_value' )
			->from( 'securepoll_properties' )
			->where( [
				'pr_key' => 'tally-result',
				'pr_entity' => $this->getId(),
			] )
			->caller( __METHOD__ )
			->fetchField();
		if ( !$result ) {
			return false;
		}

		$tallies = json_decode( $result, true );

		return count( $tallies ) > 0;
	}
}
