/**
 * Held publication routes use the sequence setting in both inspector panels.
 *
 * @package
 */

import { render, within } from './helpers/render-wp-component';
import Inspector from '../../src/admin/components/graph/Inspector';

function renderInspector(
	routing = { pass: 'published' },
	selection = 'edge'
) {
	const stage = {
		key: 'review',
		label: 'Review',
		status: 'pending',
		agent: { ability_id: 'test/review', routing },
		transitions: [ { to: 'published', label: 'Approve' } ],
	};
	const props = {
		selection:
			selection === 'node'
				? { type: 'node', key: stage.key }
				: {
						type: 'edge',
						from: stage.key,
						to: 'published',
						outcome: 'pass',
					},
		isPhase: false,
		stages: [
			stage,
			{ key: 'published', label: 'Published', status: 'publish' },
		],
		selectedStage: stage,
		selectedTransition: stage.transitions[ 0 ],
		availableAgents: [],
		availableRoles: [],
		availableTools: [],
		availableChannels: [],
		onUpdateStage: () => {},
		onDeleteStage: () => {},
		onUpdateTransition: () => {},
		onDeleteTransition: () => {},
		isValidConnection: () => true,
	};
	const panel = ( allow ) => (
		<Inspector
			{ ...props }
			sequenceSettings={ { settings: { allow_agent_publish: allow } } }
		/>
	);
	const view = render( panel( false ) );
	return {
		...within( view.container ),
		setPublish: ( allow ) => view.rerender( panel( allow ) ),
	};
}

const HELD_NOTICE =
	'AI stages cannot publish content, please reroute or allow AI stage publishing in sequence settings.';

describe( 'Inspector held publication routes', () => {
	it( 'updates the selected pass route when publication is enabled', () => {
		const panel = renderInspector();
		expect( panel.getByText( 'On pass · Disabled' ) ).toBeInTheDocument();
		expect( panel.getByText( HELD_NOTICE ) ).toBeInTheDocument();

		// Imported truthy strings must not waive the runtime's strict opt-in.
		panel.setPublish( 'true' );
		expect( panel.getByText( 'On pass · Disabled' ) ).toBeInTheDocument();
		panel.setPublish( true );
		expect( panel.getByText( 'On pass' ) ).toBeInTheDocument();
		expect( panel.queryByText( HELD_NOTICE ) ).not.toBeInTheDocument();
	} );

	// One sentence on every route: it names no stage and no outcome.
	it( 'says the same thing when fail shares the held destination', () => {
		const panel = renderInspector( {
			pass: 'published',
			fail: 'published',
		} );
		expect(
			panel.getByText( 'On pass, On fail · Disabled' )
		).toBeInTheDocument();
		expect( panel.getByText( HELD_NOTICE ) ).toBeInTheDocument();
	} );

	it( 'updates the selected stage’s route status with the same setting', () => {
		const panel = renderInspector( { pass: 'published' }, 'node' );
		expect( panel.getByText( 'Published (disabled)' ) ).toBeInTheDocument();
		panel.setPublish( true );
		expect(
			panel.queryByText( 'Published (disabled)' )
		).not.toBeInTheDocument();
		expect( panel.getByText( 'Published' ) ).toBeInTheDocument();
	} );
} );
