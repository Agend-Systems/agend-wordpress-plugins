import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { Notice, Placeholder, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';
import { SchemaInspector, useSurfaceSchema } from '../shared/schema-inspector';
import { useSurfacePreview } from '../shared/surface-preview';

registerBlockType( metadata.name, {
	edit( { attributes, setAttributes } ) {
		const blockProps = useBlockProps();
		const { schema, error } = useSurfaceSchema( 'form' );
		const preview = useSurfacePreview( 'form', attributes );

		return (
			<>
				<InspectorControls>
					{ schema ? (
						<SchemaInspector schema={ schema } attributes={ attributes } setAttributes={ setAttributes } tab="content" />
					) : ( error || <Spinner /> ) }
				</InspectorControls>
				{ schema && (
					<InspectorControls group="styles">
						<SchemaInspector schema={ schema } attributes={ attributes } setAttributes={ setAttributes } tab="style" />
					</InspectorControls>
				) }
				<div { ...blockProps }>
					{ ( schema?.notices ?? [] ).map( ( notice ) => (
						<Notice key={ notice.text } status={ notice.status } isDismissible={ false }>
							{ notice.text }
						</Notice>
					) ) }
					{ preview.loading ? <Spinner /> : preview.html ? (
						<div dangerouslySetInnerHTML={ { __html: preview.html } } />
					) : (
						<Placeholder
							icon={ metadata.icon }
							label={ __( 'Agend Form', 'agend-apps-core' ) }
							instructions={ __( 'Choose a published form in the block settings.', 'agend-apps-core' ) }
						/>
					) }
				</div>
			</>
		);
	},
	save: () => null,
} );
