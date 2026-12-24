/**
 * SummarIA — Classic box inside the block editor
 *
 * Only loaded on content types where the sidebar panel cannot save (see
 * ayudawp_panel_can_save() in class-meta-box.php). The block editor sends the
 * box on every save and never prints it again, so after each one:
 *
 * - "Regenerate summary on next save" is unticked. Left on, every later save
 *   would generate, and pay for, another summary.
 * - The text the form started from becomes the text just sent, so the server
 *   can tell an edit from a text nobody has touched since.
 *
 * @since 2.10.2
 * @package AiShareSummarize
 */
( function () {
	'use strict';

	var data   = window.wp && window.wp.data;
	var saving = false;

	if ( ! data || ! data.subscribe ) {
		return;
	}

	data.subscribe( function () {
		var store = data.select( 'core/edit-post' );
		var now   = !! ( store && store.isSavingMetaBoxes && store.isSavingMetaBoxes() );

		if ( saving && ! now ) {
			var again   = document.querySelector( 'input[name="ayudawp_aiss_regenerate_on_save"]' );
			var text    = document.getElementById( 'ayudawp_aiss_summary_manual' );
			var initial = document.querySelector( 'input[name="ayudawp_aiss_summary_initial"]' );

			if ( again ) {
				again.checked = false;
			}
			if ( text && initial ) {
				initial.value = text.value;
			}
		}

		saving = now;
	} );
} )();
