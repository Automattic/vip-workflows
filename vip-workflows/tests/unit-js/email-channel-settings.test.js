/**
 * Email channel settings form — what it shows before anything is saved.
 *
 * The server treats an Email channel with no saved settings as having no
 * recipients, so the form must not show a recipient option as on.
 *
 * @package
 */

import '@testing-library/jest-dom';
import { render, within } from '@testing-library/react';

jest.mock( '@wordpress/api-fetch' );
// The package's untranspiled ESM cannot be required here, and the form under
// test does not use the notices store.
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );

import { ChannelSettings } from '../../src/admin/components/NotificationChannelsTab';

const renderEmailSettings = ( settings ) =>
	render(
		<ChannelSettings
			channel={ { id: 'email' } }
			channelId="email"
			settings={ settings }
			onChange={ () => {} }
		/>
	);

describe( 'Email channel settings form', () => {
	it( 'shows both recipient options off when nothing is saved', () => {
		const { container } = renderEmailSettings( {} );

		expect(
			within( container ).getByLabelText( 'Notify post author' )
		).not.toBeChecked();
		expect(
			within( container ).getByLabelText( 'Notify administrators' )
		).not.toBeChecked();
	} );

	it( 'shows a saved recipient option as on', () => {
		const { container } = renderEmailSettings( { notify_admins: true } );

		expect(
			within( container ).getByLabelText( 'Notify administrators' )
		).toBeChecked();
		expect(
			within( container ).getByLabelText( 'Notify post author' )
		).not.toBeChecked();
	} );
} );
