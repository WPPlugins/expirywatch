<?php
/**
 * The check registry. Free registers SSL and domain; Pro adds its own
 * through the `expirywatch_checks` filter.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * One kind of check, run against one or more targets.
 */
abstract class ExpiryWatch_Check {

	/**
	 * Unique key, e.g. "ssl".
	 */
	abstract public function key(): string;

	/**
	 * Human label.
	 */
	abstract public function label(): string;

	/**
	 * Targets to check: target id => label.
	 *
	 * @return array<string,string>
	 */
	abstract public function targets(): array;

	/**
	 * Run the check on one target. Must not throw for ordinary failures:
	 * return Not checked with the reason instead.
	 *
	 * @param string $target Target id.
	 */
	abstract public function run( string $target ): ExpiryWatch_Result;

	/**
	 * Seconds between runs when the last result was a real answer.
	 */
	public function interval(): int {
		return DAY_IN_SECONDS;
	}

	/**
	 * Seconds before retrying after Not checked.
	 */
	public function retry_interval(): int {
		return HOUR_IN_SECONDS;
	}

	/**
	 * Whether the check makes a network call (counts against the per-tick limit).
	 */
	public function uses_network(): bool {
		return true;
	}

	/**
	 * Hook after a result is stored.
	 *
	 * @param string     $target Target.
	 * @param ExpiryWatch_Result $result Result.
	 */
	public function after_run( string $target, ExpiryWatch_Result $result ): void {
		unset( $target, $result );
	}
}

/**
 * Registry.
 */
final class ExpiryWatch_Checks {

	/**
	 * Cached list.
	 *
	 * @var ExpiryWatch_Check[]|null
	 */
	private static ?array $checks = null;

	/**
	 * All registered checks, keyed by key.
	 *
	 * @return ExpiryWatch_Check[]
	 */
	public static function all(): array {
		if ( null === self::$checks ) {
			$checks = array(
				'ssl'    => new ExpiryWatch_Check_SSL(),
				'domain' => new ExpiryWatch_Check_Domain(),
			);
			/**
			 * Register checks. Each must extend ExpiryWatch_Check.
			 *
			 * @param ExpiryWatch_Check[] $checks Checks keyed by key.
			 */
			$checks = apply_filters( 'expirywatch_checks', $checks );
			$out    = array();
			foreach ( (array) $checks as $check ) {
				if ( $check instanceof ExpiryWatch_Check ) {
					$out[ $check->key() ] = $check;
				}
			}
			self::$checks = $out;
		}
		return self::$checks;
	}

	/**
	 * One check by key.
	 *
	 * @param string $key Key.
	 */
	public static function get( string $key ): ?ExpiryWatch_Check {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Forget the cached list (tests).
	 */
	public static function reset(): void {
		self::$checks = null;
	}
}
