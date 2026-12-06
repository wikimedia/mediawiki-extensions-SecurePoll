<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\SecurePoll\Test\Unit;

use MediaWiki\Extension\SecurePoll\Context;
use MediaWiki\Extension\SecurePoll\Crypt\OpenSslCrypt;
use MediaWiki\Extension\SecurePoll\Entities\Election;
use MediaWiki\Message\Message;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\SecurePoll\Crypt\OpenSslCrypt
 */
class OpenSslCryptTest extends MediaWikiIntegrationTestCase {
	/** @var Context */
	private $context;

	/** @var Election */
	private $election;

	protected function setUp(): void {
		// give detailed error reports in test failures
		$this->overrideConfigValue( 'SecurePollShowErrorDetail', true );

		$this->context = $this->createStub( Context::class );
		$this->election = $this->createStub( Election::class );
	}

	private function getCryptInstance( string $encryptKeyType, string $signKeyType, bool $canDecrypt ) {
		$this->election->method( 'getProperty' )
			->willReturnMap( [
				[ 'openssl-encrypt-key', false, self::KEYS['encrypt'][$encryptKeyType] ],
				[ 'openssl-sign-key', false, self::KEYS['sign'][$signKeyType] ],
				[ 'openssl-decrypt-key', false, $canDecrypt ? self::KEYS['decrypt'][$encryptKeyType] : false ]
			] );

		$this->election->method( 'getId' )->willReturn( 1 );

		return new OpenSslCrypt( $this->context, $this->election );
	}

	public function testRoundTripTraditional() {
		$crypt = $this->getCryptInstance( 'valid1', 'valid', true );
		$record = 'vote_data';

		$encrypted = $crypt->encrypt( $record );
		$this->assertStatusOK( $encrypted, 'Failed to encrypt' );

		$decrypted = $crypt->decrypt( $encrypted->getValue() );
		$this->assertStatusOK( $decrypted, 'Failed to decrypt' );

		$this->assertEquals( $record, $decrypted->getValue() );
	}

	public function testRoundTripPkcs8() {
		$crypt = $this->getCryptInstance( 'valid2', 'valid', true );
		$record = 'vote_data';

		$encrypted = $crypt->encrypt( $record );
		$this->assertStatusOK( $encrypted, 'Failed to encrypt' );

		$decrypted = $crypt->decrypt( $encrypted->getValue() );
		$this->assertStatusOK( $decrypted, 'Failed to decrypt' );

		$this->assertEquals( $record, $decrypted->getValue() );
	}

	public function testCanDecryptTrue() {
		$crypt = $this->getCryptInstance( 'valid1', 'valid', true );
		$this->assertTrue( $crypt->canDecrypt() );
	}

	public function testCanDecryptFalse() {
		$crypt = $this->getCryptInstance( 'valid1', 'valid', false );
		$this->assertFalse( $crypt->canDecrypt() );
	}

	public function testWeakRsaKeyEncrypt() {
		$crypt = $this->getCryptInstance( 'weak', 'valid', false );
		$status = $crypt->encrypt( 'vote_data' );
		$this->assertStatusError( 'securepoll-full-openssl-error', $status );
	}

	public function testWeakRsaKeySign() {
		$crypt = $this->getCryptInstance( 'valid1', 'weak', false );
		$status = $crypt->encrypt( 'vote_data' );
		$this->assertStatusError( 'securepoll-full-openssl-error', $status );
	}

	public function testUnsupportedKeyEncrypt() {
		$crypt = $this->getCryptInstance( 'invalid1', 'valid', false );
		$status = $crypt->encrypt( 'vote_data' );
		$this->assertStatusError( 'securepoll-full-openssl-error', $status );
	}

	public function testUnsupportedKeySignEC() {
		$crypt = $this->getCryptInstance( 'valid1', 'invalid1', false );
		$status = $crypt->encrypt( 'vote_data' );
		$this->assertStatusError( 'securepoll-full-openssl-error', $status );
	}

	public function testUnsupportedKeySignEdDSA() {
		$crypt = $this->getCryptInstance( 'valid1', 'invalid2', false );
		$status = $crypt->encrypt( 'vote_data' );
		$this->assertStatusError( 'securepoll-full-openssl-error', $status );
	}

	public function testRoundTripRsa3072() {
		$crypt = $this->getCryptInstance( 'valid3072', 'valid3072', true );
		$record = 'vote_data';

		$encrypted = $crypt->encrypt( $record );
		$this->assertStatusOK( $encrypted, 'Failed to encrypt' );

		$decrypted = $crypt->decrypt( $encrypted->getValue() );
		$this->assertStatusOK( $decrypted, 'Failed to decrypt' );

		$this->assertEquals( $record, $decrypted->getValue() );
	}

	private function assertKeyError( int $minBits, $result ): void {
		$this->assertInstanceOf( Message::class, $result );
		$this->assertSame( 'securepoll-openssl-invalid-key-size', $result->getKey() );
		$this->assertSame( [ $minBits ], $result->getParams() );
	}

	public function testCreateDescriptorsRequireRsa3072ForNewKeys() {
		$this->overrideConfigValue( 'SecurePollOpenSslSignKey', false );
		$descriptors = OpenSslCrypt::getCreateDescriptors()['election'];

		$encryptCallback = $descriptors['openssl-encrypt-key']['validation-callback'];
		$signCallback = $descriptors['openssl-sign-key']['validation-callback'];

		$this->assertTrue( $encryptCallback( self::KEYS['encrypt']['valid3072'] ) );
		$this->assertTrue( $signCallback( self::KEYS['sign']['valid3072'] ) );

		$this->assertKeyError( 3072, $encryptCallback( self::KEYS['encrypt']['valid1'] ) );
		$this->assertKeyError( 3072, $signCallback( self::KEYS['sign']['valid'] ) );
		$this->assertKeyError( 3072, $encryptCallback( self::KEYS['encrypt']['invalid1'] ) );
	}

	public function testTallyDescriptorsAcceptLegacyRsa2048Keys() {
		$crypt = $this->getCryptInstance( 'valid1', 'valid', false );
		$descriptors = $crypt->getTallyDescriptors();

		$decryptCallback = $descriptors['openssl-decrypt-key']['validation-callback'];
		$verifyCallback = $descriptors['openssl-verify-key']['validation-callback'];

		$this->assertTrue( $decryptCallback( self::KEYS['decrypt']['valid1'] ) );
		$this->assertTrue( $decryptCallback( self::KEYS['decrypt']['valid3072'] ) );
		$this->assertTrue( $verifyCallback( self::KEYS['encrypt']['valid1'] ) );
		$this->assertTrue( $verifyCallback( self::KEYS['encrypt']['valid3072'] ) );

		$this->assertKeyError( 2048, $decryptCallback( self::KEYS['decrypt']['weak'] ) );
		$this->assertKeyError( 2048, $verifyCallback( self::KEYS['encrypt']['weak'] ) );
	}

	public function testGarbageKeyEncrypt() {
		$crypt = $this->getCryptInstance( 'invalid2', 'valid', false );
		$status = $crypt->encrypt( 'vote_data' );
		$this->assertStatusError( 'securepoll-full-openssl-error', $status );
	}

	private const KEYS = [
		'encrypt' => [
			// RSA 1024
			'weak' => '-----BEGIN PUBLIC KEY-----
MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDO1AshVI9UHA/cCeXTLerQ1Cqx
Nj5eyRfEas246Ooms4k2iOPLyawGXQ8ydXekuhsLK4MbFkvseH9TQdnHLs3tf0Ed
gHfsZER7dInPDYt0ktWJL1B0A6mQZdYHN4QVNUSM9xQHG7n2mjKKFgPieu2bLeg+
AELhIRonMGGG/9p24QIDAQAB
-----END PUBLIC KEY-----',
			// RSA 2048
			'valid1' => '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA/auLhiS9v9K9iIipHvXG
JiCIVEtxSd+m21XkF/KNAqqS4OnLc+oQghJs6H84KMmUF5r/70fXDwEt6ZUfTMBv
BM3bnTnfS9UuCht7FoxlLeZgPPzoRHRKGP1K6pSCHO/OC3H+6ZiUjqQ0ozfXhK/5
ER6RCAVikotPgr/RUXZcTqfhfkseiOlLsgw5bLFZZsdP2PPjrAGjUjAlyZYUBclE
ClaT9bp+xlZ++U2p18U8AbRzINUjP/qJm0Zhy3OOJsR7TIMK7lO75NYDTDmmlwvB
Fy9ZLCn1vN1iDiZ8/b1Zkmim//XdFSHZ7RyVU3qh9ZTq7/jDstAEMzqSzJYoRbgz
5wIDAQAB
-----END PUBLIC KEY-----',
			// RSA 2048
			'valid2' => '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA6k8sq3s35KgVC5f1U1eV
wH/ZRRNEJb1qB/He1GQmpcawIOGRAknN1HIH+eyV418nitfme2Nqfa7t9EJKrdAj
1ZdDZm/NkVYqTOZQzjGOt0p2O4kGn8uHzwonvTfUjeRVYD4Z/uBEy//G88FRBa4A
0M/vHdFPPn/XwX8S+BxQpfMCMKfwKzL70GNRPdQ8XrdapOsJVWK1IGxbJO1NwVBl
Lbxnsh+uLoKNMUVMc7W7QxphVXCJee+5Fc1fUqaouHiaXkLE+a6odgrwMBJREOry
Dfag3Z7+SI91koxzI2yMkiS3EfwK9KEZJY7oOEmzPA/rI11NZ1IxYL0HaHcM4LEY
uwIDAQAB
-----END PUBLIC KEY-----',
			// RSA 3072
			'valid3072' => '-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEA2K6JbaDFYAomrrpJ1j2z
pIwii4VIPRufRfpWxz9cd/pHCIEleg7JaF690/hxOpbQeVg2CtGSrwOVp4Zwj96T
zzMUmLUlPYjFGH2vAFkHAO1N5eA18KKcz3WE7GzQdmdfiJ6oYxjZxH/5HkZd2pft
qwZEUnHFmrRFupOZCCYxg2rPUDBxYPExl/aqgNkhlAs5buee89R2A0GLFwHbZJ7S
fsSzJvUEMIubvni5q/1w7q60/yP5de3SE2lASe/ANT0QBh4VgVqyDvbjNV8IDh+r
4rftNdM88DAPNTS8PfwpTRgaZ9x5FIQbcHehNTmHhOu8ifaRYMHeoWcSkfgXPhzg
kIFJ0VESTuCxeMDDKjKO5xZgWBECGiWaaQNJCS42aobKxo90LTua1IamhQXyTGWx
lWd84OBHohxfrnGodD2/h4XUDP/nfhm47dUT0Ukm2eJUwJVMO8CALeKvgRRbONPF
1fQFw8eXwyUpre25i1LRswmzDZIntOHZLzNmVSVb9xkHAgMBAAE=
-----END PUBLIC KEY-----',
			// NIST P-256
			'invalid1' => '-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEEPnGBec+E+Ac1nmKBWo7rf3cRM2p
eO9JoKwocyxA6RT0l7+HY3ikTDnmx1d5E1G70+9bQnMGeCu8Y0QOmb6xuA==
-----END PUBLIC KEY-----',
			// garbage
			'invalid2' => '-----BEGIN PRIVATE KEY-----
lol
-----END PRIVATE KEY-----'
		],
		'decrypt' => [
			// RSA 1024
			'weak' => '-----BEGIN RSA PRIVATE KEY-----
MIICXQIBAAKBgQDO1AshVI9UHA/cCeXTLerQ1CqxNj5eyRfEas246Ooms4k2iOPL
yawGXQ8ydXekuhsLK4MbFkvseH9TQdnHLs3tf0EdgHfsZER7dInPDYt0ktWJL1B0
A6mQZdYHN4QVNUSM9xQHG7n2mjKKFgPieu2bLeg+AELhIRonMGGG/9p24QIDAQAB
AoGBAIW3+/YxmHT1q59EWu1cu3sGIQ/vlQVtF8uqjZTmKTSaULUMbdJ8cZavpbqm
zZKXrBJdsGbb1HxvL0qhwW4QqZugYEmKs0kvGI3vQ8I5/CEQCnFPbJY0SNElWyJq
6Qn4GtPjSJyygLIdf1nYp1b/ZZHEqjEd1k7d8fnh+lUXDKRBAkEA6UtHgKKkvV9/
Lvd0vqaymnfzxuW7QzfXFv7ZUZLzL7b3P2PFgTA1QvYfW0PSHvW9glecLf+xCmRH
39BwuQwAeQJBAOL1WNeVTy2D0ea3Waayqg4xGGDVv+TdTw38RY1GVgd7TVwErGGD
OGHtYx9svhtaYjQDx4QxYl4br1SZ9kz7n6kCQD7JWdcO7tNgrjQPuUXOS2czPVKc
ZYezsZmowQgpSnXfAi/3RCJ+vPbmko3XdOeML5KyzX+7vwQS9R0RViUXS9ECQQDi
tKEh94s3s80f4VY0JZOoyXHIiLs+KbKmDbCMBg45OvlzSVfHsAPKDg5NfZoISKh/
vKa3bX0M9CqXH5PgIhjBAkB3nVv6l6pKFkUQdGjTMdBLOwMGVTAp7YFxxAplHDQb
Amv0bWiOv4l4YqdL0y4IGlcD0lIIb5L86oVD5XiuqImn
-----END RSA PRIVATE KEY-----',
			// RSA 2048, openssl "traditional" format
			'valid1' => '-----BEGIN RSA PRIVATE KEY-----
MIIEowIBAAKCAQEA/auLhiS9v9K9iIipHvXGJiCIVEtxSd+m21XkF/KNAqqS4OnL
c+oQghJs6H84KMmUF5r/70fXDwEt6ZUfTMBvBM3bnTnfS9UuCht7FoxlLeZgPPzo
RHRKGP1K6pSCHO/OC3H+6ZiUjqQ0ozfXhK/5ER6RCAVikotPgr/RUXZcTqfhfkse
iOlLsgw5bLFZZsdP2PPjrAGjUjAlyZYUBclEClaT9bp+xlZ++U2p18U8AbRzINUj
P/qJm0Zhy3OOJsR7TIMK7lO75NYDTDmmlwvBFy9ZLCn1vN1iDiZ8/b1Zkmim//Xd
FSHZ7RyVU3qh9ZTq7/jDstAEMzqSzJYoRbgz5wIDAQABAoIBAEDPW05ihLhFt3by
s4LdeEq1dR9URxWAtrjDMQuNRMmxmuUr1nc/DgitfHXKSybgmZ2OVGVmDWQgAQL0
vpJ1d+faUInTB2HwjVq3urMAG7mmamAqnY0fyO6piEJ2vud1vUbfUSmNeicXfPtW
gRG9g/0Dujo6Zfza6u2U5H3Tp7HQYGy01aR4Z7URk6adTLgE9a3VUpWZOHvGCU1T
s7BQta3ZcFV6aqGuUsmYCCaq579wEawLNnzXk5C8GnIzrOyjwkMImt4AYbOkbz4n
kz9kIg2HUyT0AI+wDFSXCLPTwU68tEe23Jl67pmKXSNKwFA9BBf7+xsschX4/Qjb
az36XcECgYEA/bP7FFW6LnjaoItXYEZAdUFbZ7Rmt2UYtfCuOLXIqAdNr92BZ3gZ
6vE/uLQzPmTSSeiQT8KfjkCUQ5WqCfpFdw6ALAoMUBtdVpw4e9RpY/1ZvJClJOi6
nCYO0s9T3zGqvVkVJXl8cXEooTgleKB179Dx6YchLvaW2/J6rDpd+80CgYEA//d8
5IH7rdXbO8wtRzQSM/W6+FB32OQvdHGY8xoeHg1SjQZSxmT43wKhLfK4ixewHkVn
ZuAXVjpJvKFza/N89Dzd15MDisr3to4kXyA2dkWZ6bikaQ0fxrEfaW8rYxm1bVCZ
dyTjTAoQt5kSUt9/TAP+nCvP5jOKmB+S69ELwoMCgYBbQx4jv37c7r5+mAFTcZII
W/1cfcmhWS2dbTnOzp2izBXHGKBPLyXrnOL2N2RjonL/ATjAaFtrGZH8Cd+D/VJ1
tHKo5Ohu/JkD6ehrqwpKXL2mFkZB07IlL4+Ph+M826n2uQ/hTiVUzYb3D7JzBQ3H
udr7zY9DTJMSBdTZFZnvVQKBgG7f4TWKKF6wV/qbArHpGElxk7+j+4Xzsaqa2knT
cmBKHQwBRTGy4yqWlQK2NMHrTNqP7a5eOz2amf4fYUPNgL667s1GXS5tpMdq4s5h
wbWRiI348R6gFLeYWabuBLk0laX4V8GINPznDz64C3viW92tjUhQoglxIgOrCZUk
RBfJAoGBAJ4HoHBeUP9sRC0WaPa8vXeFvw928x2/qISFeANjFBSXaQa0FyQuN6/p
UnWn3goyhsgUueEyqvhKRTorlatfJdIVfMI2JX9dw3ziC2qItr9v1341mE+cEQNf
mF0bLqXzqZmNuGz8aI1AKTtq5WCcxEvlznKqBtxDUr8wVrTYbEWh
-----END RSA PRIVATE KEY-----',
			// RSA 2048, PKCS#8 format
			'valid2' => '-----BEGIN PRIVATE KEY-----
MIIEvAIBADANBgkqhkiG9w0BAQEFAASCBKYwggSiAgEAAoIBAQDqTyyrezfkqBUL
l/VTV5XAf9lFE0QlvWoH8d7UZCalxrAg4ZECSc3Ucgf57JXjXyeK1+Z7Y2p9ru30
Qkqt0CPVl0Nmb82RVipM5lDOMY63SnY7iQafy4fPCie9N9SN5FVgPhn+4ETL/8bz
wVEFrgDQz+8d0U8+f9fBfxL4HFCl8wIwp/ArMvvQY1E91Dxet1qk6wlVYrUgbFsk
7U3BUGUtvGeyH64ugo0xRUxztbtDGmFVcIl577kVzV9Spqi4eJpeQsT5rqh2CvAw
ElEQ6vIN9qDdnv5Ij3WSjHMjbIySJLcR/Ar0oRkljug4SbM8D+sjXU1nUjFgvQdo
dwzgsRi7AgMBAAECggEADfJqiUaLXCv5HLiN3Mkg29WAXFE6RDjTH+fwyJmxhzqd
b0ed9xHnk5a6DNFdVqxqUSRqzrtrMlIATgLIKTJzf5pCY82R4e3MFMm805k1kol3
IjIU19womFVVajjxiQSnZFQt/fLhhXcTI51FMl5aJBPMeuzjl6fKcvUabvRYhJgm
R/H++QAIyI64VKWeO2Werx08Lo0A3oU5tZp/5IqobMDK3a9pOvvd/BVl715d7dsR
H/IURSbjojBGopcACcIg+y/3U3fDbQ6hsh1APy6k46o/tknkMjKI8YFUKn3WNiCX
vu4AXYtQY24GLhZ363Blkc5Zg/jQ8IMnXJlzzlaYyQKBgQDzhKlCPzm+Bod+vIDi
XocZJCFRNVNhJOAHLu00Bw98IZIbwEPQZGkqgCpJ9PzjYs+LFLjxy2zlxEqAanZo
OjTG/opfaMHrAAxrB0amJ490ewOpx8j+2MHdpN3s08y/BbAH7nHy3OlUTuKgrw0r
1hFZq/AKMt5oromkBvVi3FER9wKBgQD2Ua2B9C0ZQzr8Fjrygqi8kN8HFc9yudok
qDjVNpNFWpJm0cAc5N4QNJddyyeIIM0aLEtt/sJMUwbJdOkjxAMz87TRwH8WyYew
4bpif+gNiIF555jN4ndaof/J+zs4c+zZsdRLs/13WmtWS09tnTqt7yFyChpYEDvt
eGvqeUp+XQKBgCFuM+JRVbb9pHpEnJj3CyrrZ9uDK5gpfMvfqFa9JWYQIcPHiEfC
kSFxiNywUktRFFbumFkxaRi98tBgTTMP0pEC/rIMapq9XfcPf6ZtxebiwGT9dV1v
GmY4LPNHPFN5D2p3VJNXunyFe909StyavbUGwqRTyW6rj1/CSMuynTqPAoGAZKq8
3n+MbuarFJuBO9tqWqZaf+rJ/Xk3TgPyNjE3vwBlFOBkQ2rF1pmnww1j+p5tNGUl
7q5PeiH0hCDjp1pUdMcE/zRMvGNgsUmPgvIDRISlZczhBkOnw8KxZzrl2QyHn/Ct
csL8s+qgM4RT0diQQsWYRaMbYSJBW6v7brhjWYECgYAesbFm+HQd0VadxVESWdQA
rBtEzvC4+WWx1KxIk5vzoPpGVE9g7xR3to1eKJK5b0yDPX7XEkGPzb2yMDWkLgFR
CX9gXG1T7WlXs/Csyw4jLjhAXM55B5uSALhUNPpmXJgGzvI6WfFCEUuFR4zR8kMz
igbVvHHvv0ULu7Ujktu1gg==
-----END PRIVATE KEY-----',
			// RSA 3072, PKCS#8 format
			'valid3072' => '-----BEGIN PRIVATE KEY-----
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
kLokhxCs7RetzWL3Tm2fGo1H
-----END PRIVATE KEY-----',
			// NIST P-256 (currently not supported)
			'invalid1' => '-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgOwUSbvxRGadudlGI
86yRK4Ozabpvu8l1EkUclZB9KLqhRANCAAQQ+cYF5z4T4BzWeYoFajut/dxEzal4
70mgrChzLEDpFPSXv4djeKRMOebHV3kTUbvT71tCcwZ4K7xjRA6ZvrG4
-----END PRIVATE KEY-----',
		],
		'sign' => [
			// RSA 1024
			'weak' => '-----BEGIN RSA PRIVATE KEY-----
MIICXQIBAAKBgQCTlurWZJNUOzQrBmaHBrS3ryPL/CSkeRaFJIfQ6UmDG8ilcbJS
7JvF0bzLJyMVxVTQVEQN84BWqP2s0nu6KZlqC7mxEBWUBlznCOgPPrGy0GK/y+wA
oCMm/GQIat7fdjE7dxcq9lanqkLg+cdyf9wsQwSZNFYf05DyzFjVuecYhQIDAQAB
AoGActIUfRrd68frfBWMqjuzWLvu04GkWDjEJm0XJJZ51IBHBz9/BjiBr9LOWBZo
m0VcCH+mOlxYWhM617sg+uHmMYXdR+DDoOtFi/Ttc2Hssgs13c18OtQrLsJgOg0z
B0GfvZKy/bQr2MlXeAtR9pFNT9YayYo2TKmkaMIBXDvSxQECQQDD0zYZ42tVF6dM
Oev6QAAXpXEISg3fTW45Zue10lgBo4gJS3UB1x0bRDlcRbfKhR/qHggdDLsxGvqd
uhM8y58hAkEAwPE02TJ7XQ5iLbnGXLcWnA9gKP8BcVKMf7ZwrzL3rlwysEfjRMan
V8rxEX3S1Ta/XlH3qilQjQvDeD9PQEnA5QJBAIWTbTP7jRteJyA34l+xiF6Y26Fr
4kqP5sABEc1UzfNQOVsdvZKjyZbv0rC+XcAnTr3D/oTSSl4UqR8t7jFqNAECQF/A
VMXlc6t+0+J1a6ffhOz2BHbT9tdSbD+FPu7zkE+Lmew6AOPE4o+DO5e+pb8CaH5a
l1pvHnag++TVJnN1JrECQQCdOS2tCBmZ+1S14jY+YLuMUR1CHxTXo3mZagPx4Ey+
nKF4blj8n1jgsH6Zl5CP+1hLXRvfaYwX6rhv1+U/htMS
-----END RSA PRIVATE KEY-----',
			// RSA 2048
			'valid' => '-----BEGIN RSA PRIVATE KEY-----
MIIEowIBAAKCAQEA32RI21uYZVbtwx1mQthCeCUTRAw4hS2Ze2E20zDsL6Qw0AV+
ZC2iVQoNCJ7e55Y1194C2dN+ga0K0+igVfE5PBJ3kugRUiiOIvD8XJpMGbGXEFBb
1tngB/J6FF9r/aRLDjmDXkknki8uMZtNCDJYkYvoAzCEEnzRRqilA83Z+ZxjRPoP
KkTlq/CJ8JSTHGzWaqrutj/QOc0gEO9nT33aaEiGmpSMx5wxuODXP6NV84xofNTN
PUAW0TneYa9Wece0BnHciqz/RRPUG52HZ1D5c1Uv3KQ29bacgEvUTagN8d7V22Ju
BU6czVMSL9y4EYTRB4TaHK/1zQScpq4+bm19GQIDAQABAoIBABv3ME5oYLihsZwm
dwx73ukELdhBS2YTYk5uyhqVhPZ7MIfU2Dtu9w58S/YTUBu1KJfAjvd5TDIBrq7+
mpaHtJQ6SkaAJNhLLsKzC8oFSuzrLYUjpOD4X4e/KYdEDCncQm/NGrlX9nXiJX9H
o39uMLuabyN5vwmYHz7K5/WE9KUUXIY7PLdbtnHR6sGxQ90j8eihpi5m5YBPukEu
zqyMurl83bhti8/ZKKbd6nw145JY5oVEdR8Yhyv32NHEDd3MKrzhYEBiLZPMIdQL
6uEbtoxgWjp6NRTsevIVXr1FDVwPpafmDvgOWoICW/Rce0PTMBZPAI4a0EYL9YMz
uAPYPy0CgYEA/3cHNa6pQ21uoPBonMvVc37iVt56k9+Dlu86nVOgpX1lzJ2cRkXc
HFRTFT6ojPtIGAi40/bzWON2CQ+7G74PeuIL4DMuHp8NM/Z1mLBHaTXklpaoiujO
6AnEVKWydMog4BQq5pv39uBm1rFQ2dcc7zbId0d9ycSXAuaaFHwlfX8CgYEA39wP
UZiNDBwcRjoIJ6pTqfZ1WWzAhvE1iaTkZhzVRcf7dCA15Nbnf4jF7DUJD+Bhvisl
mnPAscPRLzUTCc0ZQiCOjlEojOaAGaePtKU2XGNgGsrCWFbJZoVkk9234T24GkzG
VsMsHHmpuBYYovbLpruJLP5sqnYmyJIUCuxlgWcCgYEA3a1Gx1FxtX3vQp562JyT
823GMEVMLqcEw+OBhGW9//ypan3VzrDuSHLvyX6euf+O1rQy1lPzZE207jYFUhSB
0Er4rSscORwhU9bown8s6GIIopfHVwqgCH/5Ks7B5VBEaM13ULdE26hr9J7XHsDo
bbenCsIxp/T8aVr7lw0HZzcCgYArJCe3m+SiztAMIKbtrf+No7ed0j2QQ/ADZMm3
fBsF5bJqAMMiJOBcTamHCfmDG8T6dyo6B9C88XXg2SOgIeyaN9gBSVa9QLazOv2Q
3L4LNAOTZjvp9l+96Dsn2/TR7akLOHyIv/hCTJgOqAN7dIBu03luOGIMv9RdlvlR
2Zj+RQKBgCebkM2uNnATifPVc11rFZgJAnRziCaAgGGbik9ihqzEObDhDuVJef8U
jFVPaDRJnDOwRtDNsFvcjetrAfogzPW0sC0oa08lql2w8CayYX7KqyYjS5TdYQN5
7YjyV5bGKSmHv2rqThYVwSBDWyEve+ldwveLfMQo1PjJFWSic8x5
-----END RSA PRIVATE KEY-----',
			// RSA 3072
			'valid3072' => '-----BEGIN PRIVATE KEY-----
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
1LX4l3LrT2DEI3+Igy7nEw==
-----END PRIVATE KEY-----',
			// NIST P-256 (currently not supported)
			'invalid1' => '-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg+iQqK2Uc4e1lvnwf
BJ/3J8C7VvH+68PIlCt7MKRkGXOhRANCAARH+awqVebo+3lRUFNcJRLe+GDge8/k
ih/yan1amDw0izc4Srm3sytVtyTUQDeAXe4+dmR/T2oL4BoHqx4veyeG
-----END PRIVATE KEY-----',
			// Ed25519 (impossible to support using PHP openssl)
			'invalid2' => '-----BEGIN PRIVATE KEY-----
MC4CAQAwBQYDK2VwBCIEIBvCJnGuAsRSfDgNJseg+IgnRpOgmAhA4FQ11o3SVX9s
-----END PRIVATE KEY-----',
		]
	];
}
