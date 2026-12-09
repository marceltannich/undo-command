<?php
/**
 * The limits that stop recording before they could stop the command.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

/**
 * The size limit and the memory guard of docs/design.md "Retention and limits".
 *
 * The size limit counts the compressed before-images of an entry, held ones
 * included. The memory guard fires when `memory_get_usage( true )` is above
 * `memory_limit` minus 32 MB or a quarter of the limit, whichever is larger,
 * and never with `memory_limit` at -1. Both are fixed in 1.0.0: tests lower
 * them through the constructor, nothing else can.
 *
 * @since 1.0.0
 */
final class Recording_Limits {

	/**
	 * The size limit of an entry: 256 MB of compressed rows.
	 *
	 * @since 1.0.0
	 */
	const SIZE_LIMIT = 268435456;

	/**
	 * The smallest distance to memory_limit at which the guard fires: 32 MB.
	 *
	 * @since 1.0.0
	 */
	const MEMORY_MARGIN = 33554432;

	/**
	 * Warning when the size limit stopped recording.
	 *
	 * @since 1.0.0
	 */
	const SIZE_WARNING = 'The undo entry reached the size limit of 256 MB. Recording stopped; the entry is marked partial.';

	/**
	 * Warning when the memory guard stopped recording.
	 *
	 * @since 1.0.0
	 */
	const MEMORY_WARNING = "PHP's memory limit is close. Recording stopped; the entry is marked partial.";

	/**
	 * Warning when a single row was larger than the package reads at once (8 MB).
	 *
	 * @since 1.0.0
	 */
	const ROW_SIZE_WARNING = 'A row larger than 8 MB cannot be recorded. Recording stopped; the entry is marked partial.';

	/**
	 * Warning when a single row would not fit into one journal write under the server's max_allowed_packet.
	 *
	 * @since 1.0.0
	 */
	const PACKET_WARNING = "A row does not fit into one journal write under the server's max_allowed_packet. Recording stopped; the entry is marked partial.";

	/**
	 * The warning of each way a limit can stop recording, keyed as Before_Image reports the stop.
	 *
	 * @since 1.0.0
	 */
	const WARNINGS = array(
		'size'   => self::SIZE_WARNING,
		'memory' => self::MEMORY_WARNING,
		'row'    => self::ROW_SIZE_WARNING,
		'packet' => self::PACKET_WARNING,
	);

	/**
	 * The size limit in bytes.
	 *
	 * @var int
	 */
	private $size_limit;

	/**
	 * Returns the memory in use, in bytes.
	 *
	 * @var callable
	 */
	private $memory_usage;

	/**
	 * Returns the memory_limit ini value.
	 *
	 * @var callable
	 */
	private $memory_limit;

	/**
	 * Creates the limits. Only tests pass arguments.
	 *
	 * @since 1.0.0
	 *
	 * @param int           $size_limit   The size limit in bytes.
	 * @param callable|null $memory_usage Returns the memory in use; memory_get_usage( true ) when null.
	 * @param callable|null $memory_limit Returns the memory_limit ini value; ini_get() when null.
	 */
	public function __construct( int $size_limit = self::SIZE_LIMIT, $memory_usage = null, $memory_limit = null ) {
		$this->size_limit   = $size_limit;
		$this->memory_usage = null === $memory_usage
			? static function () {
				return memory_get_usage( true );
			}
			: $memory_usage;
		$this->memory_limit = null === $memory_limit
			? static function () {
				return (string) ini_get( 'memory_limit' );
			}
			: $memory_limit;
	}

	/**
	 * Whether a row of this many compressed bytes still fits after the bytes already counted.
	 *
	 * @since 1.0.0
	 *
	 * @param int $counted_bytes Compressed bytes of the entry so far, held rows included.
	 * @param int $row_bytes     Compressed bytes of the next row.
	 * @return bool
	 */
	public function row_fits( int $counted_bytes, int $row_bytes ): bool {
		return $counted_bytes + $row_bytes <= $this->size_limit;
	}

	/**
	 * Whether the process is so close to memory_limit that recording has to stop.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function memory_is_close(): bool {
		return $this->memory_would_be_close( 0 );
	}

	/**
	 * Whether the process would come that close to memory_limit after using this many more bytes.
	 *
	 * Runs before a read whose size the server estimated, so that the read
	 * itself cannot take the process past the limit.
	 *
	 * @since 1.0.0
	 *
	 * @param int $more_bytes The memory the next step is predicted to need.
	 * @return bool
	 */
	public function memory_would_be_close( int $more_bytes ): bool {
		$limit_bytes = Entry_Closer::bytes( (string) call_user_func( $this->memory_limit ) );
		if ( $limit_bytes <= 0 ) {
			return false;
		}

		return (int) call_user_func( $this->memory_usage ) + $more_bytes > self::memory_threshold( $limit_bytes );
	}

	/**
	 * The memory use above which the guard fires: the limit minus max(32 MB, a quarter of it).
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit_bytes memory_limit in bytes, above 0.
	 * @return int
	 */
	public static function memory_threshold( int $limit_bytes ): int {
		return $limit_bytes - max( self::MEMORY_MARGIN, intdiv( $limit_bytes, 4 ) );
	}
}
