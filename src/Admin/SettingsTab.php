<?php
/**
 * The Settings tab and the "Keep data" box at the foot of every tab (SPEC §8 F6).
 *
 * @package Performant\InternalLinking
 */

namespace Performant\InternalLinking\Admin;

use Performant\InternalLinking\Settings;
use Performant\InternalLinking\Status\Diagnostics;

/**
 * Renders the form from `Settings::get()`; assets/admin.js sends it to `POST /settings`.
 */
final class SettingsTab {

	/**
	 * The viewable post types a box is shown for, sorted by label (no query: from registration).
	 *
	 * @return array<string,string> Name => label.
	 */
	public static function types(): array {
		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $object ) {
			if ( 'attachment' !== $name && is_post_type_viewable( $object ) ) {
				$types[ $name ] = (string) ( $object->labels->name ?? $name );
			}
		}
		asort( $types, SORT_NATURAL | SORT_FLAG_CASE );
		return $types;
	}

	/**
	 * Print the form.
	 */
	public static function render(): void {
		$settings = Settings::get();
		?>
		<noscript><p><?php echo esc_html__( 'Saving settings needs JavaScript.', 'performant-internal-linking' ); ?></p></noscript>
		<form data-perflinking-settings>
			<fieldset>
				<legend><strong><?php echo esc_html__( 'Content types', 'performant-internal-linking' ); ?></strong></legend>
				<?php foreach ( self::types() as $name => $label ) : ?>
					<p><label>
						<input type="checkbox" name="types[]" value="<?php echo esc_attr( $name ); ?>" data-perflinking-field="excluded_types" <?php checked( ! in_array( $name, $settings['excluded_types'], true ) ); ?> disabled>
						<?php echo esc_html( $label ); ?>
					</label></p>
				<?php endforeach; ?>
				<p class="description"><?php echo esc_html__( 'Posts of unticked types are left out of the index and of suggestions.', 'performant-internal-linking' ); ?></p>
			</fieldset>
			<p>
				<label for="perflinking-link-limit"><strong><?php echo esc_html__( 'Link limit per post', 'performant-internal-linking' ); ?></strong></label><br>
				<input type="number" id="perflinking-link-limit" name="link_limit" min="1" max="100" step="1" value="<?php echo esc_attr( (string) $settings['link_limit'] ); ?>" data-perflinking-field="link_limit" disabled>
			</p>
			<p class="description"><?php echo esc_html__( 'Stop suggesting links for a post that already has this many internal links', 'performant-internal-linking' ); ?></p>
			<p>
				<label for="perflinking-ignored"><strong><?php echo esc_html__( 'Ignored phrases', 'performant-internal-linking' ); ?></strong></label><br>
				<textarea id="perflinking-ignored" name="ignored" rows="8" class="large-text" data-perflinking-field="ignored" disabled><?php echo esc_textarea( implode( "\n", $settings['ignored'] ) ); ?></textarea>
			</p>
			<p class="description"><?php echo esc_html__( 'Never suggest a link on these words.', 'performant-internal-linking' ); ?> <?php echo esc_html__( 'One per line: up to 200, each up to 80 characters.', 'performant-internal-linking' ); ?></p>
			<div data-perflinking-settings-notice role="status" hidden></div>
			<p><button type="submit" class="button button-primary" disabled><?php echo esc_html__( 'Save settings', 'performant-internal-linking' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Print the "Keep data" box.
	 */
	public static function render_foot(): void {
		?>
		<hr>
		<p>
			<label for="perflinking-keep-data">
				<input type="checkbox" id="perflinking-keep-data" data-perflinking-keep <?php checked( Settings::keep_data() ); ?> disabled>
				<?php echo esc_html__( 'Keep data when the plugin is deleted', 'performant-internal-linking' ); ?>
			</label>
			<span data-perflinking-keep-status aria-live="polite"></span>
		</p>
		<p class="description"><?php echo esc_html__( "The index, the search results, the history and each post's keywords stay in the database. Links the plugin added always stay in your posts.", 'performant-internal-linking' ); ?></p>
		<h2><?php echo esc_html__( 'Copy diagnostics', 'performant-internal-linking' ); ?></h2>
		<p><label for="perflinking-diagnostics"><?php echo esc_html__( 'Diagnostics for support requests', 'performant-internal-linking' ); ?></label></p>
		<textarea id="perflinking-diagnostics" class="large-text code" rows="20" readonly><?php echo esc_textarea( Diagnostics::text() ); ?></textarea>
		<p class="description"><?php echo esc_html__( 'Select all the text in the box, copy it, and paste it into your support request.', 'performant-internal-linking' ); ?></p>
		<?php
	}
}
