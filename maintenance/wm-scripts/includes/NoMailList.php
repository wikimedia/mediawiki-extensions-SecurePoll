<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll;

use MediaWiki\MediaWikiServices;
use RuntimeException;

trait NoMailList {

	/**
	 * @return MediaWikiServices
	 */
	abstract protected function getServiceContainer();

	private array $nomailUsers = [];

	/**
	 * Check if the user is in [[Wikimedia_Foundation_nomail_list]]
	 */
	private function isInNomailList( string $username ): bool {
		if ( $this->nomailUsers === [] ) {
			$raw = $this->getServiceContainer()->getHttpRequestFactory()->get(
				'https://meta.wikimedia.org/wiki/Wikimedia_Foundation_nomail_list?action=raw',
				[],
				__METHOD__
			);
			if ( !$raw ) {
				throw new RuntimeException( "Unable to fetch Wikimedia nomail list" );
			}
			if ( preg_match( '/(?<=<pre>).*(?=<\/pre>)/s', $raw, $matches ) ) {
				$userNameUtils = $this->getServiceContainer()->getUserNameUtils();
				$this->nomailUsers = array_fill_keys(
					array_filter(
						array_map(
							static fn ( $name ) => $userNameUtils->getCanonical( trim( $name ) ),
							explode( "\n", $matches[0] )
						)
					),
					true
				);
			}

			if ( $this->nomailUsers === [] ) {
				throw new RuntimeException(
					"No users were fetched from the Wikimedia nomail list; this is likely an error! " .
					"Please check the formatting of the page and try again."
				);
			}
		}
		return isset( $this->nomailUsers[$username] );
	}
}
