/**
 * The editor side of the plugin's WordPress blocks (specs/blocks.md §9): Recent comments, Most commented posts and
 * Top commenters. Their names, titles, attributes and supports come from their `block.json`, which PHP registers
 * (src/Blocks/SiteBlocks.php) and WordPress hands to the editor; this script adds the settings in the block's
 * sidebar and the preview, the block rendered by the server through ServerSideRender, as the front end shows it.
 *
 * SPDX-License-Identifier: MIT
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Disabled,
	PanelBody,
	RangeControl,
	SelectControl,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

/** Most rows a block lists (BlockOptions::MAX_COUNT). */
const MAX_COUNT = 20;

/** Most words of a comment's excerpt (BlockOptions::MAX_EXCERPT). */
const MAX_EXCERPT = 100;

/**
 * The periods a list can count, as BlockOptions::PERIODS names them.
 *
 * @return {Array<{label: string, value: string}>} The options.
 */
function periods() {
	return [
		{ label: __( 'All time', 'quelora-comments' ), value: 'all' },
		{ label: __( 'Last 12 months', 'quelora-comments' ), value: 'year' },
		{ label: __( 'Last 30 days', 'quelora-comments' ), value: 'month' },
		{ label: __( 'Last 7 days', 'quelora-comments' ), value: 'week' },
	];
}

/**
 * The block in the editor: its settings, and the server's rendering of it.
 *
 * @param {Object}                    props               The block's properties.
 * @param {string}                    props.name          The block's name.
 * @param {Object}                    props.attributes    Its attributes.
 * @param {(changes: Object) => void} props.setAttributes Changes them.
 * @return {Element} The block.
 */
function Edit( { name, attributes, setAttributes } ) {
	const blockProps = useBlockProps();
	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'quelora-comments' ) }>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Number of items', 'quelora-comments' ) }
						value={ attributes.count }
						onChange={ ( count ) => setAttributes( { count } ) }
						min={ 1 }
						max={ MAX_COUNT }
					/>
					{ 'period' in attributes && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Period', 'quelora-comments' ) }
							value={ attributes.period }
							options={ periods() }
							onChange={ ( period ) =>
								setAttributes( { period } )
							}
						/>
					) }
					{ 'showAvatars' in attributes && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Show avatars', 'quelora-comments' ) }
							checked={ attributes.showAvatars }
							onChange={ ( showAvatars ) =>
								setAttributes( { showAvatars } )
							}
						/>
					) }
					{ 'excerptLength' in attributes && (
						<RangeControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Words of each comment',
								'quelora-comments'
							) }
							help={ __(
								'0 shows no text.',
								'quelora-comments'
							) }
							value={ attributes.excerptLength }
							onChange={ ( excerptLength ) =>
								setAttributes( { excerptLength } )
							}
							min={ 0 }
							max={ MAX_EXCERPT }
						/>
					) }
				</PanelBody>
			</InspectorControls>
			<Disabled>
				<ServerSideRender
					block={ name }
					attributes={ attributes }
					skipBlockSupportAttributes
				/>
			</Disabled>
		</div>
	);
}

for ( const block of [
	'recent-comments',
	'most-commented',
	'top-commenters',
] ) {
	registerBlockType( `quelora-comments/${ block }`, { edit: Edit } );
}
