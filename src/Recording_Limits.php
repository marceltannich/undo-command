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
	 * Estimated bytes of the rows fetched at once. A single row above it is not read: `size_limit`.
	 *
	 * @since 1.0.0
	 */
	const FETCH_BUDGET_BYTES = 8388608;

	/**
	 * How many times its compressed bytes a before-image is predicted to take
	 * while the restore decodes it: the inflated JSON and the decoded row.
	 * Text and JSON rarely compress better than this; the check after
	 * decoding uses the row's real size.
	 *
	 * @since 1.0.0
	 */
	const RESTORE_DECODE_FACTOR = 10;

	/**
	 * Copies of a row's bytes while the restore writes it back: the hex text
	 * of its values, the statement prepare() builds from them, the copy with
	 * the package marker, wpdb's filtered copy and the client's send buffer,
	 * each about twice the row.
	 *
	 * @since 1.0.0
	 */
	const RESTORE_WRITE_COPIES = 8;

	/**
	 * Values fetched at once, so that a table with many columns is fetched in smaller groups.
	 *
	 * @since 1.0.0
	 */
	const FETCH_BUDGET_VALUES = 50000;

	/**
	 * Copies of a fetched value's bytes while it is read: the client's result buffer and the PHP string.
	 *
	 * @since 1.0.0
	 */
	const FETCH_COPIES = 2;

	/**
	 * Bytes PHP needs for each value it receives besides the value itself:
	 * wpdb keeps every row as an object and returns it as an array.
	 *
	 * @since 1.0.0
	 */
	const VALUE_OVERHEAD_BYTES = 160;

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
		$limit_bytes = self::memory_limit_bytes( (string) call_user_func( $this->memory_limit ) );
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

	/**
	 * Whether a group of rows to fetch is full before this row: 8 MB of estimated size or 50,000 values.
	 *
	 * @since 1.0.0
	 *
	 * @param array[] $group       The rows in the group.
	 * @param int     $group_bytes Their estimated size.
	 * @param int     $row_bytes   The estimated size of the next row.
	 * @param array   $details     Table details.
	 * @return bool
	 */
	public static function group_is_full( array $group, int $group_bytes, int $row_bytes, array $details ): bool {
		return array() !== $group
			&& ( $group_bytes + $row_bytes > self::FETCH_BUDGET_BYTES || ( count( $group ) + 1 ) * count( $details['columns'] ) > self::FETCH_BUDGET_VALUES );
	}

	/**
	 * The memory a fetch of rows is predicted to need: the copies of their bytes and the cost of every value.
	 *
	 * @since 1.0.0
	 *
	 * @param array $details   Table details.
	 * @param int   $row_count Rows in the fetch.
	 * @param int   $bytes     Their estimated size.
	 * @return int
	 */
	public static function fetch_memory( array $details, int $row_count, int $bytes ): int {
		return self::FETCH_COPIES * $bytes + self::VALUE_OVERHEAD_BYTES * $row_count * count( $details['columns'] );
	}

	/**
	 * A memory_limit value in bytes, or 0 for no limit or a value that cannot be read.
	 *
	 * @since 1.0.0
	 *
	 * @param string $memory_limit The ini value, such as `128M`.
	 * @return int
	 */
	public static function memory_limit_bytes( string $memory_limit ): int {
		$memory_limit = trim( $memory_limit );
		if ( '' === $memory_limit || '-1' === $memory_limit ) {
			return 0;
		}

		$number = (int) $memory_limit;
		switch ( strtolower( substr( $memory_limit, -1 ) ) ) {
			case 'g':
				$number *= 1024;
				// Falls through.
			case 'm':
				$number *= 1024;
				// Falls through.
			case 'k':
				$number *= 1024;
		}

		return max( 0, $number );
	}
}
