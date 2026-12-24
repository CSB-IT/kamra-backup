<?php
/**
 * Builds a pack body (many small files in one signed request) within the
 * server's limits. Mirror of Go siteproto.PackWriter; the frame format is in
 * Entries::pack_frame().
 *
 * Plain PHP 7.4, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Wire\Entries;
use KamraBackup\Wire\Paths;

/**
 * Accumulates pack frames in memory (packs are at most a few MiB).
 */
final class PackWriter {

	/** @var string */
	private $body = '';
	/** @var int */
	private $frames = 0;
	/** @var int */
	private $content = 0;
	/** @var array<string,bool> area + "\0" + path of the frames so far */
	private $seen = array();
	/** @var int */
	private $max_files;
	/** @var int */
	private $max_content;
	/** @var int */
	private $max_body;

	public function __construct( int $max_files = Wire::MAX_PACK_FILES, int $max_content = Wire::MAX_PACK_CONTENT_BYTES, int $max_body = Wire::MAX_PACK_BODY_BYTES ) {
		$this->max_files   = min( $max_files, Wire::MAX_PACK_FILES );
		$this->max_content = min( $max_content, Wire::MAX_PACK_CONTENT_BYTES );
		$this->max_body    = min( $max_body, Wire::MAX_PACK_BODY_BYTES );
	}

	/**
	 * Add one file. Returns false, adding nothing, when the file would push
	 * the pack over a limit (send the pack and start a new one). A file that
	 * does not fit even into an empty pack goes through an upload session.
	 *
	 * @throws InvalidArgumentException When a field violates the protocol or the path is already in the pack.
	 */
	public function add( string $area, string $path, int $mtime, int $mode, string $data ): bool {
		$key = $area . "\0" . $path;
		if ( isset( $this->seen[ $key ] ) ) {
			throw new InvalidArgumentException( 'duplicate path in pack: ' . Paths::display_path( $path ) );
		}
		$frame  = Entries::pack_frame( $area, $path, $mtime, $mode, $data );
		$header = strlen( $frame ) - Wire::PACK_FRAME_LEN_BYTES - strlen( $data );
		if ( $header > Wire::MAX_PACK_HEADER_BYTES ) {
			throw new InvalidArgumentException( 'pack frame header too long' );
		}
		if ( $this->frames + 1 > $this->max_files
			|| $this->content + strlen( $data ) > $this->max_content
			|| strlen( $this->body ) + strlen( $frame ) > $this->max_body ) {
			return false;
		}
		$this->body        .= $frame;
		$this->seen[ $key ] = true;
		$this->content     += strlen( $data );
		++$this->frames;
		return true;
	}

	public function body(): string {
		return $this->body;
	}

	public function count(): int {
		return $this->frames;
	}

	public function content_bytes(): int {
		return $this->content;
	}
}
