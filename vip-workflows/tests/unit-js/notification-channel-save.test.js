/**
 * Saving a channel updates whether the screen shows it as set up.
 *
 * The screen reads each channel's `configured` flag when it loads. A save can
 * change that flag, so the save has to bring the new value back: otherwise a
 * channel that was just set up still shows "Setup needed" until a reload.
 *
 * @package
 */

import { renderHook, act, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

jest.mock( '@wordpress/api-fetch' );
// The package's untranspiled ESM cannot be required here, and the hook only
// needs the store's key to dispatch its success snackbar.
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );
jest.mock( '@wordpress/data', () => {
	const actual = jest.requireActual( '@wordpress/data' );
	return new Proxy( actual, {
		get( target, prop, receiver ) {
			if ( 'useDispatch' === prop ) {
				return () => ( { createSuccessNotice: () => {} } );
			}
			return Reflect.get( target, prop, receiver );
		},
	} );
} );

import { useNotificationSettings } from '../../src/admin/components/NotificationChannelsTab';

const SETTINGS_PATH = '/vip-workflows/v1/notifications/email/settings';

/**
 * Answer the screen's requests for a site whose only channel is an Email
 * channel with nothing saved.
 *
 * @param {Object} saveResponse What the settings route answers to a save.
 */
const serveAnEmailChannel = ( saveResponse ) => {
	apiFetch.mockImplementation( ( { path, method } ) => {
		if ( 'POST' === method && SETTINGS_PATH === path ) {
			return Promise.resolve( saveResponse );
		}

		const answers = {
			'/vip-workflows/v1/notifications/channels': [
				{
					id: 'email',
					name: 'Email',
					description: 'Send email notifications.',
					configured: false,
				},
			],
			'/vip-workflows/v1/notifications/events': [],
			'/vip-workflows/v1/notification-routing': { routing: [] },
			'/vip-workflows/v1/notification-debug': {
				enabled: false,
				channels: [],
			},
			[ SETTINGS_PATH ]: [],
		};

		return Object.hasOwn( answers, path )
			? Promise.resolve( answers[ path ] )
			: Promise.reject( new Error( `Unexpected request: ${ path }` ) );
	} );
};

const emailChannel = ( result ) =>
	result.current.channels.find( ( channel ) => 'email' === channel.id );

describe( 'saving a notification channel', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'shows the channel as set up when the save answers that it is', async () => {
		serveAnEmailChannel( {
			success: true,
			settings: { notify_author: false, notify_admins: true },
			configured: true,
		} );

		const { result } = renderHook( () => useNotificationSettings() );
		await waitFor( () => expect( result.current.loading ).toBe( false ) );
		expect( emailChannel( result ).configured ).toBe( false );

		act( () => {
			result.current.updateChannelSetting(
				'email',
				'notify_admins',
				true
			);
		} );
		await act( async () => {
			await result.current.handleSave();
		} );

		expect( emailChannel( result ).configured ).toBe( true );
	} );

	it( 'keeps the channel as it was when the save does not say', async () => {
		serveAnEmailChannel( {
			success: true,
			settings: { notify_author: false, notify_admins: true },
		} );

		const { result } = renderHook( () => useNotificationSettings() );
		await waitFor( () => expect( result.current.loading ).toBe( false ) );

		act( () => {
			result.current.updateChannelSetting(
				'email',
				'notify_admins',
				true
			);
		} );
		await act( async () => {
			await result.current.handleSave();
		} );

		expect( emailChannel( result ).configured ).toBe( false );
	} );
} );
