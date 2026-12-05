import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Button, ExternalLink, Notice, Placeholder, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { SchemaInspector, useSurfaceSchema } from '../shared/schema-inspector';
import { useState } from '@wordpress/element';
import metadata from './block.json';

function SurveyEditor( { attributes, setAttributes, refresh } ) {
	const { schema, error } = useSurfaceSchema( 'survey' );
	const fields = schema?.sections?.[ 0 ]?.fields || [];
	const title = fields.find( ( field ) => field.name === 'survey_id' )?.options?.[ attributes.survey_id ];
	return (
		<div { ...useBlockProps() }>
			{ schema && <InspectorControls>
				<SchemaInspector schema={ schema } attributes={ attributes } setAttributes={ setAttributes } tab="content" />
			</InspectorControls> }
			{ schema?.notices?.map( ( notice, i ) => <Notice key={ i } status={ notice.status } isDismissible={ false }>{ notice.text }</Notice> ) }
			<Placeholder icon="feedback" label={ title || __( 'Agend Survey', 'agend-apps-core' ) }
				instructions={ title ? sprintf(
					/* translators: %s: selected appearance */
					__( '%s appearance. Responses are collected on the published page.', 'agend-apps-core' ),
					attributes.appearance === 'conference' ? __( 'Conference', 'agend-apps-core' ) : __( 'Website', 'agend-apps-core' )
				) : __( 'Choose a published survey in the block settings.', 'agend-apps-core' ) }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ ! error && ! schema && <Spinner /> }
				{ schema && <Button variant="secondary" onClick={ refresh }>{ __( 'Refresh survey list', 'agend-apps-core' ) }</Button> }
				{ schema?.builder_url && <ExternalLink href={ schema.builder_url }>{ __( 'Create or manage surveys in Agend', 'agend-apps-core' ) }</ExternalLink> }
			</Placeholder>
		</div>
	);
}

function Edit( props ) {
	const [ revision, setRevision ] = useState( 0 );
	return <SurveyEditor key={ revision } { ...props } refresh={ () => setRevision( revision + 1 ) } />;
}

registerBlockType( metadata.name, { edit: Edit, save: () => null } );
