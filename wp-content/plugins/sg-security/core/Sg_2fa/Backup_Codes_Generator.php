<?php
namespace SG_Security\Sg_2fa;

/**
 * Generates one-time backup codes for 2FA.
 */
class Backup_Codes_Generator {

	/**
	 * Number of codes in a backup-code set.
	 *
	 * @var int
	 */
	const CODE_COUNT = 8;

	/**
	 * Number of digits in each backup code.
	 *
	 * @var int
	 */
	const CODE_LENGTH = 8;

	/**
	 * Generate a set of unique numeric backup codes.
	 *
	 * @return array
	 */
	public function generate() {
		$codes = array();

		while ( count( $codes ) < self::CODE_COUNT ) { //phpcs:ignore
			$code = '';

			foreach ( range( 1, self::CODE_LENGTH ) as $position ) {
				$code .= (string) random_int( 0, 9 );
			}

			if ( ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}

		return $codes;
	}
}
