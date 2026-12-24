<?php
/**
 * Downloading a snapshot from wp-admin (GitLab #124), on the Restore
 * screen, native WordPress only:
 *
 *  - on a snapshot's page, below the restore form, a box that asks the
 *    service (admin-post kamra_backup_archive, a signed archive/request)
 *    for a portable site package (docs/PACKAGE.md) or a raw download
 *    (docs/DOWNLOAD.md) of it;
 *  - the answer's link (and a package restorer's setup code) on the next
 *    view of the Restore screen, once: the service shows it only in that
 *    answer, and the plugin keeps it for that view only, for at most
 *    ISSUED_TTL seconds, under the user who asked in the state store
 *    (Store\Kv, in the state directory): never in the database, where a
 *    backup taken meanwhile would dump the link (GitLab #867), nor in the
 *    files a backup sends (the state directory is never backed up).
 *
 * Shown only when the service serves the request (Plugin::archives_served:
 * a service of 1.1.0 or later, known from its ticks).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Store\Kv;
use KamraBackup\Wire;

/**
 * The download box and its one-time answer.
 */
final class DownloadBox {

	/** The anchor of the box on a snapshot's page. */
	const ANCHOR = 'kamra-backup-download';

	/** How long the answer waits for the view that shows it (seconds). */
	const ISSUED_TTL = 300;

	/**
	 * The state store's key of the answer shown on the current user's next
	 * view.
	 */
	private static function key(): string {
		return 'archive_issued:' . get_current_user_id();
	}

	/**
	 * Keep the answer for the next view (the admin-post handler).
	 *
	 * @param array{id:string,kind:string,url:string,setup_code:string,ttl:int,max_downloads:int} $issued
	 */
	public static function keep( Kv $kv, array $issued ): void {
		$kv->set(
			self::key(),
			(string) json_encode(
				array(
					'until'  => time() + self::ISSUED_TTL,
					'issued' => $issued,
				),
				JSON_UNESCAPED_SLASHES
			)
		);
	}

	/**
	 * The answer kept by keep(), once and before ISSUED_TTL ran out: it is
	 * deleted as it is read.
	 */
	public static function issued_render( Kv $kv ): void {
		$v = $kv->get( self::key() );
		if ( null === $v ) {
			return;
		}
		$kv->delete( self::key() );
		$v = json_decode( $v, true );
		$a = is_array( $v ) && isset( $v['until'], $v['issued'] ) && (int) $v['until'] >= time() ? $v['issued'] : null;
		if ( ! is_array( $a ) || empty( $a['url'] ) || ! is_string( $a['url'] ) ) {
			return;
		}
		$package = Wire::ARCHIVE_PACKAGE === ( $a['kind'] ?? '' );
		Admin::postbox(
			$package ? __( 'Link to the portable package', 'kamra-backup' ) : __( 'Link to the download', 'kamra-backup' ),
			static function () use ( $a ) {
				echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Copy the link now: it is not shown again.', 'kamra-backup' ) . '</strong> '
					. esc_html__( 'Anyone who has it can download the archive.', 'kamra-backup' ) . '</p></div>';
				echo '<p><label for="kamra-backup-archive-url">' . esc_html__( 'Link', 'kamra-backup' ) . '</label><br />';
				echo '<input type="text" id="kamra-backup-archive-url" class="large-text code" readonly="readonly" value="' . esc_attr( (string) $a['url'] ) . '" /></p>';
				if ( ! empty( $a['setup_code'] ) && is_string( $a['setup_code'] ) ) {
					echo '<p><label for="kamra-backup-archive-code">' . esc_html__( 'Setup code for the restorer', 'kamra-backup' ) . '</label><br />';
					echo '<input type="text" id="kamra-backup-archive-code" class="regular-text code" readonly="readonly" value="' . esc_attr( $a['setup_code'] ) . '" /></p>';
				}
				$ttl = isset( $a['ttl'] ) ? (int) $a['ttl'] : 0;
				$max = isset( $a['max_downloads'] ) ? (int) $a['max_downloads'] : 0;
				echo '<p>' . esc_html__( 'The link works once the archive is ready.', 'kamra-backup' );
				if ( $ttl > 0 && $max > 0 ) {
					// the duration stands alone after a colon: human_time_diff() gives
					// the form WordPress uses for "… ago", which a sentence around it
					// would need in another case in German, Hungarian or Slovenian
					// (GitLab #884)
					echo ' ' . esc_html(
						sprintf(
							/* translators: 1: a duration as WordPress writes it for "… ago", e.g. "3 days", standing alone after the colon; 2: how many times the archive can be downloaded */
							_n( 'Validity: %1$s, at most %2$d download.', 'Validity: %1$s, at most %2$d downloads.', $max, 'kamra-backup' ),
							human_time_diff( 0, $ttl ),
							$max
						)
					);
				}
				echo '</p>';
				echo '<p><a class="button button-primary" href="' . esc_url( (string) $a['url'] ) . '" rel="noreferrer">' . esc_html__( 'Download', 'kamra-backup' ) . '</a></p>';
			}
		);
	}

	/**
	 * The box of a snapshot's page: what to download, and the button.
	 */
	public static function render( string $snapshot, string $when ): void {
		echo '<div id="' . esc_attr( self::ANCHOR ) . '">';
		Admin::post_form(
			'archive',
			static function () use ( $snapshot, $when ) {
				echo '<input type="hidden" name="kamra_backup_snapshot" value="' . esc_attr( $snapshot ) . '" />';
				Admin::postbox(
					sprintf( /* translators: %s: date and time of the snapshot */ __( 'Download the snapshot of %s', 'kamra-backup' ), $when ),
					static function () {
						echo '<p>' . esc_html__( 'The wpKamra service builds an archive of the snapshot and gives you a link to it, once. This site is not changed.', 'kamra-backup' ) . '</p>';
						echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'What to download', 'kamra-backup' ) . '</th><td><fieldset>';
						echo '<legend class="screen-reader-text">' . esc_html__( 'What to download', 'kamra-backup' ) . '</legend>';
						$kinds = array(
							Wire::ARCHIVE_PACKAGE  => __( 'Portable package: the whole site, to set it up on any host', 'kamra-backup' ),
							Wire::ARCHIVE_DOWNLOAD => __( 'Raw download: the snapshot as it is stored (the files, the database as SQL per table), or one part of it', 'kamra-backup' ),
						);
						foreach ( $kinds as $k => $label ) {
							echo '<label><input type="radio" name="kamra_backup_archive_kind" value="' . esc_attr( $k ) . '"' . checked( Wire::ARCHIVE_PACKAGE, $k, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
						}
						echo '</fieldset></td></tr>';
						echo '<tr><th scope="row"><label for="kamra-backup-archive-format">' . esc_html__( 'Format', 'kamra-backup' ) . '</label></th><td>';
						echo '<select id="kamra-backup-archive-format" name="kamra_backup_archive_format">';
						foreach ( Wire::ARCHIVE_FORMATS as $f ) {
							echo '<option value="' . esc_attr( $f ) . '">.' . esc_html( $f ) . '</option>';
						}
						echo '</select></td></tr>';
						echo '<tr><th scope="row">' . esc_html__( 'Restorer', 'kamra-backup' ) . '</th><td>';
						echo '<label><input type="checkbox" name="kamra_backup_archive_restorer" value="1" checked="checked" /> ' . esc_html__( 'Include the restorer (wpkamra-restore.php) in the portable package; it asks for the setup code shown with the link', 'kamra-backup' ) . '</label></td></tr>';
						echo '<tr><th scope="row"><label for="kamra-backup-archive-path">' . esc_html__( 'Part of the snapshot', 'kamra-backup' ) . '</label></th><td>';
						echo '<input type="text" id="kamra-backup-archive-path" name="kamra_backup_archive_path" class="large-text code" aria-describedby="kamra-backup-archive-path-desc" />';
						echo '<p class="description" id="kamra-backup-archive-path-desc">' . esc_html__( 'Raw download only; empty for all of it. A folder or file: files/ and its path in the WordPress folder, e.g. files/wp-content/uploads. A table: database/ and its name, e.g. database/wp_posts.', 'kamra-backup' ) . ' ' . esc_html__( 'A part whose name contains “<” or a percent sign followed by two hexadecimal digits (such as %20) cannot be downloaded by itself; download the folder that holds it or the whole snapshot instead.', 'kamra-backup' ) . '</p></td></tr>';
						echo '</tbody></table>';
						submit_button( __( 'Request the download', 'kamra-backup' ), 'secondary', 'submit', false );
					}
				);
			}
		);
		echo '</div>';
	}
}
