/**
 * Clean Maintenance – "Hide from search engines" switch in the editor's document sidebar.
 */
( function ( wp, cfg ) {
	if ( ! wp || ! cfg || ! wp.plugins ) {
		return;
	}
	var el = wp.element.createElement;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( ! Panel ) {
		return;
	}

	function NoindexPanel() {
		var postType = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).getCurrentPostType();
		}, [] );
		var entity = wp.coreData.useEntityProp( 'postType', postType, 'meta' );
		var meta = entity[ 0 ] || {};
		var setMeta = entity[ 1 ];
		if ( ! ( cfg.meta in meta ) ) {
			return null;
		}
		return el(
			Panel,
			{ name: 'clean-maintenance-noindex', title: cfg.panel },
			el( wp.components.ToggleControl, {
				label: cfg.label,
				help: cfg.help,
				checked: '1' === meta[ cfg.meta ],
				onChange: function ( on ) {
					var next = Object.assign( {}, meta );
					next[ cfg.meta ] = on ? '1' : '';
					setMeta( next );
				},
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	wp.plugins.registerPlugin( 'clean-maintenance-noindex', { render: NoindexPanel } );
} )( window.wp, window.cleanMaintenanceNoindex );
